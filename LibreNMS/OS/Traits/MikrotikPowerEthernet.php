<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Polling\Data\PortPower;
use SnmpQuery;

trait MikrotikPowerEthernet
{
    /** @return array<int, PortPower> */
    public function pollPoe(): array
    {
        $statusOid = 'MIKROTIK-MIB::mtxrPOEStatus';
        $powerOid = 'MIKROTIK-MIB::mtxrPOEPower';
        $rows = SnmpQuery::displayHints(false)->walk([$statusOid, $powerOid])->throwIfConnectionError()->valuesByIndex();

        $power = [];
        foreach ($rows as $ifIndex => $row) {
            $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
            if ($portId === null) {
                continue;
            }

            $status = match ((string) ($row[$statusOid] ?? '')) {
                '' => null,
                '1' => PoeStatus::Disabled,
                '2' => PoeStatus::WaitingForLoad,
                '3' => PoeStatus::On,
                '4' => PoeStatus::Overload,
                '5' => PoeStatus::ShortCircuit,
                '6' => PoeStatus::VoltageLow,
                '7' => PoeStatus::CurrentLow,
                '8' => PoeStatus::PowerReset,
                '9' => PoeStatus::VoltageHigh,
                '10' => PoeStatus::ControllerError,
                '11' => PoeStatus::ControllerUpgrade,
                '12' => PoeStatus::PoeInDetected,
                '13' => PoeStatus::NoValidPsu,
                '14' => PoeStatus::ControllerInit,
                '15' => PoeStatus::LowVoltageTooLow,
                default => PoeStatus::Unknown,
            };
            $draw = $row[$powerOid] ?? null;
            $power[$portId] = new PortPower(
                consumption: is_numeric($draw) ? $draw * 100 : null,
                status: $status,
                enabled: $status?->impliesEnabled(),
            );
        }

        return $power;
    }
}
