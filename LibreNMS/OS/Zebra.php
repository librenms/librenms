<?php

namespace LibreNMS\OS;

class Zebra extends Generic
{
    public function discoverPorts(): array
    {
        $ports = parent::discoverPorts();
        foreach ($ports as &$port) {
            $port['ifSpeed'] = 100000000;
            unset($port['ifHighSpeed']);
        }

        return $ports;
    }
}
