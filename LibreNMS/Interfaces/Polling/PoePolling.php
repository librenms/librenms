<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling;

use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface PoePolling
{
    /**
     * Poll power over Ethernet readings in watts and the status of the device's ports, keyed by poe_index.
     * Only the readings are used, discovery maps the indexes to ports. Discovered ports left out have no readings.
     * Leave enabled null when the device does not report it, it is implied from the status or the power draw.
     *
     * @return Collection<int|string, PortPoe>
     *
     * @throws SnmpConnectionException when the device did not answer, the last readings are kept
     */
    public function pollPoe(): Collection;
}
