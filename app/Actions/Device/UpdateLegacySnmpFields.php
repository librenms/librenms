<?php

namespace App\Actions\Device;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\PortAssociationMode;
use LibreNMS\Enum\SecretType;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Polling\Method\PollingMethodRegistry;

/**
 * Save the SNMP fields that used to be device columns to the device's SNMP polling method and secret.
 */
readonly class UpdateLegacySnmpFields
{
    public const array FIELDS = [
        'snmp_disable',
        'snmpver',
        'port',
        'transport',
        'timeout',
        'retries',
        'port_association_mode',
        'community',
        'authlevel',
        'authname',
        'authpass',
        'authalgo',
        'cryptopass',
        'cryptoalgo',
    ];

    private const array SETTINGS = ['port', 'transport', 'timeout', 'retries', 'port_association_mode'];
    private const array V3_FIELDS = ['authlevel', 'authname', 'authpass', 'authalgo', 'cryptopass', 'cryptoalgo'];

    public function __construct(
        private PollingMethodRegistry $pollingMethods,
        private SetDeviceAvailability $setDeviceAvailability,
    ) {
    }

    /**
     * Changed credentials update the device's secret when only this device uses it, otherwise a new secret is created.
     * Fields that are not legacy SNMP fields are ignored.
     *
     * @param  array<string, mixed>  $fields  legacy field values keyed by field name
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function execute(Device $device, array $fields, User $user): void
    {
        $fields = Arr::only($fields, self::FIELDS);
        if (empty($fields)) {
            return;
        }

        Validator::make($fields, ['snmpver' => ['nullable', Rule::in(array_keys(SnmpConfig::SECRET_TYPE_BY_VERSION))]])->validate();

        $method = $this->pollingMethods->get(PollingMethodType::Snmp);
        $deviceMethod = $device->pollingMethod(PollingMethodType::Snmp) ?? new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp,
            'affects_availability' => $method->defaultAffectsAvailability(),
        ]);

        if (array_key_exists('snmp_disable', $fields)) {
            $deviceMethod->enabled = ! filter_var($fields['snmp_disable'], FILTER_VALIDATE_BOOLEAN);
        }

        $settings = Arr::only($fields, self::SETTINGS);
        if (is_numeric($settings['port_association_mode'] ?? null)) {
            $settings['port_association_mode'] = PortAssociationMode::getName((int) $settings['port_association_mode']) ?? $settings['port_association_mode'];
        }
        if (isset($fields['snmpver']) && $fields['snmpver'] !== 'v3') {
            $settings['version'] = $fields['snmpver'];
        }
        $definition = $method->definition();
        Validator::make($settings, Arr::only($definition->rules(), array_keys($settings)))->validate();
        $deviceMethod->settings = $definition->filterOverrides([...$deviceMethod->settings ?? [], ...$settings]);

        $secret = $this->secret($device, $deviceMethod->secret, $fields);
        if ($secret instanceof Secret) {
            Gate::forUser($user)->authorize($secret->exists ? 'update' : 'create', Secret::class);
        }

        DB::transaction(function () use ($device, $deviceMethod, $secret): void {
            if ($secret instanceof Secret) {
                $secret->save();
                $deviceMethod->secret()->associate($secret);
            }
            $device->pollingMethods()->save($deviceMethod);
        });
        $device->unsetRelation('pollingMethods');

        if ($deviceMethod->wasRecentlyCreated || $deviceMethod->wasChanged('enabled')) {
            $this->setDeviceAvailability->execute($device);
        }
    }

    /**
     * The secret to save for the given credentials, null when the secret does not change.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException
     */
    private function secret(Device $device, ?Secret $current, array $fields): ?Secret
    {
        $type = $this->secretType($current?->secret_type, $fields);
        if (! $type instanceof SecretType) {
            return null;
        }

        $sameType = $current?->secret_type === $type;
        $given = Arr::only($fields, $type === SecretType::SnmpV3 ? self::V3_FIELDS : ['community']);
        if ($sameType && empty($given)) {
            return null;
        }

        $definition = $type->definition();
        $data = array_filter(
            [...($sameType ? $current->data : $definition->schemaDefaults()), ...$given],
            fn (mixed $value): bool => $value !== null && $value !== '',
        );
        Validator::make($data, $definition->rules())->validate();

        if ($sameType) {
            if ($this->sameData($data, $current->data)) {
                return null;
            }

            if ($current->isOnlyUsedBy($device)) {
                $current->data = $data;

                return $current;
            }
        }

        return new Secret([
            'secret_type' => $type,
            'description' => Secret::defaultDescription(PollingMethodType::Snmp, $device->hostname),
            'data' => $data,
        ]);
    }

    /**
     * The secret type the fields select: by snmpver, or by which credentials are given. Otherwise the current type.
     *
     * @param  array<string, mixed>  $fields
     */
    private function secretType(?SecretType $current, array $fields): ?SecretType
    {
        if (isset($fields['snmpver'])) {
            return SnmpConfig::SECRET_TYPE_BY_VERSION[$fields['snmpver']];
        }

        $hasCommunity = array_key_exists('community', $fields);
        $hasV3 = Arr::hasAny($fields, self::V3_FIELDS);

        if ($hasCommunity && ! $hasV3) {
            return SecretType::SnmpCommunity;
        }

        if ($hasV3 && ! $hasCommunity) {
            return SecretType::SnmpV3;
        }

        return $current;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $original
     */
    private function sameData(array $data, array $original): bool
    {
        ksort($data);
        ksort($original);

        return $data === $original;
    }
}
