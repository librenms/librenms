<?php

/**
 * PortHostLookup.php
 *
 * The hosts seen on a page of ports: MACs from the forwarding and neighbor tables, and their IPs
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Http\Controllers\Search;

use App\Models\Ipv4Mac;
use App\Models\Ipv6Nd;
use App\Models\PortsFdb;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LibreNMS\Util\IP;

readonly class PortHostLookup
{
    private const int MAC_CHUNK_SIZE = 1000;

    /** Keeps the temporary tables of a query in memory, with many trunks they are slow on disk */
    private const int ENTRIES_PER_QUERY = 50000;

    public function __construct(private User $user)
    {
    }

    /**
     * @param  Collection<int, int>  $portIds
     * @param  int|null  $limit  how many MACs to return for each port, a trunk can have thousands
     * @return array<int, array{total: int, hosts: list<array{mac: string, ips: list<string>}>}> by port id, ports without hosts are left out
     */
    public function find(Collection $portIds, ?int $limit = null): array
    {
        $rows = collect($this->batches($portIds))->flatMap(fn (array $batch): Collection => $this->macs(collect($batch), $limit));
        $ips = $this->ips($rows->pluck('mac_address')->unique()->values());

        $found = [];
        foreach ($rows as $row) {
            $found[(int) $row->port_id]['total'] = (int) $row->total;
            $found[(int) $row->port_id]['hosts'][] = ['mac' => (string) $row->mac_address, 'ips' => $ips[$row->mac_address] ?? []];
        }

        return $found;
    }

    /**
     * @param  Collection<int, int>  $portIds
     * @return list<list<int>>
     */
    private function batches(Collection $portIds): array
    {
        $counts = PortsFdb::query()->toBase()->whereIn('port_id', $portIds)
            ->selectRaw('port_id, COUNT(*) as entries')->groupBy('port_id')->pluck('entries', 'port_id');

        $batches = [];
        $batch = [];
        $entries = 0;
        foreach ($portIds as $portId) {
            $count = (int) $counts->get($portId, 0);
            if ($batch !== [] && $entries + $count > self::ENTRIES_PER_QUERY) {
                $batches[] = $batch;
                $batch = [];
                $entries = 0;
            }
            $batch[] = $portId;
            $entries += $count;
        }

        return $batch === [] ? $batches : [...$batches, $batch];
    }

    /**
     * MACs with a known IPv4 address first, they say the most about what is connected
     *
     * @param  Collection<int, int>  $portIds
     * @return Collection<int, \stdClass>
     */
    private function macs(Collection $portIds, ?int $limit): Collection
    {
        $seen = null;
        foreach ([PortsFdb::hasAccess($this->user), Ipv4Mac::hasAccess($this->user), Ipv6Nd::hasAccess($this->user)] as $query) {
            $table = $query->getModel()->getTable();
            $source = $query->toBase()->select(["$table.port_id", "$table.mac_address"])
                ->whereIn("$table.port_id", $portIds)
                ->whereNotIn("$table.mac_address", HostListQuery::JUNK_MACS);
            $seen = $seen === null ? $source : $seen->union($source);
        }

        $macs = DB::query()->fromSub($seen, 'seen')->select(['seen.port_id', 'seen.mac_address'])->selectSub(
            Ipv4Mac::hasAccess($this->user)->toBase()->selectRaw('1')->whereColumn('ipv4_mac.mac_address', 'seen.mac_address')->limit(1),
            'has_ip'
        );
        $ranked = DB::query()->fromSub($macs, 'macs')->select(['port_id', 'mac_address'])
            ->selectRaw('COUNT(*) OVER (PARTITION BY port_id) as total')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY port_id ORDER BY has_ip IS NULL, mac_address) as place');

        return DB::query()->fromSub($ranked, 'ranked')
            ->when($limit, fn ($query) => $query->where('place', '<=', $limit))
            ->orderBy('port_id')->orderBy('place')
            ->get();
    }

    /**
     * @param  Collection<int, string>  $macs
     * @return array<string, list<string>> IPv4 first and link local last
     */
    private function ips(Collection $macs): array
    {
        $found = [];
        foreach ($macs->chunk(self::MAC_CHUNK_SIZE) as $chunk) {
            $entries = Ipv4Mac::hasAccess($this->user)->whereIn('mac_address', $chunk)->toBase()->distinct()->get(['mac_address', 'ipv4_address as ip'])
                ->concat(Ipv6Nd::hasAccess($this->user)->whereIn('mac_address', $chunk)->toBase()->distinct()->get(['mac_address', 'ipv6_address as ip']));
            foreach ($entries as $entry) {
                if ($ip = IP::parse($entry->ip, true)) {
                    $found[$entry->mac_address][$ip->compressed()] = $ip;
                }
            }
        }

        return array_map(function (array $ips): array {
            uasort($ips, fn (IP $a, IP $b): int => [$a->isLinkLocal(), strlen($a->packed()), $a->packed()] <=> [$b->isLinkLocal(), strlen($b->packed()), $b->packed()]);

            return array_map(strval(...), array_keys($ips));
        }, $found);
    }
}
