<?php

namespace LibreNMS\OS\Traits;

use SnmpQuery;

trait CiscoIosPorts
{
    private const CIE_FIELDS = ['InRuntsErrs', 'InGiantsErrs', 'InFramingErrs', 'InOverrunErrs', 'InIgnored', 'InAbortErrs', 'InputQueueDrops', 'OutputQueueDrops'];

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        $ports = parent::pollPorts($knownPorts, $selected);
        if ($ports === []) {
            return [];
        }

        // Optional counters: a failed walk must not discard the IF-MIB samples.
        $counters = $selected ? $this->readSelectedCiscoCounters($ports)
            : SnmpQuery::walk('CISCO-IF-EXTENSION-MIB::cieIfPacketStatsTable')->valuesByIndex();
        foreach ($ports as &$port) {
            $counter = $counters[$port['ifIndex']] ?? [];
            if (isset($counter['CISCO-IF-EXTENSION-MIB::cieIfInRuntsErrs'])) {
                foreach (self::CIE_FIELDS as $field) {
                    $port['cie'][$field] = $counter['CISCO-IF-EXTENSION-MIB::cieIf' . $field] ?? null;
                }
            }
        }

        return $ports;
    }

    /**
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function readSelectedCiscoCounters(array $ports): array
    {
        $ports = array_filter($ports, fn ($port) => empty($port['skipCounters']));
        $counters = [];
        foreach (array_chunk($ports, 16) as $chunk) {
            $oids = [];
            foreach ($chunk as $port) {
                foreach (self::CIE_FIELDS as $field) {
                    $oids[] = 'CISCO-IF-EXTENSION-MIB::cieIf' . $field . '.' . $port['ifIndex'];
                }
            }
            SnmpQuery::get($oids)->throwIfConnectionError()->valuesByIndex($counters);
        }

        return $counters;
    }
}
