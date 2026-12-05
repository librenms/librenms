<?php

namespace LibreNMS\OS;

class Zebra extends Generic
{
    protected function transformPortRows(array $ports): array
    {
        foreach ($ports as &$port) {
            $port['ifSpeed'] = 100000000;
            unset($port['ifHighSpeed']);
        }

        return $ports;
    }
}
