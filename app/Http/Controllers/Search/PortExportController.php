<?php

/**
 * PortExportController.php
 *
 * Export the ports with a description matching the network search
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
use App\Http\Requests\HostSearchRequest;
use App\Models\Port;
use App\Models\UserPref;
use Illuminate\Database\Eloquent\Builder;
use LibreNMS\Util\Mac;
use LibreNMS\Util\StringHelpers;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortExportController extends Controller
{
    private const int CHUNK_SIZE = 100;

    /** A trunk can have thousands, the MACs on port column shows when there are more than are listed */
    private const int MACS_PER_PORT = 100;

    public function __invoke(HostSearchRequest $request): StreamedResponse
    {
        $this->authorize('viewAny', Port::class);

        $validated = $request->validated();
        // decide which ports to export once, polling can change what matches while the file is written
        $portIds = $request->portQuery()->build()
            ?->when(($validated['export'] ?? 'all') === 'page', fn (Builder $query) => $query->forPage((int) ($validated['page'] ?? 1), (int) ($validated['perPage'] ?? HostSearchRequest::DEFAULT_PER_PAGE)))
            ->pluck('ports.port_id') ?? collect();
        $lookup = new PortHostLookup($request->user());
        $macFormat = (string) (UserPref::getPref($request->user(), 'network_search_mac_format') ?? 'colon');

        return response()->streamDownload(function () use ($portIds, $lookup, $macFormat): void {
            $output = fopen('php://output', 'w');
            fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));
            fputcsv($output, $this->headers(), ',', '"', '');

            foreach ($portIds->chunk(self::CHUNK_SIZE) as $chunk) {
                $ports = Port::with('device')->findMany($chunk)->keyBy('port_id');
                $hosts = $lookup->find($chunk, self::MACS_PER_PORT);
                foreach ($chunk as $portId) {
                    $port = $ports->get($portId);
                    if ($port === null) {
                        continue;
                    }

                    foreach ($this->rows($port, $hosts[$port->port_id] ?? ['total' => 0, 'hosts' => []], $macFormat) as $row) {
                        fputcsv($output, array_map(StringHelpers::neutralizeCsvFormula(...), $row), ',', '"', '');
                    }
                }
            }

            fclose($output);
        }, 'network-search-ports-' . date('Y-m-d-His') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        return array_map(fn (string $key): string => __("search.$key"), [
            'port_list.device', 'port_list.port', 'port_list.description', 'port_list.host', 'port_list.mac', 'port_list.vendor', 'export.macs_on_port', 'port_list.status',
        ]);
    }

    /**
     * One row for each MAC on the port, or a single row when nothing was seen on it
     *
     * @param  array{total: int, hosts: list<array{mac: string, ips: list<string>}>}  $seen
     * @return list<list<int|string|null>>
     */
    private function rows(Port $port, array $seen, string $macFormat): array
    {
        return array_map(fn (?array $host): array => [
            $port->device?->display,
            $port->getLabel(),
            $port->getDescription(),
            implode(' ', $host['ips'] ?? []),
            $host ? HostExportController::formatMac($host['mac'], $macFormat) : '',
            $host && LibrenmsConfig::get('mac_oui.enabled') ? Mac::parse($host['mac'])->vendor() : '',
            $seen['total'],
            PortDescriptionQuery::status($port),
        ], $seen['hosts'] ?: [null]);
    }
}
