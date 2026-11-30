<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use LibreNMS\Polling\Data\PortPower;
use SnmpQuery;

trait MarvellPowerEthernet
{
    /** @return array<int, PortPower> */
    protected function pollMarvellPoe(string $mib): array
    {
        $output = "{$mib}::rlPethPsePortOutputPower";
        $operatingLimit = "{$mib}::rlPethPsePortOperPowerLimit";
        $configuredLimit = "{$mib}::rlPethPsePortPowerLimit";
        $adminEnable = 'POWER-ETHERNET-MIB::pethPsePortAdminEnable';
        $rows = SnmpQuery::walk([$output, $operatingLimit, $configuredLimit, $adminEnable])->throwIfConnectionError()->table(2);

        $power = [];
        foreach ($rows as $ports) {
            foreach ($ports as $ifIndex => $row) {
                $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
                if ($portId !== null && isset($row[$output])) {
                    $power[$portId] = new PortPower(
                        available: $row[$operatingLimit] ?? $row[$configuredLimit] ?? null,
                        consumption: $row[$output],
                        enabled: PortPower::adminEnabled($row[$adminEnable] ?? null),
                    );
                }
            }
        }

        return $power;
    }
}
