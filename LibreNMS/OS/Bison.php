<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibParser;
use SnmpQuery;

class Bison extends Generic
{
    protected function pollPortData(Collection $ports): array
    {
        return $this->discoverPortData();
    }

    protected function discoverPortData(): array
    {
        $columns = ['BISON-ROUTER-MIB::vifCvid', 'BISON-ROUTER-MIB::vifName', 'BISON-ROUTER-MIB::vifPort', 'BISON-ROUTER-MIB::vifRxOctets', 'BISON-ROUTER-MIB::vifTxOctets', 'BISON-ROUTER-MIB::vifRxPkts', 'BISON-ROUTER-MIB::vifTxPkts'];
        $rows = [];
        foreach (SnmpQuery::walk($columns)->throwIfFailed()->valuesByIndex() as $index => $values) {
            $rows[1000 + (int) $index] = IfMibParser::map($values, [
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
