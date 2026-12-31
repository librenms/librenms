<?php

declare(strict_types=1);

namespace LibreNMS\Modules;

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
use LibreNMS\Traits\RequiresPollingMethod;

class Loadbalancers implements Module
{
    use RequiresPollingMethod;
    use SyncsModels;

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
        ModuleModelObserver::observe(Loadbalancer::class, 'Load Balancers');
        $this->syncModels($device, 'loadbalancers', $discovered, $device->loadbalancers()->get());
        ModuleModelObserver::done();
    }

    public function shouldPoll(OS $os): bool
    {
        return $os instanceof LoadBalancerPolling
            && $this->hasAvailableMethod($os)
            && $os->getDevice()->loadbalancers()->where('disabled', false)->exists();
    }

    public function poll(OS $os, WriteInterface $datastore): void
    {
        if (! $os instanceof LoadBalancerPolling) {
            return;
        }

        $device = $os->getDevice();
        $items = $device->loadbalancers()->where('disabled', false)->get()
            ->each(fn (Loadbalancer $item) => $item->setRelation('device', $device));
        if ($items->isEmpty()) {
            return;
        }

        try {
            $os->pollLoadBalancers($items, $datastore);
        } catch (SnmpConnectionException $snmpConnectionException) {
            Log::warning('Device did not answer, load balancers were not updated: ' . $snmpConnectionException->getMessage());

            return;
        }

        foreach ($items as $item) {
            if (! $item->isDirty()) {
                continue;
            }

            if ($item->isDirty('status')) {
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

            $item->save();
        }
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
