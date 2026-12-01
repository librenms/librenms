<?php

namespace LibreNMS\OS\Traits;

trait CiscoIosPorts
{
    private const CIE_FIELDS = ['InRuntsErrs', 'InGiantsErrs', 'InFramingErrs', 'InOverrunErrs', 'InIgnored', 'InAbortErrs', 'InputQueueDrops', 'OutputQueueDrops'];

    protected function portPollingOids(bool $selected): array
    {
        return $selected ? array_map(fn ($field) => 'CISCO-IF-EXTENSION-MIB::cieIf' . $field, self::CIE_FIELDS)
            : ['CISCO-IF-EXTENSION-MIB::cieIfPacketStatsTable'];
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        $ports = parent::pollPorts($knownPorts, $selected);
        foreach ($ports as &$port) {
            if (isset($port['CISCO-IF-EXTENSION-MIB::cieIfInRuntsErrs'])) {
                foreach (self::CIE_FIELDS as $field) {
                    $port['cie'][$field] = $port['CISCO-IF-EXTENSION-MIB::cieIf' . $field] ?? null;
                }
            }
        }

        return $ports;
    }
}
