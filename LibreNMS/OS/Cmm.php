<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\IfMibParser;
use SnmpQuery;

class Cmm extends Generic
{
    protected function modifyPortData(array $rows): array
    {
        $switch = SnmpQuery::walk(['CMM3-MIB::cmmSwitchTable', 'CMM3-MIB::cmmPortTable'])->throwIfFailed()->valuesByIndex();
        foreach (array_values($switch) as $index => $values) {
            if (! isset($values['CMM3-MIB::portNumber'])) {
                continue;
            }
            $name = 'CMM Port ' . $values['CMM3-MIB::portNumber'];
            $rows[$index] = ($rows[$index] ?? []) + IfMibParser::map($values, [
                'ifInOctets' => 'CMM3-MIB::rxOctets',
                'ifOutOctets' => 'CMM3-MIB::txOctets',
                'ifInUcastPkts' => 'CMM3-MIB::rxUnicastPkts',
                'ifOutUcastPkts' => 'CMM3-MIB::txUnicastPkts',
                'ifInErrors' => 'CMM3-MIB::rxDropPkts',
                'ifOutErrors' => 'CMM3-MIB::txDropPkts',
                'ifInBroadcastPkts' => 'CMM3-MIB::rxBroadcastPkts',
                'ifOutBroadcastPkts' => 'CMM3-MIB::txBroadcastPkts',
                'ifInMulticastPkts' => 'CMM3-MIB::rxMulticastPkts',
                'ifOutMulticastPkts' => 'CMM3-MIB::txMulticastPkts',
            ]) + [
                'ifDescr' => $name,
                'ifName' => $name,
                'ifType' => 'ethernetCsmacd',
                'ifDuplex' => ($values['CMM3-MIB::duplexStatus'] ?? 0) == 1 ? 'fullDuplex' : 'halfDuplex',
                'ifSpeed' => ($values['CMM3-MIB::linkSpeed'] ?? 0) == 1 ? 100000000 : 10000000,
                'ifOperStatus' => ($values['CMM3-MIB::linkStatus'] ?? 0) == 1 ? 'up' : 'down',
            ];
        }

        return $rows;
    }
}
