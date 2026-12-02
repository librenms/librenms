<?php

namespace LibreNMS\Modules;

use App\Facades\PortCache;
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
use LibreNMS\RRD\RrdNaming;
use LibreNMS\Traits\RequiresPollingMethod;
use LibreNMS\Util\Number;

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
        foreach ($readings as $poe) {
            $port = PortCache::get($poe->port_id);
            if ($port === null || $port->device_id !== $os->getDeviceId() || $port->deleted || $port->disabled) {
                continue;
            }

            $poe->enabled ??= $poe->status?->impliesEnabled() ?? ($poe->consumption > 0 ? true : null);
            $hasPower = $poe->hasPowerReadings();
            if (! $hasPower && $poe->status === null && $poe->enabled === null) {
                continue;
            }

            $samples[] = [
                'port_id' => $poe->port_id,
                'consumption' => $poe->consumption,
                'available' => $poe->available,
                'allocated' => $poe->allocated,
                'peak' => $poe->peak,
                'class' => $poe->class,
                'enabled' => $poe->enabled,
                'status' => $poe->status,
            ];

            if ($hasPower) {
                // the rrd keeps milliwatts
                $graphSamples[$poe->port_id] = ['ifName' => (string) $port->ifName, 'fields' => [
                    'PortPwrAllocated' => self::milliwatts($poe->allocated),
                    'PortPwrAvailable' => self::milliwatts($poe->available),
                    'PortConsumption' => self::milliwatts($poe->consumption),
                    'PortMaxPwrDrawn' => self::milliwatts($poe->peak),
                ]];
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
                'rrd_name' => RrdNaming::portName($portId, 'poe'),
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
                ->get(['ports.ifIndex', 'consumption', 'available', 'allocated', 'peak', 'class', 'enabled', 'status']),
        ];
    }

    private static function milliwatts(int|float|null $watts): int|float|null
    {
        return $watts === null ? null : Number::cast(round($watts * 1000, 3));
    }

    /** @return Builder<PortPoe> */
    private function samples(Device $device): Builder
    {
        return PortPoe::whereIn('ports_poe.port_id', $device->ports()->select('port_id'));
    }
}
