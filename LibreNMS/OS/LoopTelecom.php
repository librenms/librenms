<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class LoopTelecom extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->ethernetPortRows([]);
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $traffic = SnmpQuery::walk('L-AM3440-A-Private::ethernetCountTable')->throwIfFailed()->valuesByIndex();

        return $this->ethernetPortRows(array_column($traffic, null, 'L-AM3440-A-Private::ethernetCountName'));
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $traffic
     * @return array<int, array<string, mixed>>
     */
    private function ethernetPortRows(array $traffic): array
    {
        $rows = [];
        foreach (SnmpQuery::walk('L-AM3440-A-Private::ethernetStatusTable')->throwIfFailed()->valuesByIndex() as $index => $values) {
            if (! isset($values['L-AM3440-A-Private::ethernetStatusName'])) {
                continue;
            }
            $name = StringHelpers::decodeSnmpHexText($values['L-AM3440-A-Private::ethernetStatusName']);
            $mode = (int) ($values['L-AM3440-A-Private::ethernetStatusSpeed'] ?? 0);
            $link = ($values['L-AM3440-A-Private::ethernetStatusLink'] ?? 0) == 1 ? 'up' : 'down';
            $rows[(int) $index] = [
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
            ] + array_map(abs(...), IfMibRow::map($traffic[$values['L-AM3440-A-Private::ethernetStatusName']] ?? [], [
                'ifInOctets' => 'L-AM3440-A-Private::ethernetRxGoodPkt',
                'ifOutOctets' => 'L-AM3440-A-Private::ethernetTxGoodPkt',
                'ifInErrors' => 'L-AM3440-A-Private::ethernetRxBadCount',
            ]));
        }

        return $rows;
    }
}
