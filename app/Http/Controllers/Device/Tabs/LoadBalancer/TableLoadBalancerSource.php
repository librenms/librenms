<?php

declare(strict_types=1);

namespace App\Http\Controllers\Device\Tabs\LoadBalancer;

use App\Http\Controllers\Device\Tabs\LoadBalancer\Data\LoadBalancerItem;
use App\Models\Device;
use App\Models\Loadbalancer;
use Illuminate\Support\Collection;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;

/**
 * Shared LoadBalancerSource backed by the loadbalancers table.
 */
abstract class TableLoadBalancerSource implements LoadBalancerSource
{
    /** @var array<string, int>|null */
    private ?array $counts = null;

    /** @var array<string, int>|null pool ids by name */
    private ?array $poolIds = null;

    public function __construct(protected readonly Device $device)
    {
    }

    /**
     * @return list<LoadBalancerType>
     */
    abstract protected function types(): array;

    /**
     * @return array<string, mixed>
     */
    abstract protected function sectionFields(LoadBalancerSection $section, Loadbalancer $record): array;

    public function counts(): array
    {
        if ($this->counts !== null) {
            return $this->counts;
        }

        $counts = $this->device->loadbalancers()
            ->whereIn('type', array_map(fn (LoadBalancerType $type): string => $type->value, $this->types()))
            ->where('disabled', false)
            ->groupBy('type')
            ->selectRaw('type, count(*) as total')
            ->pluck('total', 'type');

        $result = [];
        foreach ($this->types() as $type) {
            $total = (int) ($counts[$type->value] ?? 0);
            if ($total > 0) {
                $result[$type->section()->value] = $total;
            }
        }

        return $this->counts = $result;
    }

    public function items(LoadBalancerSection $section): Collection
    {
        $type = LoadBalancerType::fromSection($section);
        if (! in_array($type, $this->types(), true)) {
            return new Collection;
        }

        return $this->records($type)
            ->map(fn (Loadbalancer $record): LoadBalancerItem => new LoadBalancerItem(...$this->sectionFields($section, $record) + [
                'id' => $record->id,
                'name' => $record->name,
                'severity' => $record->status->severity(),
                'status' => $record->status === LoadBalancerStatus::Ok
                    ? __('Ok')
                    : ($record->status_message ?: $record->status->label()),
            ]));
    }

    public function members(LoadBalancerSection $section, LoadBalancerItem $item): Collection
    {
        if ($section !== LoadBalancerSection::Pools) {
            return new Collection;
        }

        return $this->items(LoadBalancerSection::PoolMembers)->where('pool', $item->name);
    }

    /**
     * @return array<string, int>
     */
    protected function poolIds(): array
    {
        return $this->poolIds ??= $this->records(LoadBalancerType::Pool)->map->name->flip()->all();
    }

    /**
     * Enabled load balancer records of a type, keyed by id.
     *
     * @return Collection<int, Loadbalancer>
     */
    protected function records(LoadBalancerType $type): Collection
    {
        return $this->device->loadbalancers()
            ->where('type', $type)
            ->where('disabled', false)
            ->orderBy('name')
            ->get()
            ->keyBy('id')
            ->toBase();
    }

    protected function formatAddress(?string $address, ?int $port): ?string
    {
        if ($address === null || $address === '') {
            return null;
        }

        return $port !== null ? "$address:$port" : $address;
    }
}
