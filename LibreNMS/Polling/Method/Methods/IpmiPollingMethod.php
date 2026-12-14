<?php

namespace LibreNMS\Polling\Method\Methods;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use LibreNMS\Data\Source\Ipmitool;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Exceptions\IpmiConnectionFailed;
use LibreNMS\Polling\Method\Config\IpmiConfig;
use LibreNMS\Polling\Method\Config\PollingMethodConfig;
use LibreNMS\Polling\Method\DataSources\IpmiDataSource;
use LibreNMS\Polling\Method\Definitions\IpmiDefinition;
use LibreNMS\Polling\Method\ProbeResult;
use LibreNMS\Polling\Secrets\Data\IpmiSecretData;

/**
 * @extends PollingMethod<IpmiConfig>
 */
final class IpmiPollingMethod extends PollingMethod
{
    public function definition(): IpmiDefinition
    {
        return new IpmiDefinition;
    }

    public function defaultAffectsAvailability(): bool
    {
        return false;
    }

    /**
     * Port and timeout are only passed to ipmitool when set.
     *
     * @return array{hostname: string, port: ?int, ciphersuite: int, timeout: ?int, type: string}
     */
    public function defaults(?Device $device = null): array
    {
        return [
            'hostname' => $device->hostname ?? '',
            'port' => null,
            'ciphersuite' => 0,
            'timeout' => null,
            'type' => '', // detected
        ];
    }

    public function config(Device $device, ?DevicePollingMethod $deviceMethod = null): IpmiConfig
    {
        $settings = ($deviceMethod->settings ?? []) + $this->defaults($device);
        $secret = $this->secretData($deviceMethod?->secret) ?? new IpmiSecretData;
        assert($secret instanceof IpmiSecretData);

        return new IpmiConfig(
            hostname: $settings['hostname'],
            username: $secret->username,
            password: $secret->password,
            kgKey: $secret->kgKey,
            port: $settings['port'],
            ciphersuite: $settings['ciphersuite'],
            timeout: $settings['timeout'],
            type: $settings['type'],
        );
    }

    public function dataSourceClass(): string
    {
        return IpmiDataSource::class;
    }

    public function dataSource(Device $device, PollingMethodConfig $config, ProbeResult $result): IpmiDataSource
    {
        assert($config instanceof IpmiConfig);

        return new IpmiDataSource($config, $result);
    }

    /**
     * Reads the sensor data records, the data source polls the sensors from them.
     * A detected interface type is stored, so it is not detected again.
     */
    public function probe(Device $device, PollingMethodConfig $config): ProbeResult
    {
        assert($config instanceof IpmiConfig);

        $ipmi = new Ipmitool($config);

        try {
            $sdr = $ipmi->sdr();
        } catch (IpmiConnectionFailed $ipmiConnectionFailed) {
            return ProbeResult::failure(errorMessage: $ipmiConnectionFailed->getMessage());
        }

        $deviceMethod = $device->pollingMethod(PollingMethodType::Ipmi);
        if ($deviceMethod instanceof DevicePollingMethod && $ipmi->type() !== $config->type) {
            $deviceMethod->settings = [...$deviceMethod->settings ?? [], 'type' => $ipmi->type()];
        }

        return ProbeResult::success(['sdr' => $sdr]);
    }

    /**
     * @return SecretType[]
     */
    public function secretTypes(): array
    {
        return [SecretType::Ipmi];
    }
}
