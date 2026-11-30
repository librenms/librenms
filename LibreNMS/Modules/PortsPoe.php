<?php

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\PortPoe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Exceptions\SnmpConnectionException;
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

        try {
            $readings = $os->pollPoe();
        } catch (SnmpConnectionException $e) {
            Log::warning('Device did not answer, PoE readings were not updated: ' . $e->getMessage());

            return;
        }

        $samples = [];
        $graphSamples = [];
        foreach ($readings as $portId => $power) {
            $port = PortCache::get($portId);
            if ($port === null || $port->device_id !== $os->getDeviceId() || $port->deleted || $port->disabled) {
                continue;
            }

            $fields = $power->fields();
            $hasPower = array_any($fields, fn (int|float|null $value): bool => $value !== null);
            if (! $hasPower && $power->status === null && $power->enabled === null) {
                continue;
            }

            $samples[] = [
                'port_id' => $portId,
                'consumption_mw' => $power->consumption,
                'available_mw' => $power->available,
                'allocated_mw' => $power->allocated,
                'peak_mw' => $power->peak,
                'enabled' => $power->enabled,
                'status' => $power->status,
            ];

            if ($hasPower) {
                $graphSamples[$portId] = ['fields' => $fields, 'ifName' => (string) $port->ifName];
            }
        }

        foreach (array_chunk($samples, 1000) as $chunk) {
            PortPoe::upsert($chunk, ['port_id']);
        }

        $this->samples($os->getDevice())->whereNotIn('ports_poe.port_id', array_column($samples, 'port_id'))->delete();

        $rrdDefinition = RrdDefinition::make()
            ->addDataset('PortPwrAllocated', 'GAUGE', 0)
            ->addDataset('PortPwrAvailable', 'GAUGE', 0)
            ->addDataset('PortConsumption', 'GAUGE', 0)
            ->addDataset('PortMaxPwrDrawn', 'GAUGE', 0);

        foreach ($graphSamples as $portId => $sample) {
            $datastore->write('poe', $sample['fields'], ['ifName' => $sample['ifName']], [
                'rrd_name' => Rrd::portName($portId, 'poe'),
                'rrd_def' => $rrdDefinition,
            ]);
        }
    }

    public function dataExists(Device $device): bool
    {
        return $this->samples($device)->exists();
    }

    public function cleanup(Device $device): int
    {
        return $this->samples($device)->delete();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dump(Device $device, string $type): ?array
    {
        return [
            'ports_poe' => $this->samples($device)
                ->join('ports', 'ports.port_id', '=', 'ports_poe.port_id')
                ->orderBy('ports.ifIndex')
                ->get(['ports.ifIndex', 'consumption_mw', 'available_mw', 'allocated_mw', 'peak_mw', 'enabled', 'status']),
        ];
    }

    /** @return Builder<PortPoe> */
    private function samples(Device $device): Builder
    {
        return PortPoe::whereIn('ports_poe.port_id', $device->ports()->select('port_id'));
    }
}
