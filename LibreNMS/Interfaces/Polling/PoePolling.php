<?php

namespace LibreNMS\Interfaces\Polling;

use LibreNMS\Polling\Data\PortPower;

interface PoePolling
{
    /**
     * Poll power over Ethernet readings and status for the device's ports.
     *
     * @return array<int, PortPower> keyed by port_id
     */
    public function pollPoe(): array;
}
