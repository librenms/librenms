<?php

declare(strict_types=1);

namespace LibreNMS\Modules;

use App\Data\TimeSeries\MetricCollector;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Loadbalancer;
use App\Observers\ModuleModelObserver;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\LoadBalancerDiscovery;
use LibreNMS\Interfaces\Module;
use LibreNMS\Interfaces\Polling\LoadBalancerPolling;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Traits\RequiresPollingMethod;

class Loadbalancers implements Module
{
    use RequiresPollingMethod;
    use SyncsModels;

    private const array GAUGE_DATASETS = [
        'curconns',
        'peakconns',
        'responsetime',
        'minup',
        'currup',
        'l7currreqs',
    ];

    /**
     * @return string[]
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * @return list<PollingMethodType>
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    public function shouldDiscover(OS $os): bool
    {
        return $os instanceof LoadBalancerDiscovery && $this->hasAvailableMethod($os);
    }

    public function discover(OS $os): void
    {
        if (! $os instanceof LoadBalancerDiscovery) {
            return;
        }

        try {
            $discovered = $os->discoverLoadBalancers();
        } catch (SnmpConnectionException $snmpConnectionException) {
            Log::warning('Device did not answer, keeping the discovered load balancers: ' . $snmpConnectionException->getMessage());

            return;
        }

        $device = $os->getDevice();
        $existing = $device->loadbalancers()->get();
        $previousStatuses = $existing->pluck('status', 'id');

        ModuleModelObserver::observe(Loadbalancer::class, 'Load Balancers');
        $synced = $this->syncModels($device, 'loadbalancers', $discovered, $existing);
        ModuleModelObserver::done();

        foreach ($synced as $item) {
            if (! $item instanceof Loadbalancer) {
                continue;
            }
            $previous = $previousStatuses->get($item->id);
            if ($previous instanceof LoadBalancerStatus && $item->status !== $previous) {
                $this->logStatusChange($item);
            }
        }
    }

    public function shouldPoll(OS $os): bool
    {
        return $os instanceof LoadBalancerPolling
            && $this->hasAvailableMethod($os)
            && $os->getDevice()->loadbalancers()->exists();
    }

    public function poll(OS $os, WriteInterface $datastore): void
    {
        if (! $os instanceof LoadBalancerPolling) {
            return;
        }

        $device = $os->getDevice();
        $items = $device->loadbalancers()->get()
            ->each(fn (Loadbalancer $item) => $item->setRelation('device', $device));
        if ($items->isEmpty()) {
            return;
        }

        /** @var MetricCollector<Loadbalancer> $metrics */
        $metrics = new MetricCollector(['loadbalancer', 'loadbalancer_l7']);

        try {
            $os->pollLoadBalancers($items, $metrics);
        } catch (SnmpConnectionException $snmpConnectionException) {
            Log::warning('Device stopped answering during load balancer polling: ' . $snmpConnectionException->getMessage());
        }

        foreach ($metrics->entries() as $entry) {
            $rrdDef = RrdDefinition::make();
            foreach (array_keys($entry->fields) as $name) {
                $rrdDef->addDataset($name, in_array($name, self::GAUGE_DATASETS, true) ? 'GAUGE' : 'COUNTER', 0);
            }

            $datastore->write($entry->identity->measurement, $entry->fields, $entry->identity->tags, [
                'metric' => $entry->identity,
                'rrd_def' => $rrdDef,
            ]);
        }

        foreach ($items as $item) {
            if (! $item->isDirty()) {
                continue;
            }

            if ($item->isDirty('status')) {
                $this->logStatusChange($item);
            }

            $item->save();
        }
    }

    /**
     * Build a Loadbalancer model, optionally applying a [status, status_message] tuple.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array{LoadBalancerStatus, string|null}|null  $status
     */
    public static function make(array $attributes, ?array $status = null): Loadbalancer
    {
        if ($status !== null) {
            [$attributes['status'], $attributes['status_message']] = $status;
        }

        return new Loadbalancer($attributes);
    }

    /**
     * Apply a [status, status_message] tuple to a Loadbalancer model when present.
     *
     * @param  array{LoadBalancerStatus, string|null}|null  $status
     */
    public static function applyStatus(Loadbalancer $item, ?array $status): void
    {
        if ($status === null) {
            return;
        }

        [$item->status, $item->status_message] = $status;
    }

    private function logStatusChange(Loadbalancer $item): void
    {
        $state = $item->status === LoadBalancerStatus::Ok
            ? 'Ok'
            : ($item->status_message ?: $item->status->label());

        Eventlog::log(
            "{$item->type->label()} '$item->name' is now: $state",
            $item->device_id,
            'loadbalancer',
            $item->status->severity(),
            $item->id,
        );
    }

    public function dataExists(Device $device): bool
    {
        return $device->loadbalancers()->exists();
    }

    public function cleanup(Device $device): int
    {
        return $device->loadbalancers()->delete();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dump(Device $device, string $type): ?array
    {
        return [
            'loadbalancers' => $device->loadbalancers()
                ->orderBy('type')
                ->orderBy('name')
                ->orderBy('lb_index')
                ->get()
                ->makeHidden(['id', 'device_id']),
        ];
    }
}
