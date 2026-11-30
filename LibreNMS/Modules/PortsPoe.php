<?php

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Facades\Rrd;
use App\Models\Device;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Traits\RequiresPollingMethod;

class PortsPoe implements Module
{
    use RequiresPollingMethod;

    /**
     * @return string[]
     */
    public function dependencies(): array
    {
        return ['ports'];
    }

    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    public function shouldDiscover(OS $os): bool
    {
        return false;
    }

    public function discover(OS $os): void
    {
        // no discovery
    }

    public function shouldPoll(OS $os): bool
    {
        return $os instanceof PoePolling && $this->hasAvailableMethod($os);
    }

    public function poll(OS $os, WriteInterface $datastore): void
    {
        if (! $os instanceof PoePolling) {
            return;
        }

        $rrd_def = RrdDefinition::make()
            ->addDataset('PortPwrAllocated', 'GAUGE', 0)
            ->addDataset('PortPwrAvailable', 'GAUGE', 0)
            ->addDataset('PortConsumption', 'GAUGE', 0)
            ->addDataset('PortMaxPwrDrawn', 'GAUGE', 0);

        foreach ($os->pollPoe() as $port_id => $power) {
            $port = PortCache::get($port_id);
            if ($port === null || $port->deleted || $port->disabled) {
                continue;
            }

            $datastore->write('poe', $power->fields(), ['ifName' => (string) $port->ifName], [
                'rrd_name' => Rrd::portName($port_id, 'poe'),
                'rrd_def' => $rrd_def,
            ]);
        }
    }

    public function dataExists(Device $device): bool
    {
        return false; // no database data
    }

    public function cleanup(Device $device): int
    {
        return 0; // no database data
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dump(Device $device, string $type): ?array
    {
        return null; // no database data
    }
}
