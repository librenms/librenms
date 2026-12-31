<?php

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use SnmpQuery;

class Netonix extends OS implements PoeDiscovery, PoePolling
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
        return collect(SnmpQuery::walk('NETONIX-SWITCH-MIB::poeStatus')->throwIfConnectionError()->valuesByIndex())
            ->map(function (array $row): PortPoe {
                $status = match (strtolower(trim((string) $row['NETONIX-SWITCH-MIB::poeStatus']))) {
                    '1', 'off' => PoeStatus::Off,
                    '2', '24v' => PoeStatus::Passive24v,
                    '3', '48v' => PoeStatus::Passive48v,
                    '4', '24vh' => PoeStatus::Passive24vh,
                    '5', '48vh' => PoeStatus::Passive48vh,
                    default => PoeStatus::Unknown,
                };

                return new PortPoe([
                    'status' => $status,
                    'enabled' => $status === PoeStatus::Off ? false : $status->impliesEnabled(),
                ]);
            });
    }
}
