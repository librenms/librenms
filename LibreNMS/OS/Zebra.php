<?php

namespace LibreNMS\OS;

class Zebra extends Generic
{
    protected function discoverPortRows(): array
    {
        $ports = parent::discoverPortRows();
        foreach ($ports as &$port) {
            $port['ifSpeed'] = 100000000;
            unset($port['ifHighSpeed']);
        }

        return $ports;
    }
}
