<?php

namespace LibreNMS\OS;

class Ecosdn extends Generic
{
    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    protected function transformPortRows(array $ports): array
    {
        $aliases = \SnmpQuery::numeric()->walk('.1.3.6.1.4.1.45555.3.2.1.10')->throwIfConnectionError()->values();
        foreach ($ports as &$port) {
            $index = $port['ifIndex'];
            $oid = ".1.3.6.1.4.1.45555.3.2.1.10.$index";
            if (isset($aliases[$oid])) {
                $port['ifAlias'] = $aliases[$oid];
            } else {
                $port['keepStoredAlias'] = true;
            }
        }

        return $ports;
    }
}
