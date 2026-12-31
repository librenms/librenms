<?php

declare(strict_types=1);

namespace App\Graphs\Device;

class JunosDhcpv6RelayGraph extends JunosDhcpv6ServerGraph
{
    protected function measurement(): string
    {
        return 'junos_dhcpv6_relay';
    }
}
