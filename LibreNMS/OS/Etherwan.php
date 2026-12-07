<?php

namespace LibreNMS\OS;

use LibreNMS\OS;
use LibreNMS\Util\StringHelpers;

class Etherwan extends OS
{
    /**
     * EtherWAN numbers its bridge ports 5001 and up, but its PortLists count the ports from 1:
     * bit n is the nth bridge port.
     *
     * @return int[]
     */
    protected function bridgePortsFromPortList(string $portList): array
    {
        $bridgePorts = array_keys($this->bridgePortIfIndexes());
        sort($bridgePorts, SORT_NUMERIC);

        $ports = [];
        foreach (StringHelpers::bitsToIndices($portList) as $position) {
            if (isset($bridgePorts[$position - 1])) {
                $ports[] = (int) $bridgePorts[$position - 1];
            }
        }

        return $ports;
    }
}
