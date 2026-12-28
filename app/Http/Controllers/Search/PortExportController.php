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
use LibreNMS\Util\Mac;
use LibreNMS\Util\StringHelpers;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortExportController extends Controller
{
    private const int CHUNK_SIZE = 100;

    public function __invoke(HostSearchRequest $request): StreamedResponse
    {
        $this->authorize('viewAny', Port::class);

        $validated = $request->validated();
        $query = $request->portQuery()->build();
        $lookup = new PortHostLookup($request->user());
        $macFormat = (string) (UserPref::getPref($request->user(), 'network_search_mac_format') ?? 'colon');

        return response()->streamDownload(function () use ($query, $lookup, $macFormat, $validated): void {
            $output = fopen('php://output', 'w');
            fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));
            fputcsv($output, array_map(fn (string $key): string => __("search.port_list.$key"), ['device', 'port', 'description', 'host', 'mac', 'vendor', 'status']), ',', '"', '\\');

            $ports = ($validated['export'] ?? 'all') === 'page'
                ? $query?->forPage((int) ($validated['page'] ?? 1), (int) ($validated['perPage'] ?? HostSearchRequest::DEFAULT_PER_PAGE))->get()
                : $query?->lazy(self::CHUNK_SIZE);

            foreach ($ports?->chunk(self::CHUNK_SIZE) ?? [] as $chunk) {
                $hosts = $lookup->find($chunk->pluck('port_id')->collect());
                foreach ($chunk as $port) {
                    foreach ($this->rows($port, $hosts[$port->port_id]['hosts'] ?? [], $macFormat) as $row) {
                        fputcsv($output, array_map(StringHelpers::neutralizeCsvFormula(...), $row), ',', '"', '\\');
                    }
                }
            }

            fclose($output);
        }, 'network-search-ports-' . date('Y-m-d-His') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * One row for each MAC on the port, or a single row when nothing was seen on it
     *
     * @param  list<array{mac: string, ips: list<string>}>  $hosts
     * @return list<list<string|null>>
     */
    private function rows(Port $port, array $hosts, string $macFormat): array
    {
        return array_map(fn (?array $host): array => [
            $port->device?->display,
            $port->getLabel(),
            $port->getDescription(),
            implode(' ', $host['ips'] ?? []),
            $host ? HostExportController::formatMac($host['mac'], $macFormat) : '',
            $host && LibrenmsConfig::get('mac_oui.enabled') ? Mac::parse($host['mac'])->vendor() : '',
            PortDescriptionQuery::status($port),
        ], $hosts ?: [null]);
    }
}
