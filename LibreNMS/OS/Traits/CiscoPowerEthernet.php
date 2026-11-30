<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Enum\PoeStatus;
use SnmpQuery;

trait CiscoPowerEthernet
{
    /**
     * @return Collection<int, PortPoe>
     */
    public function pollPoe(): Collection
    {
        $supplies = SnmpQuery::walk([
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable',
            'POWER-ETHERNET-MIB::pethPsePortDetectionStatus',
            'POWER-ETHERNET-MIB::pethPsePortPowerClassifications',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortEnable',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAvailable',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrConsumption',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortMaxPwrDrawn',
        ])->throwIfConnectionError()->valuesByIndex();

        if (empty($supplies)) {
            return new Collection;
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

        $power = new Collection;
        foreach ($supplies as $index => $supply) {
            $port_id = PortCache::getIdFromIfIndex($ifIndexes[$index] ?? null, $this->getDevice());
            if ($port_id) {
                $power->push(new PortPoe([
                    'port_id' => $port_id,
                    'allocated' => isset($supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated']) ? $supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated'] / 1000 : null,
                    'available' => isset($supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAvailable']) ? $supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAvailable'] / 1000 : null,
                    'consumption' => isset($supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrConsumption']) ? $supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrConsumption'] / 1000 : null,
                    'peak' => isset($supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortMaxPwrDrawn']) ? $supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortMaxPwrDrawn'] / 1000 : null,
                    'class' => match ($supply['POWER-ETHERNET-MIB::pethPsePortPowerClassifications'] ?? null) {
                        '1' => 0,
                        '2' => 1,
                        '3' => 2,
                        '4' => 3,
                        '5' => 4,
                        default => null,
                    },
                    'status' => match ($supply['POWER-ETHERNET-MIB::pethPsePortDetectionStatus'] ?? null) {
                        '1' => PoeStatus::Disabled,
                        '2' => PoeStatus::WaitingForLoad, // searching
                        '3' => PoeStatus::On, // deliveringPower
                        '4', '6' => PoeStatus::Fault, // fault, otherFault
                        '5' => PoeStatus::Test,
                        default => null,
                    },
                    'enabled' => match ($supply['POWER-ETHERNET-MIB::pethPsePortAdminEnable'] ?? null) {
                        '1' => true,
                        '2' => false,
                        default => null,
                    } ?? match ($supply['CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortEnable'] ?? null) {
                        '1', '2', '3' => true, // auto, static, limit
                        '4' => false,
                        default => null,
                    },
                ]));
            }
        }

        return $power;
    }
}
