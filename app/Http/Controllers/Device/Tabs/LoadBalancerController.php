<?php

declare(strict_types=1);

/**
 * LoadBalancerController.php
 *
 * -Description-
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Http\Controllers\Device\Tabs;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Device\Tabs\LoadBalancer\Data\LoadBalancerItem;
use App\Models\Device;
use App\Models\Loadbalancer;
use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Interfaces\UI\DeviceTab;
use WeakMap;

/**
 * Scoped so the tab bar and the page share section counts for the same Device
 */
#[Scoped]
class LoadBalancerController extends Controller implements DeviceTab
{
    private const array TRAFFIC_SECTION_GRAPHS = [
        'device_loadbalancer_currconns' => 'Current Connections',
        'device_loadbalancer_conns' => 'Connections',
        'device_loadbalancer_bits' => 'Bits',
        'device_loadbalancer_pkts' => 'Packets',
    ];

    private const array TRAFFIC_ITEM_GRAPHS = [
        'loadbalancer_currconns' => 'Current Connections',
        'loadbalancer_conns' => 'Connections',
        'loadbalancer_bits' => 'Bits',
        'loadbalancer_pkts' => 'Packets',
    ];

    private const array CONNECTION_SECTION_GRAPHS = [
        'device_loadbalancer_currconns' => 'Current Connections',
        'device_loadbalancer_conns' => 'Connections',
    ];

    private const array CONNECTION_ITEM_GRAPHS = [
        'loadbalancer_currconns' => 'Current Connections',
        'loadbalancer_conns' => 'Connections',
    ];

    /** @var WeakMap<Device, array<string, int>> */
    private WeakMap $counts;

    public function __construct()
    {
        $this->counts = new WeakMap;
    }

    public function visible(Device $device): bool
    {
        return $this->counts($device) !== [];
    }

    public function slug(): string
    {
        return 'loadbalancer';
    }

    public function icon(): string
    {
        return 'fa-balance-scale';
    }

    public function name(): string
    {
        return __('Load Balancer');
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Device $device, Request $request): array
    {
        return [];
    }

    public function index(Device $device, Request $request): View
    {
        $this->authorize('view', $device);

        $link = fn (LoadBalancerType $section, array $params = []): string => $this->link($device, $section, $params);
        $counts = $this->counts($device);
        $sections = array_filter(LoadBalancerType::cases(), fn (LoadBalancerType $type): bool => isset($counts[$type->value]));
        $request->validate([
            'type' => 'nullable|string',
            'id' => 'nullable|integer',
            'graph' => 'nullable|string',
            'sort' => 'nullable|string',
            'order' => 'nullable|in:asc,desc',
        ]);

        $section = LoadBalancerType::tryFromSlug($request->string('type')->value() ?: null);
        $section = in_array($section, $sections, true) ? $section : (reset($sections) ?: null);

        $data = [
            'device' => $device,
            'section' => $section?->slug(),
            'options' => collect($sections)->mapWithKeys(fn (LoadBalancerType $option): array => [$option->slug() => [
                'text' => $option->pluralLabel() . ' (' . $counts[$option->value] . ')',
                'link' => $link($option),
            ]])->all(),
            'link' => $link,
            'graphs' => [],
            'graphVars' => [],
        ];

        if (! $section instanceof LoadBalancerType) {
            return view('device.tabs.loadbalancer', $data);
        }

        $items = $this->items($device, $section);
        $item = $request->filled('id') ? $items->get($request->integer('id')) : null;

        if ($item) {
            $members = $section === LoadBalancerType::Pool
                ? $this->items($device, LoadBalancerType::PoolMember, $item->name)
                : new Collection;

            return view('device.tabs.loadbalancer', [
                'page' => 'detail',
                'item' => $item,
                'columns' => $this->columns($section),
                'members' => $members->isEmpty() ? null : $this->table($device, $members, LoadBalancerType::PoolMember, $this->columns(LoadBalancerType::PoolMember), showPool: false),
                'graphs' => $this->itemGraphs($device, $section),
                'graphVars' => ['id' => $item->id],
            ] + $data);
        }

        // the list can show one of the item graphs under each row
        $itemGraphs = $this->itemGraphs($device, $section);
        $rowGraph = $request->string('graph')->value();
        $rowGraph = isset($itemGraphs[$rowGraph]) ? $rowGraph : null;
        $sorting = [
            'sort' => $request->string('sort')->value() ?: 'name',
            'order' => $request->string('order')->value() ?: 'asc',
            'graph' => $rowGraph,
        ];

        $sectionGraphs = $this->sectionGraphs($device, $section);

        return view('device.tabs.loadbalancer', [
            'page' => 'list',
            'table' => $this->table($device, $items, $section, $this->columns($section), $sorting),
            'rowGraph' => $rowGraph,
            'rowGraphOptions' => $itemGraphs === [] ? [] : collect(['' => 'None'] + $itemGraphs)->map(fn (string $title, string $graph): array => [
                'text' => __($title),
                'link' => $link($section, ['graph' => $graph, 'sort' => $sorting['sort'], 'order' => $sorting['order']]),
            ])->all(),
            'graphs' => $sectionGraphs,
            'graphVars' => $sectionGraphs === [] ? [] : ['lb_type' => $section->value],
        ] + $data);
    }

    /**
     * @return array<string, int> counts keyed by LoadBalancerType value, in display order
     */
    private function counts(Device $device): array
    {
        if (! $this->counts->offsetExists($device)) {
            $raw = $device->loadbalancers()
                ->groupBy('type')
                ->selectRaw('type, count(*) as total')
                ->pluck('total', 'type');

            $counts = [];
            foreach (LoadBalancerType::cases() as $type) {
                $total = (int) ($raw[$type->value] ?? 0);
                if ($total > 0) {
                    $counts[$type->value] = $total;
                }
            }

            $this->counts[$device] = $counts;
        }

        return $this->counts[$device];
    }

    /**
     * @return Collection<int, LoadBalancerItem>
     */
    private function items(Device $device, LoadBalancerType $type, ?string $poolName = null): Collection
    {
        $query = $device->loadbalancers()
            ->where('type', $type)
            ->orderBy('name');

        if ($poolName !== null) {
            $query->where('pool', $poolName);
        }

        /** @var Collection<int, Loadbalancer> $records */
        $records = $query->get()->keyBy('id')->toBase();

        $poolIds = $records->contains(fn (Loadbalancer $record): bool => $record->pool !== null && $record->pool !== '')
            ? $device->loadbalancers()
                ->where('type', LoadBalancerType::Pool)
                ->pluck('id', 'name')
                ->all()
            : [];

        $serverAddresses = $type === LoadBalancerType::PoolMember
            && $records->contains(fn (Loadbalancer $record): bool => $record->address === null || $record->address === '')
            ? $device->loadbalancers()
                ->where('type', LoadBalancerType::RealServer)
                ->whereNotNull('address')
                ->pluck('address', 'name')
                ->all()
            : [];

        $columnKeys = array_keys($this->columns($type));
        $detailTitles = $this->detailTitles($type);

        return $records->map(function (Loadbalancer $record) use ($poolIds, $serverAddresses, $columnKeys, $detailTitles): LoadBalancerItem {
            $rawAddress = $record->address !== null && $record->address !== ''
                ? $record->address
                : ($serverAddresses[$record->name] ?? null);

            $columns = [];
            foreach ($columnKeys as $key) {
                $value = $record->extra($key);
                if ($value !== null && $value !== '') {
                    $columns[$key] = (string) $value;
                }
            }

            $details = [];
            foreach ($detailTitles as $key => $title) {
                $value = $record->extra($key);
                if ($value !== null && $value !== '') {
                    $details[$title] = (string) $value;
                }
            }

            return new LoadBalancerItem(
                id: $record->id,
                name: $record->name,
                severity: $record->status->severity(),
                status: $record->status === LoadBalancerStatus::Ok
                    ? __('Ok')
                    : ($record->status_message ?: $record->status->label()),
                address: $this->formatAddress($rawAddress, $record->port),
                pool: $record->pool,
                poolId: $record->pool !== null ? ($poolIds[$record->pool] ?? null) : null,
                columns: $columns,
                details: $details,
            );
        });
    }

    /**
     * @return array<string, string> extra key => column title
     */
    private function columns(LoadBalancerType $type): array
    {
        return match ($type) {
            LoadBalancerType::VirtualServer => [
                'policy_map' => __('Policy Map'),
                'protocol' => __('Type'),
            ],
            LoadBalancerType::Pool => [
                'monitor' => __('Monitor'),
                'active_members' => __('Active Members'),
                'minimum_members' => __('Minimum Members'),
                'predictor' => __('Predictor'),
            ],
            LoadBalancerType::PoolMember => [
                'priority' => __('Priority'),
                'weight' => __('Weight'),
            ],
            LoadBalancerType::RealServer => [
                'health_monitor' => __('Health Monitor'),
                'weight' => __('Weight'),
            ],
            LoadBalancerType::Certificate => [
                'days_left' => __('Days Left'),
            ],
            default => [],
        };
    }

    /**
     * @return array<string, string> extra key => detail label
     */
    private function detailTitles(LoadBalancerType $type): array
    {
        return match ($type) {
            LoadBalancerType::VirtualService => [
                'vs_name' => __('Virtual Server'),
            ],
            LoadBalancerType::Pool => [
                'pool_down_action' => __('Pool Down Action'),
                'description' => __('Description'),
            ],
            LoadBalancerType::PoolMember,
            LoadBalancerType::RealServer => [
                'description' => __('Description'),
            ],
            default => [],
        };
    }

    /**
     * @return array<string, string> graph type => title
     */
    private function sectionGraphs(Device $device, LoadBalancerType $type): array
    {
        if ($device->os === 'acsw' && $type === LoadBalancerType::RealServer) {
            return self::CONNECTION_SECTION_GRAPHS;
        }

        return match ($type) {
            LoadBalancerType::VirtualServer,
            LoadBalancerType::VirtualService,
            LoadBalancerType::RealServer => self::TRAFFIC_SECTION_GRAPHS,
            LoadBalancerType::BandwidthController => [
                'device_loadbalancer_bits' => 'Traffic',
                'device_loadbalancer_dropped_bits' => 'Traffic Dropped',
                'device_loadbalancer_pkts' => 'Packets',
            ],
            LoadBalancerType::WideIp => [
                'device_loadbalancer_requests' => 'Total Requests',
                'device_loadbalancer_resolved' => 'Resolved Requests',
                'device_loadbalancer_dropped' => 'Dropped Requests',
            ],
            LoadBalancerType::GslbPool => [
                'device_loadbalancer_resolved' => 'Resolved Requests',
                'device_loadbalancer_dropped' => 'Dropped Requests',
            ],
            default => [],
        };
    }

    /**
     * @return array<string, string> graph type => title
     */
    private function itemGraphs(Device $device, LoadBalancerType $type): array
    {
        if ($device->os === 'acsw' && in_array($type, [LoadBalancerType::Pool, LoadBalancerType::PoolMember, LoadBalancerType::RealServer], true)) {
            return self::CONNECTION_ITEM_GRAPHS;
        }

        return match ($type) {
            LoadBalancerType::VirtualServer,
            LoadBalancerType::VirtualService,
            LoadBalancerType::Pool,
            LoadBalancerType::PoolMember,
            LoadBalancerType::RealServer => self::TRAFFIC_ITEM_GRAPHS,
            LoadBalancerType::BandwidthController => [
                'loadbalancer_bits' => 'Traffic',
                'loadbalancer_dropped_bits' => 'Traffic Dropped',
                'loadbalancer_pkts' => 'Packets',
            ],
            LoadBalancerType::WideIp,
            LoadBalancerType::GslbPool => [
                'loadbalancer_requests' => 'Requests',
            ],
            default => [],
        };
    }

    private function formatAddress(?string $address, ?int $port): ?string
    {
        if ($address === null || $address === '') {
            return null;
        }

        if ($port === null) {
            return $address;
        }

        return str_contains($address, ':') ? "[$address]:$port" : "$address:$port";
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function link(Device $device, LoadBalancerType $section, array $params = []): string
    {
        return route('device.loadbalancer', ['device' => $device->device_id, 'type' => $section->slug()] + array_filter($params));
    }

    /**
     * What the item table shows, columns without values left out.
     * With $sorting, the items are sorted and the headers link to sorting by their column.
     *
     * @param  Collection<int, LoadBalancerItem>  $items
     * @param  array<string, string>  $columnTitles  column key => title
     * @param  array{sort: string, order: string, graph: string|null}|null  $sorting
     * @return array{items: Collection<int, LoadBalancerItem>, section: LoadBalancerType, address: bool, pool: bool, columns: array<string, string>, headers: list<array{title: string, link: string|null, order: string|null}>}
     */
    private function table(Device $device, Collection $items, LoadBalancerType $section, array $columnTitles, ?array $sorting = null, bool $showPool = true): array
    {
        $address = $items->contains(fn (LoadBalancerItem $item): bool => $item->address !== null);
        $pool = $showPool && $items->contains(fn (LoadBalancerItem $item): bool => $item->pool !== null);
        $columns = array_filter($columnTitles, fn (string $key) => $items->contains(fn (LoadBalancerItem $item): bool => isset($item->columns[$key])), ARRAY_FILTER_USE_KEY);

        /** @var array<string, array{string, Closure(LoadBalancerItem): mixed}> $fields sort key => [title, the value to sort an item by] */
        $fields = ['name' => [__('Name'), fn (LoadBalancerItem $item): string => $item->name]];
        if ($address) {
            $fields['address'] = [__('Address'), fn (LoadBalancerItem $item): ?string => $item->address];
        }
        if ($pool) {
            $fields['pool'] = [__('Pool'), fn (LoadBalancerItem $item): ?string => $item->pool];
        }
        foreach ($columns as $key => $title) {
            $fields[$key] = [$title, fn (LoadBalancerItem $item) => $item->columns[$key] ?? null];
        }
        $fields['status'] = [__('Status'), fn (LoadBalancerItem $item): int => $item->severity->value];

        $sort = $sorting && isset($fields[$sorting['sort']]) ? $sorting['sort'] : null;
        if ($sort) {
            $value = $fields[$sort][1];
            $direction = $sorting['order'] == 'desc' ? -1 : 1;
            $items = $items->sort(fn (LoadBalancerItem $a, LoadBalancerItem $b): int => $direction * $this->compare($value($a), $value($b)));
        }

        return [
            'items' => $items,
            'section' => $section,
            'address' => $address,
            'pool' => $pool,
            'columns' => $columns,
            'headers' => collect($fields)->map(fn (array $field, string $key): array => [
                'title' => $field[0],
                'link' => $sorting ? $this->link($device, $section, [
                    'graph' => $sorting['graph'],
                    'sort' => $key,
                    'order' => $key == $sort && $sorting['order'] == 'asc' ? 'desc' : 'asc',
                ]) : null,
                'order' => $key == $sort ? $sorting['order'] : null,
            ])->values()->all(),
        ];
    }

    /**
     * Numbers compare by value, everything else in natural order ignoring case
     */
    private function compare(mixed $a, mixed $b): int
    {
        if (is_numeric($a) && is_numeric($b)) {
            return $a <=> $b;
        }

        return strnatcasecmp((string) $a, (string) $b);
    }
}
