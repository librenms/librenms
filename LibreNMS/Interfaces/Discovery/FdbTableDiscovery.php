<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use Illuminate\Support\Collection;

interface FdbTableDiscovery
{
    /**
     * Discover the forwarding database of the device.
     * The OS base class reads Q-BRIDGE-MIB and BRIDGE-MIB. Devices with a vendor MIB should override this and
     * call the parent when it returns no data. Devices with a quirky standard MIB should override fdbBridgePorts()
     * to fix how the table is read, or fdbPortId() to fix how bridge ports are resolved.
     * The vlan attribute is the VLAN number, or null when unknown or not reported.
     *
     * @return Collection<int, \App\Models\PortsFdb>
     */
    public function discoverFdbTable(): Collection;
}
