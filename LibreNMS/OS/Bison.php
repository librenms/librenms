<?php

namespace LibreNMS\OS;

class Bison extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->virtualPortRows(['vifCvid', 'vifName', 'vifPort']);
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $columns = ['vifRxOctets', 'vifTxOctets', 'vifRxPkts', 'vifTxPkts'];
        if ($this->portAssociationMode() !== 'ifIndex') {
            array_push($columns, 'vifName', 'vifPort');
        }

        return $this->virtualPortRows($columns);
    }

    /**
     * @param  list<string>  $columns
     * @return array<int, array<string, mixed>>
     */
    private function virtualPortRows(array $columns): array
    {
        $ports = [];
        foreach ($this->portTable(array_map(fn ($column) => "BISON-ROUTER-MIB::$column", $columns)) as $index => $row) {
            $ports[1000 + $index] = $this->mapPortFields($row, [
                'ifDescr' => 'vifName',
                'ifName' => 'vifPort',
                'ifInOctets' => 'vifRxOctets',
                'ifOutOctets' => 'vifTxOctets',
                'ifInUcastPkts' => 'vifRxPkts',
                'ifOutUcastPkts' => 'vifTxPkts',
                'ifVlan' => 'vifCvid',
            ]) + ['ifAdminStatus' => 'up', 'ifOperStatus' => 'up'];
        }

        return $ports;
    }
}
