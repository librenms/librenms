<?php

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Port;
use App\Models\PortPoe;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Module;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Traits\RequiresPollingMethod;
use LibreNMS\Util\Number;

class PortsPoe implements Module
{
    use RequiresPollingMethod;
    use SyncsModels;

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
        return ($os instanceof PoeDiscovery || $os instanceof PoePolling) && $this->hasAvailableMethod($os);
    }

    public function discover(OS $os): void
    {
        if (! $os instanceof PoeDiscovery && ! $os instanceof PoePolling) {
            return;
        }

        $device = $os->getDevice();
        try {
            $ports = $os instanceof PoeDiscovery ? $os->discoverPoe() : $os->pollPoe();
        } catch (SnmpConnectionException $e) {
            Log::warning('PoE discovery could not read the ports. Keeping the last readings. ' . $e->getMessage());

            return;
        }

        if ($ports->isNotEmpty()) {
            $device->loadMissing('ports');
        }

        $ports = $ports->filter(function (PortPoe $reading) use ($device, $os) {
            $port = PortCache::get($reading->port_id);

            return $port !== null && $port->device_id === $device->device_id && ! $port->deleted && ! $port->disabled
                && ($os instanceof PoeDiscovery || $reading->hasPowerReadings() || $reading->status !== null || $reading->enabled !== null);
        })->map(fn (PortPoe $port) => new PortPoe(['port_id' => $port->port_id]));
        $this->syncModels($device, 'portsPoe', $ports, $device->portsPoe()->get());
        Log::info(sprintf('Discovered %d PoE ports', $ports->count()));
    }

    public function shouldPoll(OS $os): bool
    {
        return $os instanceof PoePolling
            && $this->pollablePorts($os->getDevice())->exists()
            && $this->hasAvailableMethod($os);
    }

    public function poll(OS $os, WriteInterface $datastore): void
    {
        if (! $os instanceof PoePolling) {
            return;
        }

        $ports = $this->pollablePorts($os->getDevice())->get()->keyBy('port_id');
        if ($ports->isEmpty()) {
            return;
        }

        try {
            $readings = $os->pollPoe();
        } catch (SnmpConnectionException $e) {
            Log::warning('Device did not answer, PoE readings were not updated: ' . $e->getMessage());

            return;
        }

        $graphSamples = [];
        foreach ($readings as $poe) {
            $saved = $ports->get($poe->port_id);
            if ($saved === null) {
                continue;
            }

            $port = PortCache::get($poe->port_id);
            if ($port === null || $port->deleted || $port->disabled) {
                continue;
            }

            $poe->enabled ??= $poe->status?->impliesEnabled() ?? ($poe->consumption > 0 ? true : null);
            $saved->fill($poe->only(['consumption', 'available', 'allocated', 'peak', 'class', 'enabled', 'status']))->save();

            if ($poe->hasPowerReadings()) {
                // the rrd keeps milliwatts
                $graphSamples[$poe->port_id] = ['ifName' => (string) $port->ifName, 'fields' => [
                    'PortPwrAllocated' => self::milliwatts($poe->allocated),
                    'PortPwrAvailable' => self::milliwatts($poe->available),
                    'PortConsumption' => self::milliwatts($poe->consumption),
                    'PortMaxPwrDrawn' => self::milliwatts($poe->peak),
                ]];
            }
        }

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
        return $device->portsPoe()->exists();
    }

    public function cleanup(Device $device): int
    {
        return PortPoe::whereIn('port_id', $device->ports()->select('port_id'))->delete();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dump(Device $device, string $type): ?array
    {
        $ports = $device->portsPoe()->getQuery()->orderBy('ports.ifIndex');

        return [
            'ports_poe' => $type === 'discovery'
                ? $ports->get(['ports.ifIndex'])
                : $ports->get(['ports.ifIndex', 'consumption', 'available', 'allocated', 'peak', 'class', 'enabled', 'status']),
        ];
    }

    private static function milliwatts(int|float|null $watts): int|float|null
    {
        return $watts === null ? null : Number::cast(round($watts * 1000, 3));
    }

    /** @return HasManyThrough<PortPoe, Port, Device> */
    private function pollablePorts(Device $device): HasManyThrough
    {
        return $device->portsPoe()->where('ports.deleted', 0)->where('ports.disabled', 0);
    }
}
