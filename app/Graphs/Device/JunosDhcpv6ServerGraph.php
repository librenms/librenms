<?php

declare(strict_types=1);

namespace App\Graphs\Device;

class JunosDhcpv6ServerGraph extends JunosDhcpGraph
{
    protected function measurement(): string
    {
        return 'junos_dhcpv6_server';
    }

    protected function receivedMessages(): array
    {
        return ['solicit', 'request', 'confirm', 'renew', 'rebind', 'information_request', 'decline', 'release'];
    }

    protected function sentMessages(): array
    {
        return ['advertise', 'reply', 'reconfigure'];
    }
}
