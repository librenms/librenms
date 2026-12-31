<?php

namespace LibreNMS\OS;

use App\Models\Sensor;
use App\Models\StateTranslation;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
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

    /**
     * The sensor index is the slot name, yaml cannot use the names of enums next to the number of the state.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('line-cards', SensorType::State)]
    protected function discoverLineCardSensors(): Collection
    {
        $sensors = new Collection;
        $cards = SnmpQuery::enumStrings()->numericIndex()->walk([
            'L-AM3440-A-Private::ccSlotIndex',
            'L-AM3440-A-Private::ccModelType',
        ])->throwIfConnectionError()->valuesByIndex();

        foreach (SnmpQuery::numericIndex()->walk('L-AM3440-A-Private::ccCardState')->throwIfConnectionError()->pluck() as $index => $state) {
            $name = $cards[$index]['L-AM3440-A-Private::ccSlotIndex'] ?? null;
            if ($name === null) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.823.34441.1.9.1.9.$index",
                'sensor_index' => $name,
                'sensor_type' => 'ccCardState',
                'sensor_descr' => $name . ' (' . ($cards[$index]['L-AM3440-A-Private::ccModelType'] ?? '') . ')',
                'sensor_current' => $state,
                'group' => 'Line cards',
            ])->withStates([
                StateTranslation::define('Empty', 1, Severity::Unknown),
                StateTranslation::define('Initializing', 2, Severity::Warning),
                StateTranslation::define('Working', 3, Severity::Ok),
                StateTranslation::define('Unplugged', 4, Severity::Warning),
                StateTranslation::define('Failed', 5, Severity::Error),
                StateTranslation::define('UnknownCard', 6, Severity::Warning),
                StateTranslation::define('BrandMismatch', 11, Severity::Warning),
                StateTranslation::define('SystemMismatch', 12, Severity::Warning),
                StateTranslation::define('cardTypeMismatch', 13, Severity::Warning),
            ]));
        }

        return $sensors;
    }
}
