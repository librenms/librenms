<?php

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use SnmpQuery;

class Netonix extends OS implements PoePolling
{
    /**
     * @return Collection<int, PortPoe>
     */
    public function pollPoe(): Collection
    {
        $power = new Collection;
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
            $power->push(new PortPoe([
                'port_id' => $portId,
                'status' => $status,
                'enabled' => $status === PoeStatus::Off ? false : $status->impliesEnabled(),
            ]));
        }

        return $power;
    }
}
