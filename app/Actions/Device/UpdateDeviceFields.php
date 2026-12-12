<?php

namespace App\Actions\Device;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Polling\Method\PollingMethodRegistry;

/**
 * Update device fields, saving legacy SNMP fields to the device's SNMP polling method and secret.
 */
readonly class UpdateDeviceFields
{
    public function __construct(private PollingMethodRegistry $pollingMethods)
    {
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function execute(Device $device, array $fields): bool
    {
        // 'version' is the device os version, the snmp version is 'snmpver'
        $settingKeys = array_diff(array_keys($this->pollingMethods->get(PollingMethodType::Snmp)->definition()->fields()), ['version']);
        $credentialKeys = [...array_keys(SecretType::SnmpCommunity->definition()->fields()), ...array_keys(SecretType::SnmpV3->definition()->fields())];
        $snmpKeys = ['snmpver', ...$settingKeys, ...$credentialKeys];

        return DB::transaction(function () use ($device, $fields, $settingKeys, $credentialKeys, $snmpKeys): bool {
            if (Arr::hasAny($fields, $snmpKeys)) {
                $this->updateSnmp($device, $fields['snmpver'] ?? null, Arr::only($fields, $settingKeys), Arr::only($fields, $credentialKeys));
            }

            return $device->fill(Arr::except($fields, $snmpKeys))->save();
        });
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $credentials
     */
    private function updateSnmp(Device $device, ?string $snmpver, array $settings, array $credentials): void
    {
        $method = $this->pollingMethods->get(PollingMethodType::Snmp);
        $definition = $method->definition();
        Validator::make(['snmpver' => $snmpver, ...$settings], ['snmpver' => 'nullable|in:v1,v2c,v3', ...$definition->rules()])->validate();

        $row = $device->pollingMethod(PollingMethodType::Snmp) ?? new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp,
            'affects_availability' => $method->defaultAffectsAvailability(),
        ]);
        if ($snmpver !== null && $snmpver !== 'v3') {
            $settings['version'] = $snmpver;
        }
        $row->settings = array_replace($row->settings ?? [], $definition->filterOverrides($settings));

        if ($credentials || $snmpver) {
            $this->updateSecret($device, $row, $snmpver, $credentials);
        }

        $device->pollingMethods()->save($row);
        $device->unsetRelation('pollingMethods');
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function updateSecret(Device $device, DevicePollingMethod $row, ?string $snmpver, array $credentials): void
    {
        $original = $row->secret;
        $type = match ($snmpver) {
            'v3' => SecretType::SnmpV3,
            'v1', 'v2c' => SecretType::SnmpCommunity,
            default => $original->secret_type ?? (isset($credentials['community']) ? SecretType::SnmpCommunity : SecretType::SnmpV3),
        };
        $definition = $type->definition();
        $data = array_replace(($original?->secret_type === $type ? $original->data : []) + $definition->schemaDefaults(), $credentials);
        $invalid = array_fill_keys(array_keys(Arr::except($credentials, array_keys($definition->fields()))), 'prohibited');
        Validator::make($data, [...$definition->rules(), ...$invalid])->validate();

        if ($original?->secret_type === $type && $original->data === $data) {
            return;
        }

        // never change credentials that other devices or the defaults use
        $shared = $original && ($original->devices()->where('devices.device_id', '!=', $device->device_id)->exists()
            || in_array($original->id, (array) LibrenmsConfig::get('snmp.default_credentials', [])));
        $secret = $original && ! $shared ? $original : new Secret(['description' => Secret::defaultDescription(PollingMethodType::Snmp, $device->hostname)]);
        Gate::authorize($secret->exists ? 'update' : 'create', $secret->exists ? $secret : Secret::class);
        $secret->fill(['secret_type' => $type, 'data' => $data])->saveOrFail();
        $row->secret()->associate($secret);
    }
}
