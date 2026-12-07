<?php

namespace LibreNMS\Polling\Method\Methods;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use LibreNMS\Data\Source\EyepowerClient;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Polling\Method\Config\EyepowerConfig;
use LibreNMS\Polling\Method\Config\PollingMethodConfig;
use LibreNMS\Polling\Method\DataSources\EyepowerDataSource;
use LibreNMS\Polling\Method\Definitions\EyepowerDefinition;
use LibreNMS\Polling\Method\ProbeResult;
use RuntimeException;

/** @extends PollingMethod<EyepowerConfig> */
final class EyepowerPollingMethod extends PollingMethod
{
    public function definition(): EyepowerDefinition
    {
        return new EyepowerDefinition;
    }

    public function defaultAffectsAvailability(): bool
    {
        return false;
    }

    public function defaults(?Device $device = null): array
    {
        return ['port' => 1243, 'timeout' => 5];
    }

    public function config(Device $device, ?DevicePollingMethod $deviceMethod = null): EyepowerConfig
    {
        $settings = $this->definition()->filterOverrides($deviceMethod->settings ?? []) + $this->defaults();

        return new EyepowerConfig($device->pollerTarget(), $settings['port'], $settings['timeout']);
    }

    public function probe(Device $device, PollingMethodConfig $config): ProbeResult
    {
        assert($config instanceof EyepowerConfig);

        try {
            return ProbeResult::success((new EyepowerClient)->read($config->hostname, $config->port, $config->timeout));
        } catch (RuntimeException $e) {
            return ProbeResult::failure(errorMessage: $e->getMessage());
        }
    }

    public function enrichDeviceMetadata(Device $device): void
    {
        if (in_array($device->os, ['generic', 'ping'], true)) {
            $device->os = 'eyepower';
            $device->type = 'power';
            $device->serial = $this->probe($device, $this->config($device, $device->pollingMethod(PollingMethodType::Eyepower)))->stat('serial');
        }
    }

    public function dataSourceClass(): string
    {
        return EyepowerDataSource::class;
    }

    public function dataSource(Device $device, PollingMethodConfig $config, ProbeResult $result): EyepowerDataSource
    {
        return new EyepowerDataSource($result->stat('sensors', []));
    }
}
