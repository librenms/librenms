<?php

namespace App\Actions\Device;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\PortAssociationMode;
use LibreNMS\Enum\SecretMode;
use LibreNMS\Enum\SecretType;
use LibreNMS\Exceptions\SecretDecryptionException;
use LibreNMS\Polling\Method\PollingMethodRegistry;
use LibreNMS\Polling\Secrets\Data\SnmpV3SecretData;
use LibreNMS\Polling\Secrets\Definitions\SnmpV3SecretDefinition;

/**
 * Apply the flat SNMP device fields, as the device API took them before they moved to polling methods,
 * to the SNMP polling method of an existing device.
 *
 * The credentials follow what SNMP defines, nothing is guessed:
 * - v1 and v2c take a community and nothing else.
 * - v3 takes a user (authname) and a security level. noAuthNoPriv uses the user only, authNoPriv adds the
 *   authentication algorithm and password, authPriv also the privacy algorithm and password.
 *   A field the level does not use is rejected, a field it needs must be there.
 * - Going from a community to v3 or back needs the version and the complete credentials.
 */
class UpdateLegacySnmpFields
{
    /**
     * Device fields that are now stored in the SNMP polling method and its secret.
     */
    public const array FIELDS = [
        'snmp_disable',
        'snmpver',
        'community',
        'authlevel',
        'authname',
        'authpass',
        'authalgo',
        'cryptopass',
        'cryptoalgo',
        'port',
        'transport',
        'timeout',
        'retries',
        'port_association_mode',
    ];

    /**
     * The kind of credentials of each SNMP version.
     */
    private const array SECRET_TYPE_BY_VERSION = [
        'v1' => SecretType::SnmpCommunity,
        'v2c' => SecretType::SnmpCommunity,
        'v3' => SecretType::SnmpV3,
    ];

    /**
     * The SNMP v3 fields, the level is among them.
     */
    private const array V3_FIELDS = ['authlevel', 'authname', 'authpass', 'authalgo', 'cryptopass', 'cryptoalgo'];

    /**
     * The SNMP v3 fields each security level uses.
     */
    private const array V3_FIELDS_BY_LEVEL = [
        'noAuthNoPriv' => ['authname'],
        'authNoPriv' => ['authname', 'authpass', 'authalgo'],
        'authPriv' => ['authname', 'authpass', 'authalgo', 'cryptopass', 'cryptoalgo'],
    ];

    public function __construct(
        private readonly PollingMethodRegistry $pollingMethods,
        private readonly ResolvePollingMethodSecret $resolveSecret,
        private readonly SetDeviceAvailability $setDeviceAvailability,
    ) {
    }

    /**
     * Fields not given keep their value. Credentials given are saved as a new secret, or an identical secret the
     * user can access is reused. A device without an SNMP polling method gets one, with credentials.
     *
     * @param  array<string, mixed>  $fields  device fields, other than those in self::FIELDS are ignored
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function execute(Device $device, array $fields): void
    {
        $fields = Arr::only($fields, self::FIELDS);
        $deviceMethod = $device->pollingMethod(PollingMethodType::Snmp);
        $disable = $this->parseDisable($fields);

        if ($deviceMethod === null && $disable === true && array_keys($fields) === ['snmp_disable']) {
            return; // no SNMP method means SNMP is not polled
        }

        $this->validateSettings($fields);

        $currentSecret = $deviceMethod?->secret;
        $credentials = $this->credentials($fields, $currentSecret);
        if ($deviceMethod === null && $credentials === null) {
            throw ValidationException::withMessages(['snmpver' => __('poller.legacy_snmp_credentials_required')]);
        }

        $method = $this->pollingMethods->get(PollingMethodType::Snmp);
        $deviceMethod ??= new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp,
            'affects_availability' => $method->defaultAffectsAvailability(),
        ]);
        $deviceMethod->setRelation('device', $device);

        if ($disable !== null) {
            $deviceMethod->enabled = ! $disable;
        }
        $this->applySettings($deviceMethod, $fields, $credentials['type'] ?? $currentSecret?->secret_type);

        $secret = null;
        if ($credentials !== null) {
            $secret = $this->resolveSecret->execute($device, PollingMethodType::Snmp, [
                'secret_mode' => SecretMode::New->value,
                'secret_type' => $credentials['type']->value,
                'secret_data' => $credentials['data'],
            ]);
            if ($secret !== null && ! $secret->exists) {
                $secret = $this->existingSecret($secret) ?? $secret;
            }
        }
        if ($secret !== null && ! $secret->exists) {
            Gate::authorize('create', Secret::class);
        }
        if ($secret !== null) {
            $deviceMethod->setRelation('secret', $secret);
        }

        $method->validate($deviceMethod);

        DB::transaction(function () use ($device, $deviceMethod, $secret): void {
            if ($secret !== null) {
                $secret->save();
                $deviceMethod->secret()->associate($secret);
            }
            $device->pollingMethods()->save($deviceMethod);
        });

        $device->unsetRelation('pollingMethods');
        $this->setDeviceAvailability->execute($device);
    }

    /**
     * snmp_disable is 0 or 1, in any other form it is rejected instead of being read as false and enabling SNMP.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException
     */
    private function parseDisable(array $fields): ?bool
    {
        if (! array_key_exists('snmp_disable', $fields)) {
            return null;
        }

        return match ($fields['snmp_disable']) {
            0, '0', false => false,
            1, '1', true => true,
            default => throw ValidationException::withMessages(['snmp_disable' => __('poller.legacy_snmp_disable_invalid')]),
        };
    }

    /**
     * The settings are checked as when a device is added. The port association mode used to be given as an id.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException
     */
    private function validateSettings(array &$fields): void
    {
        $mode = $fields['port_association_mode'] ?? null;
        if (is_int($mode) || (is_string($mode) && ctype_digit($mode))) {
            $fields['port_association_mode'] = PortAssociationMode::getName((int) $mode) ?? $mode;
        }

        $rules = Arr::only(
            $this->pollingMethods->get(PollingMethodType::Snmp)->definition()->rules(),
            ['port', 'transport', 'timeout', 'retries', 'port_association_mode'],
        );
        Validator::make(Arr::only($fields, array_keys($rules)), $rules)->validate();
    }

    /**
     * The settings given are merged into those of the method. The version setting only exists for a community,
     * v3 is set by its credentials.
     *
     * @param  array<string, mixed>  $fields
     */
    private function applySettings(DevicePollingMethod $deviceMethod, array $fields, ?SecretType $type): void
    {
        $settings = array_filter([
            'port' => isset($fields['port']) ? (int) $fields['port'] : null,
            'transport' => $fields['transport'] ?? null,
            'timeout' => isset($fields['timeout']) ? (float) $fields['timeout'] : null,
            'retries' => isset($fields['retries']) ? (int) $fields['retries'] : null,
            'port_association_mode' => $fields['port_association_mode'] ?? null,
            'version' => $type === SecretType::SnmpCommunity && in_array($fields['snmpver'] ?? null, ['v1', 'v2c'], true) ? $fields['snmpver'] : null,
        ], fn ($value) => $value !== null);

        $merged = $settings + ($deviceMethod->settings ?? []);
        if ($type === SecretType::SnmpV3) {
            unset($merged['version']);
        }

        if ($merged !== ($deviceMethod->settings ?? [])) {
            $deviceMethod->settings = $this->pollingMethods->get(PollingMethodType::Snmp)->definition()->filterOverrides($merged);
        }
    }

    /**
     * The credentials to save, null when none are sent and the current ones stay.
     *
     * @param  array<string, mixed>  $fields
     * @return array{type: SecretType, data: array<string, mixed>}|null
     *
     * @throws ValidationException
     */
    private function credentials(array $fields, ?Secret $currentSecret): ?array
    {
        $version = $fields['snmpver'] ?? null;
        if ($version !== null && (! is_string($version) || ! isset(self::SECRET_TYPE_BY_VERSION[$version]))) {
            throw ValidationException::withMessages(['snmpver' => __('poller.legacy_snmp_version_invalid')]);
        }

        $communityGiven = array_key_exists('community', $fields);
        $v3Given = array_intersect(self::V3_FIELDS, array_keys($fields)) !== [];
        if ($communityGiven && $v3Given) {
            throw ValidationException::withMessages(['community' => __('poller.legacy_snmp_credentials_conflict')]);
        }

        $explicit = $version === null ? null : self::SECRET_TYPE_BY_VERSION[$version];
        $implied = $communityGiven ? SecretType::SnmpCommunity : ($v3Given ? SecretType::SnmpV3 : null);
        $currentType = $currentSecret?->secret_type;

        if ($explicit !== null && $implied !== null && $explicit !== $implied) {
            throw ValidationException::withMessages(['snmpver' => __('poller.legacy_snmp_version_fields_mismatch', ['version' => $version])]);
        }

        if ($implied === null) {
            // no credentials sent: the version has to fit the ones the method has
            if ($explicit === SecretType::SnmpV3 && $currentType !== SecretType::SnmpV3
                || $explicit === SecretType::SnmpCommunity && $currentType === SecretType::SnmpV3) {
                throw ValidationException::withMessages(['snmpver' => __('poller.legacy_snmp_version_secret_mismatch', ['version' => $version])]);
            }

            return null;
        }

        if ($explicit === null && $currentType !== null && $implied !== $currentType) {
            throw ValidationException::withMessages(['snmpver' => __('poller.legacy_snmp_version_required')]);
        }

        return $implied === SecretType::SnmpCommunity
            ? ['type' => $implied, 'data' => $this->communityData($fields)]
            : ['type' => $implied, 'data' => $this->v3Data($fields, $currentSecret)];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function communityData(array $fields): array
    {
        $community = is_scalar($fields['community']) ? (string) $fields['community'] : $fields['community'];
        $data = ['community' => $community];
        Validator::make($data, SecretType::SnmpCommunity->definition()->rules())->validate();

        return $data;
    }

    /**
     * The v3 fields given over the current v3 credentials, as the level uses them.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function v3Data(array $fields, ?Secret $currentSecret): array
    {
        $given = Arr::only($fields, self::V3_FIELDS);
        foreach ($given as $field => $value) {
            if ($value !== null && ! is_scalar($value)) {
                throw ValidationException::withMessages([$field => __('poller.legacy_snmp_field_scalar', ['field' => $field])]);
            }
        }
        $given = array_map(fn ($value) => $value === null ? null : (string) $value, $given);
        // a complete replacement does not need the old credentials, so it also works when they can not be decrypted
        $current = $this->isCompleteV3($given) ? null : $this->currentV3Data($currentSecret);

        // an omitted level stays as it is, so clearing a password does not lower the security unasked
        $level = $given['authlevel'] ?? $current['authlevel'] ?? $this->levelOfPasswords($given);
        if (! is_string($level) || ! isset(self::V3_FIELDS_BY_LEVEL[$level])) {
            throw ValidationException::withMessages(['authlevel' => __('poller.legacy_snmp_level_invalid')]);
        }

        $unused = [];
        foreach (array_diff(self::V3_FIELDS, ['authlevel'], self::V3_FIELDS_BY_LEVEL[$level]) as $field) {
            if (($given[$field] ?? null) !== null) {
                $unused[$field] = __('poller.legacy_snmp_field_unused', ['field' => $field, 'level' => $level]);
            }
        }
        if ($unused !== []) {
            throw ValidationException::withMessages($unused);
        }

        // a null clears a field of the current credentials
        $data = array_filter(array_merge($current ?? [], $given), fn ($value) => $value !== null);
        $data = SnmpV3SecretData::fromArray([
            ...Arr::only($data, self::V3_FIELDS_BY_LEVEL[$level]),
            'authlevel' => $level,
        ])->toArray();

        Validator::make($data, SecretType::SnmpV3->definition()->rules())->validate();
        // net-snmp refuses shorter passphrases
        Validator::make(array_filter(Arr::only($given, ['authpass', 'cryptopass']), fn ($value) => $value !== null), [
            'authpass' => ['string', 'min:8'],
            'cryptopass' => ['string', 'min:8'],
        ])->validate();

        return $data;
    }

    /**
     * The level is named and so is every field it uses.
     *
     * @param  array<string, string|null>  $given
     */
    private function isCompleteV3(array $given): bool
    {
        $fields = self::V3_FIELDS_BY_LEVEL[$given['authlevel'] ?? ''] ?? null;

        return $fields !== null && collect($fields)->every(fn (string $field) => ($given[$field] ?? null) !== null);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function currentV3Data(?Secret $currentSecret): ?array
    {
        if ($currentSecret?->secret_type !== SecretType::SnmpV3) {
            return null;
        }

        try {
            return $currentSecret->data;
        } catch (SecretDecryptionException) { // @phpstan-ignore catch.neverThrown (the data attribute decrypts on read)
            throw ValidationException::withMessages(['snmpver' => __('poller.legacy_snmp_secret_unreadable')]);
        }
    }

    /**
     * The level of new credentials that do not name it: the passwords given decide.
     *
     * @param  array<string, mixed>  $given
     */
    private function levelOfPasswords(array $given): string
    {
        if (blank($given['authpass'] ?? null)) {
            return 'noAuthNoPriv';
        }

        return blank($given['cryptopass'] ?? null) ? 'authNoPriv' : 'authPriv';
    }

    /**
     * The credentials as they are compared. Stored SNMP v3 data may leave out the defaults and the fields
     * the level does not use, the data built here always has them.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalized(SecretType $type, array $data): array
    {
        if ($type === SecretType::SnmpV3) {
            $level = is_string($data['authlevel'] ?? null) ? $data['authlevel'] : SnmpV3SecretDefinition::DEFAULT_AUTHLEVEL;
            $data = SnmpV3SecretData::fromArray([
                ...Arr::only($data, self::V3_FIELDS_BY_LEVEL[$level] ?? ['authname']),
                'authlevel' => $level,
            ])->toArray();
        }
        ksort($data);

        return $data;
    }

    /**
     * Strictly, a community 1234567 is not the same as 01234567 although PHP compares those numeric strings as equal.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function sameData(SecretType $type, array $a, array $b): bool
    {
        return $this->normalized($type, $a) === $this->normalized($type, $b);
    }

    /**
     * A secret the user can access that already holds the same credentials, so devices share it instead of each adding one.
     */
    private function existingSecret(Secret $new): ?Secret
    {
        $query = Secret::where('secret_type', $new->secret_type);
        if ($user = auth()->user()) {
            $query->hasAccess($user);
        }

        return $query->get()->first(function (Secret $secret) use ($new): bool {
            try {
                return $this->sameData($new->secret_type, $secret->data, $new->data);
            } catch (SecretDecryptionException) {
                return false;
            }
        });
    }
}
