<?php

namespace LibreNMS\Data\Source;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use Illuminate\Support\Collection;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Polling\Method\Config\BmcConfig;

/**
 * Builds a device object that points at the BMC or iDRAC, so the SNMP query
 * runs against the BMC's own address instead of the host's.
 */
final class BmcSnmp
{
    public static function device(Device $device, BmcConfig $config, ?string $os = null): Device
    {
        if ($device->exists) {
            $device->loadMissing('pollingMethods');
            $device->pollingMethods->loadMissing('secret');
        }

        if (! $device->relationLoaded('pollingMethods')) {
            $device->setRelation('pollingMethods', new Collection);
        }

        $snmp = $device->pollingMethod(PollingMethodType::Snmp);
        $bmc = $device->pollingMethod(PollingMethodType::Bmc);

        $queryMethod = new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp,
            'enabled' => true,
            'settings' => $snmp->settings ?? [],
        ]);
        $secret = $bmc->secret ?? $snmp->secret;
        if ($secret !== null) {
            $queryMethod->setRelation('secret', $secret);
        }

        $methods = $device->pollingMethods->reject(fn (DevicePollingMethod $method): bool => $method->method_type === PollingMethodType::Snmp);
        $methods->push($queryMethod);

        $target = new Device($device->getAttributes());
        $target->hostname = $config->hostname;
        $target->overwrite_ip = $config->hostname;
        if ($os !== null) {
            $target->os = $os;
        }
        $target->setRelation('pollingMethods', $methods);

        return $target;
    }
}
