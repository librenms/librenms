<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling;

use App\Models\Port;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\DataSourceUnavailable;
use LibreNMS\Ports\PortSample;

interface PortDataSource
{
    /**
     * Discover the interfaces as unsaved ports, including speed and duplex.
     * Leave out an attribute that is not reported, so the stored value is kept.
     * Names are stored as given, so trim them and convert them to UTF-8 here and in pollPorts().
     * Throw when a failed or incomplete read makes it unsafe to retire missing ports.
     *
     * @return Collection<int, Port>
     *
     * @throws DataSourceUnavailable when the device does not answer, the stored ports are kept
     */
    public function discoverPorts(): Collection;

    /**
     * Measure discovered interfaces and report their current names.
     *
     * @param  Collection<int, Port>  $ports  Enabled ports, keyed by ifIndex
     * @return array<int, PortSample> Keyed by ifIndex
     *
     * @throws DataSourceUnavailable when the device does not answer, nothing is recorded
     */
    public function pollPorts(Collection $ports): array;
}
