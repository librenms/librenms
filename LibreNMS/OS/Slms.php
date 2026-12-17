<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Slms extends Generic
{
    protected function discoverPortRows(): array
    {
        $rows = parent::discoverPortRows();
        $physical = [];
        $translations = SnmpQuery::enumStrings()
            ->walk('ZHONE-INTERFACE-TRANSLATION-MIB::zhonePhysicalIfIndex')->throwIfFailed()->valuesByIndex();
        foreach ($translations as $key => $data) {
            $parts = explode('.', $key);
            $index = $data['ZHONE-INTERFACE-TRANSLATION-MIB::zhonePhysicalIfIndex'];
            if (isset($rows[$index], $parts[5])) {
                $physical[$index] = ['ifType' => $parts[4] === 'other' ? $parts[5] : $parts[4]] + $rows[$index];
            }
        }

        return $physical;
    }
}
