<?php

namespace App\Actions\Device;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Polling\Method\PollingMethodRegistry;

readonly class BuildDefaultPollingMethods
{
    public function __construct(
        private PollingMethodRegistry $pollingMethods,
        private ResolvePollingMethodSecret $resolveSecret,
    ) {
    }

    /**
     * Build a single candidate or transient polling method with its secret relation.
     *
     * @param  array<string, mixed>  $data
     * @param  string  $errorKeyPrefix  prefix for the validation error keys, where the data is nested in the request
     */
    public function buildMethod(Device $device, PollingMethodType $type, array $data = [], string $errorKeyPrefix = ''): DevicePollingMethod
    {
        $method = $this->pollingMethods->get($type);
        $pollingMethod = new DevicePollingMethod([
            'method_type' => $type,
            'enabled' => (bool) ($data['enabled'] ?? true),
            'affects_availability' => (bool) ($data['affects_availability'] ?? $method->defaultAffectsAvailability()),
            'settings' => $method->definition()->filterOverrides($data['settings'] ?? []),
        ]);
        $pollingMethod->setRelation('device', $device);

        $secret = $this->resolveSecret->execute($device, $type, $data, $errorKeyPrefix);
        // A v3 selection is represented by the secret type, so it is not in the stored settings.
        $version = $type === PollingMethodType::Snmp ? ($data['settings']['version'] ?? null) : null;
        $requiredSecretType = is_string($version) ? (SnmpConfig::SECRET_TYPE_BY_VERSION[$version] ?? null) : null;

        if ($secret !== null) {
            if ($requiredSecretType !== null && $secret->secret_type !== $requiredSecretType) {
                throw ValidationException::withMessages([
                    $errorKeyPrefix . 'settings.version' => __('poller.snmp_version_secret_mismatch', [
                        'version' => $version,
                        'type' => $requiredSecretType->label(),
                    ]),
                ]);
            }

            $pollingMethod->setRelation('secret', $secret);
            if ($secret->exists) {
                $pollingMethod->secret_id = $secret->id;
            }
        } elseif ($requiredSecretType !== null || isset($data['secret_type'])) {
            $pollingMethod->defaultSecretType = $requiredSecretType ?? $method->secretTypeFrom($data['secret_type'] ?? null);
        }

        return $pollingMethod;
    }

    /**
     * Build default polling methods collection for a new device.
     *
     * @param  array<string, mixed>  $input
     * @param  string  $errorKeyPrefix  prefix for the validation error keys of the methods, where they are nested in the request
     * @return Collection<int, DevicePollingMethod>
     */
    public function execute(Device $device, array $input = [], string $errorKeyPrefix = ''): Collection
    {
        $pollingMethods = collect();

        if (isset($input['methods'])) {
            $methodsData = $input['methods'];
        } else {
            $methodsData = [];
            $types = collect(PollingMethodType::known())->sortBy(
                fn (PollingMethodType $type): int => $this->pollingMethods->get($type)->defaultCreationOrder(),
            );
            foreach ($types as $type) {
                $data = $this->pollingMethods->get($type)->defaultCreationInput();
                if ($data !== null) {
                    $methodsData[$type->value] = $data;
                }
            }
        }

        foreach ($methodsData as $methodName => $data) {
            if (empty($data['active'])) {
                continue;
            }

            $type = PollingMethodType::tryFromKnown($methodName);
            if ($type !== null) {
                $pollingMethods->push($this->buildMethod($device, $type, $data, $errorKeyPrefix === '' ? '' : "$errorKeyPrefix$methodName."));
            }
        }

        return $pollingMethods;
    }
}
