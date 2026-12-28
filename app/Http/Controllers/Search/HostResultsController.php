<?php

/**
 * HostResultsController.php
 *
 * Network search results: one host as a summary, anything else as a list of hosts,
 * followed by the ports with a matching description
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

use App\Facades\LibrenmsConfig;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Search\Data\HostKey;
use App\Http\Controllers\Search\Data\HostRecord;
use App\Http\Controllers\Search\Data\HostSubnet;
use App\Http\Requests\HostSearchRequest;
use App\Models\Device;
use App\Models\Port;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\URL;
use LibreNMS\Util\Dns;
use LibreNMS\Util\IP;
use LibreNMS\Util\IPv4;
use LibreNMS\Util\Mac;
use LibreNMS\Util\SearchTerm;
use Throwable;

class HostResultsController extends Controller
{
    /**
     * Loopback and link local addresses are in use on many hosts, so they don't identify this one
     */
    private const array LOCAL_NETWORKS = ['127.0.0.0/8', '169.254.0.0/16', '::1/128', 'fe80::/10'];

    /** How many MACs the list of ports shows for each port */
    private const int MACS_PER_PORT = 3;

    public function __invoke(HostSearchRequest $request, Dns $dns): JsonResponse
    {
        $this->authorize('viewAny', Port::class);

        $response = $this->hostResults($request, $dns);

        // the locations view is about one host only
        if ($request->validated('view') === 'locations') {
            return $response;
        }

        try {
            return $this->withPorts($request, $response);
        } catch (Throwable $e) {
            // the hosts are still worth showing, the page says the ports are missing
            report($e);

            return response()->json([...$response->getData(true), 'ports_failed' => true]);
        }
    }

    private function hostResults(HostSearchRequest $request, Dns $dns): JsonResponse
    {
        $terms = $request->terms();

        // filters narrow a list, opening a host from that list asks for it directly
        if (count($terms) === 1 && ($request->filters() === [] || $request->validated('view') !== null)) {
            $response = $this->hostResponse($request, $terms[0], $dns);
            if ($response instanceof JsonResponse) {
                return $response;
            }
        }

        return $this->listResponse($request);
    }

    /**
     * Add the ports with a matching description, in place of the not found message when the search wasn't for an address
     */
    private function withPorts(HostSearchRequest $request, JsonResponse $response): JsonResponse
    {
        $ports = $request->portQuery()->build()
            ?->paginate((int) ($request->validated('per_page') ?? HostSearchRequest::DEFAULT_PER_PAGE), pageName: 'ports_page')
            ->withPath(route('search'))
            ->appends($request->except('ports_page'));
        if ($ports === null || $ports->total() === 0) {
            return $response;
        }

        $data = $response->getData(true);
        $isAddress = array_any($request->terms(), fn (SearchTerm $term): bool => $term->isIp() || $term->isFullMac());
        if ($data['mode'] === 'not_found' && ! $isAddress) {
            $data = ['mode' => 'ports', 'total' => 0, 'html' => ''];
        }

        return response()->json([...$data, 'ports' => [
            'total' => $ports->total(),
            'summary' => trans_choice('search.port_list.summary', $ports->total()),
            'html' => view('search.ports', [
                'ports' => $ports,
                'hosts' => new PortHostLookup($request->user())->find($ports->getCollection()->pluck('port_id'), self::MACS_PER_PORT),
            ])->render(),
        ]]);
    }

    /**
     * The summary of the host a term names, null when the term should be listed instead
     */
    private function hostResponse(HostSearchRequest $request, SearchTerm $term, Dns $dns): ?JsonResponse
    {
        $target = $this->hostTarget($term, $dns);
        if (! $target instanceof HostKey) {
            return null;
        }

        $host = new HostLookup($request->user())->find([$target], follow: true)[0];

        $searchedIp = $term->isExactIp() ? $term->ip : null;
        $subnet = new SubnetLookup($request->user())->find($host, $searchedIp);

        if ($host->isNotSeen()) {
            // not a host, but it may be the start of an IPv6 address, or the name or serial number of a device
            $mayBeListed = $term->mayBePartialIpv6()
                || (($target->hostname !== null || $term->isBareHex()) && $request->listQuery()->build()->exists());

            return $mayBeListed ? null : $this->notFoundResponse($request, $term, $subnet, $target->hostname ? $host->ips : []);
        }

        $device = $this->titleDevice($host);
        $viewUrl = fn (string $view): string => route('search', ['q' => $request->searchText(), 'view' => $view]);

        $html = $request->validated('view') === 'locations' && $host->currentLocations() !== []
            ? view('search.locations', ['host' => $host, 'summaryUrl' => $viewUrl('host')])
            : view('search.host', ['host' => $host, 'titleDevice' => $device, 'subnet' => $subnet, 'locationsUrl' => $viewUrl('locations')]);

        return response()->json([
            'mode' => 'host',
            'heading' => view('search.partials.heading', [
                'host' => $host,
                'name' => $target->hostname,
                'device' => $device,
                'nameUrl' => $this->nameUrl($host, $searchedIp),
            ])->render(),
            'html' => $html->render(),
        ]);
    }

    /**
     * The device this host is, unless all it was found by is an address many devices have
     */
    private function titleDevice(HostRecord $host): ?Device
    {
        if ($host->ips !== [] && array_all($host->ips, fn (IP $ip): bool => $ip->inNetworks(self::LOCAL_NETWORKS))) {
            return null;
        }

        $device = $host->interface->device ?? $host->device;

        return $device?->display ? $device : null;
    }

    /**
     * Where the page asks for the reverse DNS name after showing the host, the lookup can be slow
     */
    private function nameUrl(HostRecord $host, ?IP $searchedIp = null): ?string
    {
        $ips = collect($searchedIp instanceof IP ? [$searchedIp] : $host->ips)
            ->reject(fn (IP $ip): bool => $ip->inNetworks(self::LOCAL_NETWORKS))
            ->take(3)
            ->map(fn (IP $ip): string => $ip->compressed())
            ->values()
            ->all();

        return $ips ? URL::signedRoute('search.name', ['ips' => $ips]) : null;
    }

    /**
     * The host a search names: an IP, a MAC, or the IPs of a hostname
     */
    private function hostTarget(SearchTerm $term, Dns $dns): ?HostKey
    {
        if ($term->isExactIp()) {
            return new HostKey(ips: [$term->ip]);
        }

        if ($term->isFullMac()) {
            return new HostKey(macs: [$term->macHex]);
        }

        if ($term->isHostname()) {
            $hostname = rtrim($term->value, '.');
            $ips = [];
            foreach ($dns->getAddresses($hostname) as $address) {
                if ($ip = IP::parse($address, true)) {
                    $ips[$ip->compressed()] = $ip;
                }
            }

            return $ips ? new HostKey(ips: array_values($ips), hostname: $hostname) : null;
        }

        return null;
    }

    private function listResponse(HostSearchRequest $request): JsonResponse
    {
        $query = $request->listQuery();
        $sort = $request->sort();
        $direction = $request->direction();
        $results = $query->build($sort, $direction)
            ->paginate((int) ($request->validated('per_page') ?? HostSearchRequest::DEFAULT_PER_PAGE))
            ->withPath(route('search'))
            ->appends($request->except('page'));

        if ($results->total() == 0) {
            return $this->notFoundResponse($request, $request->terms()[0] ?? null);
        }

        $keys = [];
        foreach ($results->items() as $row) {
            $keys[] = $query->hostKey((array) $row);
        }

        return response()->json([
            'mode' => 'list',
            'total' => $results->total(),
            'sort' => $sort,
            'dir' => $direction,
            'summary' => $this->summary($request, $query, $results->total()),
            'html' => view('search.list', [
                'hosts' => new HostLookup($request->user())->find($keys),
                'results' => $results,
                'sort' => $sort,
                'direction' => $direction,
            ])->render(),
        ]);
    }

    private function summary(HostSearchRequest $request, HostListQuery $query, int $total): string
    {
        $terms = $request->terms();
        $network = count($terms) === 1 && $request->filters() === [] && $terms[0]->isNetwork ? $terms[0]->ip : null;
        if ($network instanceof IPv4) {
            $parts = [__('search.list.network_seen', ['count' => $total, 'size' => number_format($network->addressCount())])];
        } else {
            $parts = [$query->groupsByMac() ? trans_choice('search.macs_count', $total) : trans_choice('search.list.hosts', $total)];
        }

        if (count($terms) > 1 && ($notSeen = $query->notSeenCount($total)) > 0) {
            $parts[] = __('search.list.not_seen', ['count' => $notSeen]);
        }
        if ($request->termCount() > SearchTerm::MAX_TERMS) {
            $parts[] = __('search.list.terms_ignored', ['count' => SearchTerm::MAX_TERMS, 'total' => $request->termCount()]);
        }

        return implode(' · ', $parts);
    }

    /**
     * Nothing matched: say what was searched and offer the searches most likely to help
     *
     * @param  list<IP>  $resolved  what a searched hostname resolved to
     */
    private function notFoundResponse(HostSearchRequest $request, ?SearchTerm $term, ?HostSubnet $subnet = null, array $resolved = []): JsonResponse
    {
        $mac = $term?->isFullMac() ? Mac::parse((string) $term->macHex) : null;

        return response()->json([
            'mode' => 'not_found',
            'total' => 0,
            'html' => view('search.not-found', [
                'query' => $request->searchText(),
                'resolved' => $resolved,
                'hasFilters' => $request->filters() !== [],
                'subnet' => $subnet,
                'network' => $term?->ip instanceof IP ? $subnet?->network : null,
                'ouiPrefix' => $mac instanceof Mac ? implode(':', array_slice($mac->array(), 0, 3)) : null,
                'vendor' => $mac instanceof Mac && LibrenmsConfig::get('mac_oui.enabled') ? $mac->vendor() : null,
            ])->render(),
        ]);
    }
}
