<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling;

interface OspfContext
{
    /**
     * SNMP context that holds the OSPF-MIB of the default routing instance.
     * The rows are stored without a context, like those of other devices.
     */
    public function ospfContext(): string;
}
