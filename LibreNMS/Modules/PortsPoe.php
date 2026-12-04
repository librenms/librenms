<?php

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Port;
use App\Models\PortPoe;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\DB;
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

        if (! $os instanceof PoeDiscovery) {
            $ports = $ports->filter(fn (PortPoe $reading) => $reading->hasPowerReadings() || $reading->status !== null || $reading->enabled !== null);
        }

        if ($ports->isNotEmpty()) {
            $device->loadMissing('ports');
        }

        $ports = $ports->filter(function (PortPoe $reading) use ($device) {
            $port = PortCache::get($reading->port_id);

            return $port !== null && $port->device_id === $device->device_id && ! $port->deleted && ! $port->disabled;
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

        $ports = $this->pollablePorts($os->getDevice());
        if (! $ports->exists()) {
            return;
        }

        try {
            $readings = $os->pollPoe();
        } catch (SnmpConnectionException $e) {
            Log::warning('Device did not answer, PoE readings were not updated: ' . $e->getMessage());

            return;
        }

        $readings = $readings->keyBy('port_id');
        $portIds = DB::transaction(function () use ($ports, $readings) {
            // Lock the rows through the upsert so discovery can safely remove ports.
            $portIds = $ports->lockForUpdate()->pluck('ports_poe.port_id');
            $missing = new PortPoe;

            $samples = $portIds->map(function (int $portId) use ($readings, $missing) {
                $poe = $readings->get($portId, $missing);

                return [
                    'port_id' => $portId,
                    'consumption' => $poe->consumption,
                    'available' => $poe->available,
                    'allocated' => $poe->allocated,
                    'peak' => $poe->peak,
                    'class' => $poe->class,
                    'enabled' => $poe->enabled ?? $poe->status?->impliesEnabled() ?? ($poe->consumption > 0 ? true : null),
                    'status' => $poe->status?->value,
                ];
            });

            foreach ($samples->chunk(1000) as $chunk) {
                PortPoe::upsert($chunk->all(), ['port_id']);
            }

            return $portIds;
        });

        $rrdDefinition = RrdDefinition::make()
            ->addDataset('PortPwrAllocated', 'GAUGE', 0)
            ->addDataset('PortPwrAvailable', 'GAUGE', 0)
            ->addDataset('PortConsumption', 'GAUGE', 0)
            ->addDataset('PortMaxPwrDrawn', 'GAUGE', 0);

        foreach ($portIds as $portId) {
            $poe = $readings->get($portId);
            if (! $poe?->hasPowerReadings()) {
                continue;
            }

            $port = PortCache::get($portId);
            if ($port === null || $port->deleted || $port->disabled) {
                continue;
            }

            $datastore->write('poe', [
                'PortPwrAllocated' => self::milliwatts($poe->allocated),
                'PortPwrAvailable' => self::milliwatts($poe->available),
                'PortConsumption' => self::milliwatts($poe->consumption),
                'PortMaxPwrDrawn' => self::milliwatts($poe->peak),
            ], ['ifName' => (string) $port->ifName], [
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
