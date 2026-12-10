<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortRows;
use SnmpQuery;

class Bison extends Generic
{
    public function discoverPorts(): array
    {
        return $this->virtualPortRows(['BISON-ROUTER-MIB::vifCvid', 'BISON-ROUTER-MIB::vifName', 'BISON-ROUTER-MIB::vifPort']);
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        return PortRows::forKnownPorts($this->virtualPortRows(['BISON-ROUTER-MIB::vifRxOctets', 'BISON-ROUTER-MIB::vifTxOctets', 'BISON-ROUTER-MIB::vifRxPkts', 'BISON-ROUTER-MIB::vifTxPkts', 'BISON-ROUTER-MIB::vifName', 'BISON-ROUTER-MIB::vifPort']), $knownPorts);
    }

    /**
     * @param  list<string>  $columns
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    private function virtualPortRows(array $columns): array
    {
        return SnmpQuery::walk($columns)->throwIfFailed()
            ->mapTable(fn (array $row, int $index) => [
                'ifIndex' => 1000 + $index,
            ] + PortRows::mapFields($row, [
                'ifDescr' => 'BISON-ROUTER-MIB::vifName',
                'ifName' => 'BISON-ROUTER-MIB::vifPort',
                'ifInOctets' => 'BISON-ROUTER-MIB::vifRxOctets',
                'ifOutOctets' => 'BISON-ROUTER-MIB::vifTxOctets',
                'ifInUcastPkts' => 'BISON-ROUTER-MIB::vifRxPkts',
                'ifOutUcastPkts' => 'BISON-ROUTER-MIB::vifTxPkts',
                'ifVlan' => 'BISON-ROUTER-MIB::vifCvid',
            ]) + ['ifAdminStatus' => 'up', 'ifOperStatus' => 'up'])
            ->all();
    }
}
