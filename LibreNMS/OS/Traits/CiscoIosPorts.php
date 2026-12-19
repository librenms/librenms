<?php

namespace LibreNMS\OS\Traits;

use Illuminate\Support\Collection;
use LibreNMS\Ports\PortSample;
use SnmpQuery;

trait CiscoIosPorts
{
    private const array CIE_COUNTERS = ['InRuntsErrs', 'InGiantsErrs', 'InFramingErrs', 'InOverrunErrs', 'InIgnored', 'InAbortErrs', 'InputQueueDrops', 'OutputQueueDrops'];

    public function pollPorts(Collection $ports): array
    {
        $samples = parent::pollPorts($ports);
        $measured = array_keys(array_filter($samples, fn (PortSample $sample): bool => $sample->counters !== []));
        // Optional counters: a failed walk must not discard the IF-MIB samples.
        $counters = $this->getDevice()->selectedPortPolling()->isEnabled()
            ? $this->fetchPortColumns($measured, array_map(fn (string $field): string => "CISCO-IF-EXTENSION-MIB::cieIf$field", self::CIE_COUNTERS))
            : SnmpQuery::walk('CISCO-IF-EXTENSION-MIB::cieIfPacketStatsTable')->valuesByIndex();
        foreach ($measured as $index) {
            if (isset($counters[$index]['CISCO-IF-EXTENSION-MIB::cieIfInRuntsErrs'])) {
                foreach (self::CIE_COUNTERS as $field) {
                    $samples[$index]->drops[$field] = $counters[$index]["CISCO-IF-EXTENSION-MIB::cieIf$field"] ?? null;
                }
            }
        }

        return $samples;
    }
}
