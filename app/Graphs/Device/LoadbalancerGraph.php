<?php

declare(strict_types=1);

namespace App\Graphs\Device;

use App\Graphs\Loadbalancer\BuildsLoadbalancerSeries;
use App\Models\Loadbalancer;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use LibreNMS\Enum\LoadBalancerType;

/**
 * Aggregate graph across all load balancer objects of a given type on one device.
 */
abstract class LoadbalancerGraph extends DeviceGraph
{
    use BuildsLoadbalancerSeries;

    /** @var Collection<int, Loadbalancer>|null */
    private ?Collection $items = null;

    protected function validation(): array
    {
        return ['lb_type' => ['nullable', Rule::enum(LoadBalancerType::class)]];
    }

    public function getTitle(): string
    {
        return $this->device()->display . '::' . $this->lbType()->section()->title();
    }

    protected function lbType(): LoadBalancerType
    {
        return LoadBalancerType::tryFrom((string) $this->params->input->string('lb_type'))
            ?? LoadBalancerType::VirtualServer;
    }

    /**
     * @return Collection<int, Loadbalancer>
     */
    protected function loadbalancers(): Collection
    {
        if ($this->items instanceof Collection) {
            return $this->items;
        }

        $device = $this->device();

        return $this->items = $device->loadbalancers()
            ->where('type', $this->lbType())
            ->where('disabled', false)
            ->orderBy('name')
            ->get()
            ->each(fn (Loadbalancer $lb) => $lb->setRelation('device', $device));
    }
}
