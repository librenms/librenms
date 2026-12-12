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
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;

/**
 * Save the SNMP fields that used to be device columns to the device's SNMP polling method and secret.
 */
readonly class UpdateLegacySnmpFields
{
    /**
     * Settings and credentials have the same names as the fields of their definitions.
     */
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

    public function __construct(
        private SnmpPollingMethod $snmp,
        private SetDeviceAvailability $setDeviceAvailability,
    ) {
    }

    /**
     * Credentials update the device's secret when only this device uses it, otherwise they are saved to a new secret.
     *
     * @param  array<string, mixed>  $fields  other fields are ignored
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function execute(Device $device, array $fields, User $user): void
    {
        $fields = $this->validated(Arr::only($fields, self::FIELDS));
        if (empty($fields)) {
            return;
        }

        $method = $device->pollingMethod(PollingMethodType::Snmp) ?? new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp,
            'affects_availability' => $this->snmp->defaultAffectsAvailability(),
        ]);

        if (isset($fields['snmp_disable'])) {
            $method->enabled = ! filter_var($fields['snmp_disable'], FILTER_VALIDATE_BOOLEAN);
        }
        $method->settings = $this->snmp->definition()->filterOverrides([...$method->settings ?? [], ...$this->settings($fields)]);

        $secret = $this->changedSecret($device, $method->secret, $fields);
        if ($secret instanceof Secret) {
            Gate::forUser($user)->authorize($secret->exists ? 'update' : 'create', Secret::class);
        }

        DB::transaction(function () use ($device, $method, $secret): void {
            if ($secret instanceof Secret) {
                $secret->save();
                $method->secret()->associate($secret);
            }
            $device->pollingMethods()->save($method);
        });

        $device->unsetRelation('pollingMethods');
        $this->setDeviceAvailability->execute($device);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validated(array $fields): array
    {
        // port association mode used to be stored as an id
        if (is_numeric($fields['port_association_mode'] ?? null)) {
            $fields['port_association_mode'] = PortAssociationMode::getName((int) $fields['port_association_mode']) ?? $fields['port_association_mode'];
        }

        Validator::make($fields, [
            ...Arr::only($this->snmp->definition()->rules(), self::FIELDS),
            'snmpver' => ['nullable', Rule::in(array_keys(SnmpConfig::SECRET_TYPE_BY_VERSION))],
        ])->validate();

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function settings(array $fields): array
    {
        $settings = Arr::only($fields, array_keys($this->snmp->definition()->fields()));

        // v3 is the secret type, not a setting
        if (in_array($fields['snmpver'] ?? null, ['v1', 'v2c'], true)) {
            $settings['version'] = $fields['snmpver'];
        }

        return $settings;
    }

    /**
     * The secret with the credentials applied, null when it does not change.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException
     */
    private function changedSecret(Device $device, ?Secret $current, array $fields): ?Secret
    {
        $type = $this->secretType($fields);
        if (! $type instanceof SecretType) {
            return null;
        }

        $definition = $type->definition();
        $secret = $current?->secret_type === $type ? $current : new Secret([
            'secret_type' => $type,
            'data' => $definition->schemaDefaults(),
        ]);

        $secret->data = [...$secret->data, ...Arr::only($fields, array_keys($definition->fields()))];
        Validator::make($secret->data, $definition->rules())->validate();

        if (! $secret->isDirty()) {
            return null;
        }

        // other devices keep their credentials
        if ($secret->exists && ! $secret->isOnlyUsedBy($device)) {
            $secret = $secret->replicate(['description']);
        }

        $secret->description ??= Secret::defaultDescription(PollingMethodType::Snmp, $device->hostname);

        return $secret;
    }

    /**
     * Selected by snmpver, or else by the credentials given.
     *
     * @param  array<string, mixed>  $fields
     */
    private function secretType(array $fields): ?SecretType
    {
        if (isset($fields['snmpver'])) {
            return SnmpConfig::SECRET_TYPE_BY_VERSION[$fields['snmpver']];
        }

        if (array_key_exists('community', $fields)) {
            return SecretType::SnmpCommunity;
        }

        return Arr::hasAny($fields, array_keys(SecretType::SnmpV3->definition()->fields())) ? SecretType::SnmpV3 : null;
    }
}
