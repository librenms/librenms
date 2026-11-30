<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use LibreNMS\Polling\Data\PortPower;
use SnmpQuery;

trait CiscoPowerEthernet
{
    /**
     * @return array<int, PortPower>
     */
    public function pollPoe(): array
    {
        $supplies = SnmpQuery::walk([
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAvailable',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrConsumption',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortMaxPwrDrawn',
        ])->throwIfConnectionError()->valuesByIndex();
        if (empty($supplies)) {
            return [];
        }

        // supplies are indexed by group.port
        $ifIndexes = SnmpQuery::walk('CISCO-STACK-MIB::portIfIndex')->throwIfConnectionError()->pluck('CISCO-STACK-MIB::portIfIndex');
        if (empty($ifIndexes)) {
            foreach ($this->getDevice()->ports as $port) {
                // Catalyst 9x00 skips the subslot: ...EthernetX/Y/Z is X.Z
                if (preg_match('#^[a-z]+ethernet(\d+)/(\d+)(?:/(\d+))?$#i', (string) $port->ifDescr, $matches)) {
                    $ifIndexes[$matches[1] . '.' . ($matches[3] ?? $matches[2])] = $port->ifIndex;
                }
            }
        }

        $power = [];
        foreach ($supplies as $index => $supply) {
            $port_id = PortCache::getIdFromIfIndex($ifIndexes[$index] ?? null, $this->getDevice());
            if ($port_id) {
                $power[$port_id] = new PortPower(
                    $supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated'] ?? null,
                    $supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAvailable'] ?? null,
                    $supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrConsumption'] ?? null,
                    $supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortMaxPwrDrawn'] ?? null,
                    enabled: PortPower::adminEnabled($supply['POWER-ETHERNET-MIB::pethPsePortAdminEnable'] ?? null),
                );
            }
        }

        return $power;
    }
}
