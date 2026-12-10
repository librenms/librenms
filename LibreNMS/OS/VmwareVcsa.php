<?php

namespace LibreNMS\OS;

class VmwareVcsa extends Shared\Unix
{
    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    protected function transformPortRows(array $ports): array
    {
        foreach ($ports as &$port) {
            if (preg_match('/Device ([a-z0-9]+) at /', $port['ifDescr'] ?? '', $match)) {
                $port['ifName'] = $match[1];
            }
        }

        return $ports;
    }
}
