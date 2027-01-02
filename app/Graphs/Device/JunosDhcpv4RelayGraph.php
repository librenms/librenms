<?php

declare(strict_types=1);

namespace App\Graphs\Device;

class JunosDhcpv4RelayGraph extends JunosDhcpv4ServerGraph
{
    protected function measurement(): string
    {
        return 'junos_dhcpv4_relay';
    }
}
