<?php

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Port;
use App\Models\PortPoe;
use App\Observers\ModuleModelObserver;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Arr;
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
use LibreNMS\RRD\RrdNaming;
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

    /**
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    public function shouldDiscover(OS $os): bool
    {
        return $os instanceof PoeDiscovery && $this->hasAvailableMethod($os);
    }

    public function discover(OS $os): void
    {
        if (! $os instanceof PoeDiscovery) {
            return;
        }

        try {
            $discovered = $os->discoverPoe();
        } catch (SnmpConnectionException $snmpConnectionException) {
            Log::warning('Device did not answer, keeping the discovered PoE ports: ' . $snmpConnectionException->getMessage());

            return;
        }

        $device = $os->getDevice();
        $ports = $discovered->filter(function (PortPoe $poe) use ($device): bool {
            $port = PortCache::get($poe->port_id);

            return $port !== null && $port->device_id === $device->device_id && ! $port->deleted && ! $port->disabled && $poe->hasReadings();
        })->each($this->implyEnabled(...));

        ModuleModelObserver::observe(PortPoe::class);
        $this->syncModels($device, 'portsPoe', $ports, $device->portsPoe()->get());
        ModuleModelObserver::done();
    }

    /**
     * Only devices with discovered PoE ports are polled.
     */
    public function shouldPoll(OS $os): bool
    {
        return $os instanceof PoePolling
            && $this->hasAvailableMethod($os)
            && $this->pollablePorts($os->getDevice())->exists();
    }

    public function poll(OS $os, WriteInterface $datastore): void
    {
        if (! $os instanceof PoePolling) {
            return;
        }

        try {
            $readings = $os->pollPoe();
        } catch (SnmpConnectionException $snmpConnectionException) {
            Log::warning('Device did not answer, PoE readings were not updated: ' . $snmpConnectionException->getMessage());

            return;
        }

        $ports = $this->pollablePorts($os->getDevice())->get()->each(function (PortPoe $poe) use ($readings): void {
            $reading = $readings->get($poe->poe_index);
            $poe->fill($reading?->only(PortPoe::READINGS) ?? array_fill_keys(PortPoe::READINGS, null));
            $this->implyEnabled($poe);
        });

        PortPoe::upsert($ports->map(fn (PortPoe $poe) => Arr::only($poe->getAttributes(), ['port_id', 'poe_index', ...PortPoe::READINGS]))->all(), ['port_id']);

        $rrdDefinition = RrdDefinition::make()
            ->addDataset('PortPwrAllocated', 'GAUGE', 0)
            ->addDataset('PortPwrAvailable', 'GAUGE', 0)
            ->addDataset('PortConsumption', 'GAUGE', 0)
            ->addDataset('PortMaxPwrDrawn', 'GAUGE', 0);

        foreach ($ports as $poe) {
            if (! $poe->hasPowerReadings()) {
                continue;
            }

            // the rrd keeps milliwatts
            $datastore->write('poe', [
                'PortPwrAllocated' => self::milliwatts($poe->allocated),
                'PortPwrAvailable' => self::milliwatts($poe->available),
                'PortConsumption' => self::milliwatts($poe->consumption),
                'PortMaxPwrDrawn' => self::milliwatts($poe->peak),
            ], ['ifName' => (string) PortCache::get($poe->port_id)?->ifName], [
                'rrd_name' => RrdNaming::portName($poe->port_id, 'poe'),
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
        return $device->portsPoe()->delete();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dump(Device $device, string $type): ?array
    {
        return [
            'ports_poe' => $device->portsPoe()->getQuery()->orderBy('ports.ifIndex')
                ->get(['ports.ifIndex', 'poe_index', ...PortPoe::READINGS]),
        ];
    }

    private function implyEnabled(PortPoe $poe): void
    {
        $poe->enabled ??= $poe->status?->impliesEnabled() ?? ($poe->consumption > 0 ? true : null);
    }

    private static function milliwatts(int|float|null $watts): int|float|null
    {
        return $watts === null ? null : Number::cast(round($watts * 1000, 3));
    }

    /** @return HasManyThrough<PortPoe, Port, Device> */
    private function pollablePorts(Device $device): HasManyThrough
    {
        return $device->portsPoe()->where('ports.deleted', 0)->where('ports.disabled', 0)->where('ports_poe.poe_index', '!=', '');
    }
}
