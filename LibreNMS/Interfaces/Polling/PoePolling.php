<?php

namespace LibreNMS\Interfaces\Polling;

use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface PoePolling
{
    /**
     * Poll power over Ethernet readings in watts and the status of the device's ports.
     * The module updates the readings of ports already registered by discovery.
     * Call throwIfConnectionError() on required queries so a device that did not answer keeps its readings.
     * Leave enabled null when the device does not report it, it is implied from the status or the power draw.
     *
     * @return Collection<int, PortPoe>
     *
     * @throws SnmpConnectionException when the device did not answer, the last readings are kept
     */
    public function pollPoe(): Collection;
}
