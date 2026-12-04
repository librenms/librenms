<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortRows;
use SnmpQuery;

class LoopTelecom extends Generic
{
    public function discoverPorts(): array
    {
        return $this->ethernetPortRows([]);
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        $rows = SnmpQuery::walk('L-AM3440-A-Private::ethernetCountTable')->throwIfFailed()->valuesByIndex();

        return PortRows::forKnownPorts($this->ethernetPortRows(array_column($rows, null, 'L-AM3440-A-Private::ethernetCountName')), $knownPorts);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $traffic
     * @return array<int, array<string, mixed>>
     */
    private function ethernetPortRows(array $traffic): array
    {
        $ports = [];
        $rows = SnmpQuery::walk('L-AM3440-A-Private::ethernetStatusTable')->throwIfFailed()->valuesByIndex();
        foreach ($rows as $index => $row) {
            if (! isset($row['L-AM3440-A-Private::ethernetStatusName'])) {
                continue;
            }
            $name = \LibreNMS\Util\StringHelpers::decodeSnmpHexText($row['L-AM3440-A-Private::ethernetStatusName']);
            $mode = (int) ($row['L-AM3440-A-Private::ethernetStatusSpeed'] ?? 0);
            $link = ($row['L-AM3440-A-Private::ethernetStatusLink'] ?? 0) == 1 ? 'up' : 'down';
            $ports[] = [
                'ifIndex' => (int) $index,
                'ifName' => $name,
                'ifDescr' => $name,
                'ifType' => 'ethernetCsmacd',
                'ifOperStatus' => $link,
                'ifAdminStatus' => $link,
                'ifSpeed' => match ($mode) {
                    1, 2, 3 => 1_000_000_000,
                    4, 5 => 100_000_000,
                    6, 7 => 10_000_000,
                    default => null,
                },
                'ifDuplex' => match ($mode) {
                    1, 2, 4, 6 => 'fullDuplex',
                    3, 5, 7 => 'halfDuplex',
                    default => null,
                },
            ] + array_map(abs(...), PortRows::mapFields($traffic[$row['L-AM3440-A-Private::ethernetStatusName']] ?? [], [
                'ifInOctets' => 'L-AM3440-A-Private::ethernetRxGoodPkt',
                'ifOutOctets' => 'L-AM3440-A-Private::ethernetTxGoodPkt',
                'ifInErrors' => 'L-AM3440-A-Private::ethernetRxBadCount',
            ]));
        }

        return $ports;
    }
}
