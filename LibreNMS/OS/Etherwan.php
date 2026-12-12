<?php

namespace LibreNMS\OS;

use LibreNMS\OS;

class Etherwan extends OS
{
    /**
     * EtherWAN numbers its bridge ports 5001 and up, but its PortLists count the ports from 1
     */
    protected function portListOffset(): int
    {
        $bridgePorts = array_keys($this->bridgePortIfIndexes());

        return $bridgePorts === [] ? 0 : (int) min($bridgePorts) - 1;
    }
}
