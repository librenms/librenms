<?php

declare(strict_types=1);

use LibreNMS\Ports\IfMibParser;

// NT24K firmware 2.2.3 only lists some interfaces in ifXTable, fill in the others from ifTable
$ntron_incomplete = array_filter($port_stats, fn (array $port): bool => ! isset($port['ifHCInOctets'], $port['ifHCOutOctets'], $port['ifHighSpeed']) && ! isset($port['ifInOctets']));
if ($ntron_incomplete !== []) {
    $ntron_ports = IfMibParser::fromResponse(SnmpQuery::walk([
        'IF-MIB::ifSpeed',
        'IF-MIB::ifInOctets',
        'IF-MIB::ifOutOctets',
        'IF-MIB::ifInUcastPkts',
        'IF-MIB::ifOutUcastPkts',
    ])->valuesByIndex());
    foreach (array_intersect_key($ntron_ports, $ntron_incomplete) as $ifIndex => $ntron_port) {
        $port_stats[$ifIndex] += $ntron_port;
    }
}

unset($ntron_incomplete, $ntron_ports);
