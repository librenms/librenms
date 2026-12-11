<?php

namespace LibreNMS\Interfaces\Polling;

use App\Models\Port;
use Illuminate\Support\Collection;
use LibreNMS\Ports\PortSample;

interface PortDataSource
{
    /**
     * Discover the interfaces as unsaved ports, including speed and duplex.
     * Leave out an attribute that is not reported, so the stored value is kept.
     * Throw when a failed or incomplete read makes it unsafe to retire missing ports.
     *
     * @return Collection<int, Port>
     */
    public function discoverPorts(): Collection;

    /**
     * Measure discovered interfaces and report their current names.
     *
     * @param  Collection<int, Port>  $ports  Enabled ports, keyed by ifIndex
     * @return array<int, PortSample> Keyed by ifIndex
     */
    public function pollPorts(Collection $ports, bool $selected): array;
}
