<?php

namespace LibreNMS\OS;

use App\Facades\PortCache;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use LibreNMS\Polling\Data\PortPower;
use SnmpQuery;

class Netonix extends OS implements PoePolling
{
    public function pollPoe(): array
    {
        $power = [];
        foreach (SnmpQuery::walk('NETONIX-SWITCH-MIB::poeStatus')->throwIfConnectionError()->valuesByIndex() as $ifIndex => $row) {
            $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
            if ($portId === null) {
                continue;
            }

            $status = match (strtolower(trim((string) $row['NETONIX-SWITCH-MIB::poeStatus']))) {
                '1', 'off' => PoeStatus::Off,
                '2', '24v' => PoeStatus::Passive24v,
                '3', '48v' => PoeStatus::Passive48v,
                '4', '24vh' => PoeStatus::Passive24vh,
                '5', '48vh' => PoeStatus::Passive48vh,
                default => PoeStatus::Unknown,
            };
            $power[$portId] = new PortPower(status: $status, enabled: $status === PoeStatus::Off ? false : $status->impliesEnabled());
        }

        return $power;
    }
}
