<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Slms extends Generic
{
    protected function discoverPortRows(): array
    {
        $ports = array_column(parent::discoverPortRows(), null, 'ifIndex');
        $physical = [];
        $rows = SnmpQuery::enumStrings()
            ->walk('ZHONE-INTERFACE-TRANSLATION-MIB::zhonePhysicalIfIndex')->throwIfFailed()->valuesByIndex();
        foreach ($rows as $key => $data) {
            $parts = explode('.', $key);
            $index = $data['ZHONE-INTERFACE-TRANSLATION-MIB::zhonePhysicalIfIndex'];
            if (isset($ports[$index], $parts[5])) {
                $physical[$index] = ['ifType' => $parts[4] === 'other' ? $parts[5] : $parts[4]] + $ports[$index];
            }
        }

        return array_values($physical);
    }
}
