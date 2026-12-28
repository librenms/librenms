<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use SnmpQuery;

class GrandstreamSw extends OS implements PoeDiscovery, PoePolling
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
        $ports = SnmpQuery::walk('GRANDSTREAM-GWN-PRODUCTS-L2-LITE-SWITCH-MIB::poeExtPortOutputPower')->throwIfConnectionError()->valuesByIndex();

        return collect($ports)->map(fn (array $port): PortPoe => new PortPoe([
            'consumption' => $port['GRANDSTREAM-GWN-PRODUCTS-L2-LITE-SWITCH-MIB::poeExtPortOutputPower'] / 1000, // mW
        ]));
    }
}
