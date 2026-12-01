<?php

namespace LibreNMS\OS;

class Fortisandbox extends Generic
{
    public function discoverPorts(): array
    {
        $ports = parent::discoverPorts();
        foreach ($ports as &$port) {
            if (($port['ifHighSpeed'] ?? 0) > 2147483647) {
                unset($port['ifHighSpeed']);
            }
        }

        return $ports;
    }
}
