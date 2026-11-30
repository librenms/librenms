<?php

namespace LibreNMS\OS;

use App\Facades\PortCache;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use LibreNMS\Polling\Data\PortPower;
use SnmpQuery;

class Netonix extends OS implements PoePolling
{
    public function pollPoe(): array
    {
        $power = [];
        foreach (SnmpQuery::walk('NETONIX-SWITCH-MIB::poeStatus')->valuesByIndex() as $ifIndex => $row) {
            $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
            if ($portId === null) {
                continue;
            }

            $status = match (strtolower(trim((string) $row['NETONIX-SWITCH-MIB::poeStatus']))) {
                '1', 'off' => 'off',
                '2', '24v' => '24v',
                '3', '48v' => '48v',
                '4', '24vh' => '24vh',
                '5', '48vh' => '48vh',
                default => 'unknown',
            };
            $power[$portId] = new PortPower(status: $status, enabled: match ($status) {
                'off' => false,
                'unknown' => null,
                default => true,
            });
        }

        return $power;
    }
}
