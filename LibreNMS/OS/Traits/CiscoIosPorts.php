<?php

namespace LibreNMS\OS\Traits;

use Illuminate\Support\Collection;
use LibreNMS\Ports\PortSample;
use SnmpQuery;

trait CiscoIosPorts
{
    private const CIE_FIELDS = ['InRuntsErrs', 'InGiantsErrs', 'InFramingErrs', 'InOverrunErrs', 'InIgnored', 'InAbortErrs', 'InputQueueDrops', 'OutputQueueDrops'];

    public function pollPorts(Collection $ports, bool $selected): array
    {
        $samples = parent::pollPorts($ports, $selected);
        if ($samples === []) {
            return [];
        }

        // Optional counters: a failed walk must not discard the IF-MIB samples.
        $counters = $selected ? $this->readSelectedCiscoCounters(array_keys(array_filter($samples, fn (PortSample $sample) => $sample->counters() !== [])))
            : SnmpQuery::walk('CISCO-IF-EXTENSION-MIB::cieIfPacketStatsTable')->valuesByIndex();
        foreach ($samples as $index => $sample) {
            $counter = $counters[$index] ?? [];
            if (isset($counter['CISCO-IF-EXTENSION-MIB::cieIfInRuntsErrs'])) {
                foreach (self::CIE_FIELDS as $field) {
                    $sample->drops[$field] = $counter['CISCO-IF-EXTENSION-MIB::cieIf' . $field] ?? null;
                }
            }
        }

        return $samples;
    }

    /**
     * @param  list<int>  $indexes
     * @return array<array-key, array<string, mixed>>
     */
    private function readSelectedCiscoCounters(array $indexes): array
    {
        $counters = [];
        foreach (array_chunk($indexes, 16) as $chunk) {
            $oids = [];
            foreach ($chunk as $index) {
                foreach (self::CIE_FIELDS as $field) {
                    $oids[] = 'CISCO-IF-EXTENSION-MIB::cieIf' . $field . '.' . $index;
                }
            }
            SnmpQuery::get($oids)->throwIfConnectionError()->valuesByIndex($counters);
        }

        return $counters;
    }
}
