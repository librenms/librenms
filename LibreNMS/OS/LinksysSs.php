<?php

namespace LibreNMS\OS;

use App\Facades\PortCache;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use LibreNMS\Polling\Data\PortPower;
use SnmpQuery;

class LinksysSs extends OS implements PoePolling
{
    /**
     * @return array<int, PortPower>
     */
    public function pollPoe(): array
    {
        $power = [];
        $supplies = SnmpQuery::walk([
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable',
            'LINKSYS-POE-MIB::rlPethPsePortPowerLimit',
            'LINKSYS-POE-MIB::rlPethPsePortOutputPower',
        ])->throwIfConnectionError()->valuesByIndex();

        foreach ($supplies as $index => $supply) {
            $port_id = PortCache::getIdFromIfIndex(explode('.', (string) $index)[1] ?? null, $this->getDevice());
            if ($port_id && isset($supply['POWER-ETHERNET-MIB::pethPsePortAdminEnable'])) {
                $limit = $supply['LINKSYS-POE-MIB::rlPethPsePortPowerLimit'] ?? null;
                $power[$port_id] = new PortPower(
                    available: $limit,
                    consumption: $supply['LINKSYS-POE-MIB::rlPethPsePortOutputPower'] ?? null,
                    enabled: PortPower::adminEnabled($supply['POWER-ETHERNET-MIB::pethPsePortAdminEnable']),
                );
            }
        }

        return $power;
    }
}
