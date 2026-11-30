<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use LibreNMS\Polling\Data\PortPower;
use SnmpQuery;

trait MikrotikPowerEthernet
{
    /** @return array<int, PortPower> */
    public function pollPoe(): array
    {
        $statusOid = 'MIKROTIK-MIB::mtxrPOEStatus';
        $powerOid = 'MIKROTIK-MIB::mtxrPOEPower';
        $rows = SnmpQuery::displayHints(false)->walk([$statusOid, $powerOid])->valuesByIndex();

        $power = [];
        foreach ($rows as $ifIndex => $row) {
            $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
            if ($portId === null) {
                continue;
            }

            $status = match ((string) ($row[$statusOid] ?? '')) {
                '' => null,
                '1' => 'disabled',
                '2' => 'waiting_for_load',
                '3' => 'on',
                '4' => 'overload',
                '5' => 'short_circuit',
                '6' => 'voltage_low',
                '7' => 'current_low',
                '8' => 'power_reset',
                '9' => 'voltage_high',
                '10' => 'controller_error',
                '11' => 'controller_upgrade',
                '12' => 'poe_in_detected',
                '13' => 'no_valid_psu',
                '14' => 'controller_init',
                '15' => 'low_voltage_too_low',
                default => 'unknown',
            };
            $draw = $row[$powerOid] ?? null;
            $power[$portId] = new PortPower(
                consumption: is_numeric($draw) ? $draw * 100 : null,
                status: $status,
                enabled: match ($status) {
                    'disabled' => false,
                    'waiting_for_load', 'on' => true,
                    default => null,
                },
            );
        }

        return $power;
    }
}
