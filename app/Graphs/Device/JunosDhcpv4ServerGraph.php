<?php

declare(strict_types=1);

namespace App\Graphs\Device;

class JunosDhcpv4ServerGraph extends JunosDhcpGraph
{
    protected function measurement(): string
    {
        return 'junos_dhcpv4_server';
    }

    protected function receivedMessages(): array
    {
        return ['discover', 'request', 'inform', 'decline', 'release'];
    }

    protected function sentMessages(): array
    {
        return ['offer', 'ack', 'nak'];
    }
}
