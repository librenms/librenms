<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces;

interface OspfContext
{
    /**
     * SNMP contexts that may hold the OSPF-MIB of the default routing instance, in the order to try.
     * The first one with OSPF data is polled. The rows are stored without a context, like those of other devices.
     *
     * @return non-empty-list<string>
     */
    public function getOspfContexts(): array;
}
