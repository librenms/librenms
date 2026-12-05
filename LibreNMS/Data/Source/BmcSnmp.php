<?php

namespace LibreNMS\Data\Source;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use Illuminate\Support\Collection;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Polling\Method\Config\BmcConfig;
use LibreNMS\Polling\Secrets\Data\SnmpV3SecretData;
use LibreNMS\Polling\Secrets\Definitions\SnmpV3SecretDefinition;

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

        $queryMethod = new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp,
            'enabled' => true,
            'settings' => $snmp->settings ?? [],
        ]);
        $secret = self::secret($config);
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

    /**
     * The credential of the config, so the query uses the same credential as the check, even before a candidate is saved.
     */
    public static function secret(BmcConfig $config): ?Secret
    {
        if ($config->version === 'v3') {
            return new Secret([
                'description' => 'BMC ' . $config->hostname,
                'secret_type' => SecretType::SnmpV3,
                'data' => new SnmpV3SecretData(
                    authname: $config->authname,
                    authlevel: $config->authlevel ?? SnmpV3SecretDefinition::DEFAULT_AUTHLEVEL,
                    authpass: $config->authpass,
                    authalgo: $config->authalgo ?? SnmpV3SecretDefinition::DEFAULT_AUTHALGO,
                    cryptoalgo: $config->cryptoalgo ?? SnmpV3SecretDefinition::DEFAULT_CRYPTOALGO,
                    cryptopass: $config->cryptopass,
                )->toArray(),
            ]);
        }

        if ($config->community === null) {
            return null;
        }

        return new Secret([
            'description' => 'BMC ' . $config->hostname,
            'secret_type' => SecretType::SnmpCommunity,
            'data' => ['community' => $config->community],
        ]);
    }
}
