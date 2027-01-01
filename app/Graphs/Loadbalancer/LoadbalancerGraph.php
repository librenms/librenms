<?php

declare(strict_types=1);

namespace App\Graphs\Loadbalancer;

use App\Data\Graphing\GraphPageContext;
use App\Graphs\AbstractSeriesGraph;
use App\Models\Loadbalancer;
use Illuminate\Support\Collection;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Exceptions\NoGraphData;

/**
 * A graph of one load balancer object, viewable by users who can view it.
 */
abstract class LoadbalancerGraph extends AbstractSeriesGraph
{
    use BuildsLoadbalancerSeries;

    private ?Loadbalancer $loadbalancer = null;

    /** @var Collection<int, Loadbalancer>|null */
    private ?Collection $members = null;

    protected function isAuthorized(): bool
    {
        $lb = $this->findLoadbalancer();

        return $lb instanceof Loadbalancer && $this->canView($lb);
    }

    protected function validation(): array
    {
        return ['id' => 'required|integer'];
    }

    public function getPageContext(): GraphPageContext
    {
        $lb = $this->findLoadbalancer();

        return new GraphPageContext(
            $lb?->device,
            subtitle: $lb instanceof Loadbalancer
                ? __('graph.loadbalancer.subtitle', ['type' => $lb->type->label(), 'name' => $lb->name])
                : null,
        );
    }

    public function getTitle(): string
    {
        $lb = $this->loadbalancer();

        return $lb->device?->shortDisplayName() . '::' . $lb->name;
    }

    /**
     * @throws NoGraphData
     */
    protected function loadbalancer(): Loadbalancer
    {
        return $this->findLoadbalancer() ?? throw new NoGraphData;
    }

    /**
     * @throws NoGraphData
     */
    protected function requireType(LoadBalancerType ...$allowed): Loadbalancer
    {
        $lb = $this->loadbalancer();
        if (! in_array($lb->type, $allowed, true)) {
            throw new NoGraphData;
        }

        return $lb;
    }

    /**
     * Members belonging to a pool, cached per graph instance with the device relation attached.
     *
     * @return Collection<int, Loadbalancer>
     */
    protected function poolMembers(Loadbalancer $pool): Collection
    {
        if ($this->members instanceof Collection) {
            return $this->members;
        }

        $members = Loadbalancer::where('device_id', $pool->device_id)
            ->where('type', LoadBalancerType::PoolMember)
            ->where('pool', $pool->name)
            ->orderBy('name')
            ->get();

        if ($pool->device !== null) {
            $members->each(fn (Loadbalancer $member) => $member->setRelation('device', $pool->device));
        }

        return $this->members = $members;
    }

    private function findLoadbalancer(): ?Loadbalancer
    {
        return $this->params->id === null ? null : ($this->loadbalancer ??= Loadbalancer::with('device')->find($this->params->id));
    }
}
