<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class Bison extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->virtualPortRows(['BISON-ROUTER-MIB::vifCvid', 'BISON-ROUTER-MIB::vifName', 'BISON-ROUTER-MIB::vifPort']);
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        return $this->virtualPortRows(['BISON-ROUTER-MIB::vifRxOctets', 'BISON-ROUTER-MIB::vifTxOctets', 'BISON-ROUTER-MIB::vifRxPkts', 'BISON-ROUTER-MIB::vifTxPkts', 'BISON-ROUTER-MIB::vifName', 'BISON-ROUTER-MIB::vifPort']);
    }

    /**
     * @param  list<string>  $columns
     * @return array<int, array<string, mixed>>
     */
    private function virtualPortRows(array $columns): array
    {
        $rows = [];
        foreach (SnmpQuery::walk($columns)->throwIfFailed()->valuesByIndex() as $index => $values) {
            $rows[1000 + (int) $index] = IfMibRow::map($values, [
                'ifDescr' => 'BISON-ROUTER-MIB::vifName',
                'ifName' => 'BISON-ROUTER-MIB::vifPort',
                'ifInOctets' => 'BISON-ROUTER-MIB::vifRxOctets',
                'ifOutOctets' => 'BISON-ROUTER-MIB::vifTxOctets',
                'ifInUcastPkts' => 'BISON-ROUTER-MIB::vifRxPkts',
                'ifOutUcastPkts' => 'BISON-ROUTER-MIB::vifTxPkts',
                'ifVlan' => 'BISON-ROUTER-MIB::vifCvid',
            ]) + ['ifAdminStatus' => 'up', 'ifOperStatus' => 'up'];
        }

        return $rows;
    }
}
