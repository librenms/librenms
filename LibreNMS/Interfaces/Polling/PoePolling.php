<?php

namespace LibreNMS\Interfaces\Polling;

use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Polling\Data\PortPower;

interface PoePolling
{
    /**
     * Poll power over Ethernet readings and status for the device's ports.
     * Ports left out are removed, call throwIfConnectionError() on the queries so a device that did not answer keeps its readings.
     *
     * @return array<int, PortPower> keyed by port_id
     *
     * @throws SnmpConnectionException when the device did not answer, the last readings are kept
     */
    public function pollPoe(): array;
}
