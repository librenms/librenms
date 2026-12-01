<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortInventory;

class MlosNsp extends Generic
{
    public function discoverPorts(): PortInventory
    {
        $indexes = $this->getDevice()->ports()->orderByDesc('deleted')->orderBy('port_id')->pluck('ifIndex', 'ifName')->all();

        $inventory = parent::discoverPorts();
        $rows = $this->portTable('TRELLIX-SENSOR-CONF-MIB::intfPortTable');
        $ports = $this->withTrellixPorts($inventory->rows, $rows, $indexes, discover: true);

        return new PortInventory($ports, $inventory->complete && $rows !== [], $this->portAssociationMode());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        return $this->withTrellixPorts(
            parent::pollPortRows($knownPorts, $selected),
            $this->portTable(['TRELLIX-SENSOR-CONF-MIB::intfPortTable', 'TRELLIX-SENSOR-PERF-MIB::intfPortIf64Table']),
            array_column($knownPorts, 'ifIndex', 'ifName'),
        );
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @param  array<array-key, array<string, mixed>>  $rows
     * @param  array<array-key, int>  $indexes
     * @return array<array-key, array<string, mixed>>
     */
    private function withTrellixPorts(array $ports, array $rows, array $indexes, bool $discover = false): array
    {
        $speeds = [1 => 10000000, 100000000, 1000000000, 10000000000, 40000000000];
        // IF-MIB and the vendor table use different indexes. Join on the interface name.
        $interfaces = [];
        foreach ($ports as $index => $port) {
            foreach (['ifName', 'ifDescr'] as $field) {
                if (! empty($port[$field])) {
                    $interfaces[$port[$field]] = $index;
                }
            }
        }
        $nextIndex = max([-1, ...array_keys($ports), ...array_values($indexes)]) + 1;
        foreach ($rows as $row) {
            if (! isset($row['intfPortIfDescr'])) {
                continue;
            }
            $name = $row['intfPortIfDescr'];
            $index = $interfaces[$name] ?? null;
            // Reuse a stored index only if no other interface occupies it.
            if ($index === null && isset($indexes[$name]) && ! isset($ports[$indexes[$name]])) {
                $index = $indexes[$name];
            }
            if ($index === null) {
                if (! $discover) {
                    continue;
                }
                $index = $nextIndex++;
            }
            $ports[$index] = ($ports[$index] ?? []) + $this->mapPortFields($row, [
                'ifInOctets' => 'intfPortTotalBytesRecv64',
                'ifOutOctets' => 'intfPortTotalBytesSent64',
                'ifInUcastPkts' => 'intfPortTotalUnicastPktsRecv64',
                'ifOutUcastPkts' => 'intfPortTotalUnicastPktsSent64',
                'ifInErrors' => 'intfPortTotalCRCErrorsRecv64',
                'ifOutErrors' => 'intfPortTotalCRCErrorsSent64',
            ]) + [
                'ifDescr' => $name,
                'ifName' => $name,
                'ifType' => 'ethernetCsmacd',
                'ifSpeed' => $speeds[$row['intfPortSpeed'] ?? 0] ?? null,
                'ifDuplex' => ($row['intfPortEnableFullDuplex'] ?? 0) == 1 ? 'fullDuplex' : 'halfDuplex',
                'ifOperStatus' => ($row['intfPortIfOperStatus'] ?? 0) == 1 ? 'up' : 'down',
                'ifAdminStatus' => ($row['intfPortIfAdminStatus'] ?? 0) == 1 ? 'up' : 'down',
            ];
        }

        return $ports;
    }
}
