<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Enum\PoeStatus;
use SnmpQuery;

trait MikrotikPowerEthernet
{
    /**
     * @return Collection<int, PortPoe>
     */
    public function discoverPoe(): Collection
    {
        return $this->pollPoe()->map(fn (PortPoe $poe, int|string $ifIndex) => $poe->fill([
            'port_id' => PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
            'poe_index' => (string) $ifIndex,
        ]))->values();
    }

    /**
     * @return Collection<int|string, PortPoe>
     */
    public function pollPoe(): Collection
    {
        $rows = SnmpQuery::displayHints(false)->walk(['MIKROTIK-MIB::mtxrPOEStatus', 'MIKROTIK-MIB::mtxrPOEPower'])->throwIfConnectionError()->valuesByIndex();

        return collect($rows)->map(function (array $row): PortPoe {
            $status = match ((string) ($row['MIKROTIK-MIB::mtxrPOEStatus'] ?? '')) {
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

            return new PortPoe([
                'consumption' => isset($row['MIKROTIK-MIB::mtxrPOEPower']) ? $row['MIKROTIK-MIB::mtxrPOEPower'] / 10 : null, // reported in 0.1W
                'status' => $status,
            ]);
        });
    }
}
