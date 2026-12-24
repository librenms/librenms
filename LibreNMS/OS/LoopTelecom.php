<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibParser;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class LoopTelecom extends Generic
{
    protected function pollPortData(Collection $ports): array
    {
        return $this->discoverPortData();
    }

    protected function discoverPortData(): array
    {
        $traffic = array_column(SnmpQuery::walk('L-AM3440-A-Private::ethernetCountTable')->throwIfFailed()->valuesByIndex(), null, 'L-AM3440-A-Private::ethernetCountName');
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
            ] + array_map(abs(...), IfMibParser::map($traffic[$values['L-AM3440-A-Private::ethernetStatusName']] ?? [], [
                'ifInOctets' => 'L-AM3440-A-Private::ethernetRxGoodPkt',
                'ifOutOctets' => 'L-AM3440-A-Private::ethernetTxGoodPkt',
                'ifInErrors' => 'L-AM3440-A-Private::ethernetRxBadCount',
            ]));
        }

        return $rows;
    }
}
