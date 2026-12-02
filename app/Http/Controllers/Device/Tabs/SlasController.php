<?php

/**
 * SlasController.php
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

use App\Facades\Rrd;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Sla;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use LibreNMS\Exceptions\RrdException;
use LibreNMS\Interfaces\UI\DeviceTab;
use LibreNMS\RRD\RrdNaming;

class SlasController extends Controller implements DeviceTab
{
    /**
     * Extra graphs, by graph type => title, for (Cisco) SLA types that have more than the round trip time.
     * Juniper RPM probes use JUNOS_GRAPHS instead, as far as their data is stored.
     */
    private const array TYPE_GRAPHS = [
        'icmpAppl' => ['device_sla_icmpAppl' => 'Packet Loss'],
        'icmpjitter' => [
            'device_sla_icmpjitter_latency' => 'Average Latency One Way',
            'device_sla_icmpjitter_jitter' => 'Average Jitter',
            'device_sla_icmpjitter_oos' => 'Packet Out of Sequence',
            'device_sla_icmpjitter_lost' => 'Lost Packets (Loss, Skipped, Late Arrival)',
            'device_sla_icmpjitter_iajitter' => 'Inter-Arrival Jitter (RFC 1889)',
        ],
        'jitter' => [
            'device_sla_jitter-latency' => 'Average Latency One Way',
            'device_sla_jitter' => 'Average Jitter',
            'device_sla_jitter-loss-percent' => 'Packet Loss (Percent)',
            'device_sla_jitter-loss' => 'Packet Loss (Count)',
            'device_sla_jitter-lost' => 'Lost Packets (Out Of Sequence, Tail Drop, Late Arrival)',
            'device_sla_jitter-mos' => 'Mean Opinion Score',
            'device_sla_jitter-icpif' => 'Impairment / Calculated Planning Impairment Factor',
        ],
    ];

    /**
     * Juniper RPM graphs, by graph type => [title, metric type], the type of the probe when null.
     * The jitter of every probe type is stored apart from the other values.
     */
    private const array JUNOS_GRAPHS = [
        'device_sla_loss' => ['Packet Loss', null],
        'device_sla_spread' => ['RTT Spread', null],
        'device_sla_jitter_rtt' => ['Jitter', 'jitter'],
    ];

    public function visible(Device $device): bool
    {
        return $device->slas()->exists();
    }

    public function slug(): string
    {
        return 'slas';
    }

    public function icon(): string
    {
        return 'fa-flag';
    }

    public function name(): string
    {
        return __('SLAs');
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Device $device, Request $request): array
    {
        return [];
    }

    public function index(Device $device, Request $request): View|RedirectResponse
    {
        $this->authorize('view', $device);

        $request->validate([
            'id' => 'nullable|integer',
            'view' => 'nullable|string',
            'opstatus' => 'nullable|in:all,up,down',
        ]);

        // legacy /slas/id=X urls
        if ($request->filled('id')) {
            return redirect()->route('device.slas.show', ['device' => $device->device_id, 'sla' => $request->integer('id')], 301);
        }

        $slas = $device->slas()->where('deleted', 0)->orderBy('sla_nr')->get();
        $slas->each(fn (Sla $sla): Sla => $sla->setRelation('device', $device));
        $types = $slas->pluck('rtt_type')->unique()->mapWithKeys(fn ($type): array => [$type => $this->typeName($type)])->sort()->all();
        $type = $request->string('view')->value() ?: 'all';
        $status = $request->string('opstatus')->value() ?: 'all';

        return view('device.tabs.slas', [
            'device' => $device,
            'slas' => $slas
                ->when($type !== 'all', fn ($slas) => $slas->where('rtt_type', $type))
                ->when($status === 'up', fn ($slas) => $slas->where('opstatus', 0))
                ->when($status === 'down', fn ($slas) => $slas->where('opstatus', '!=', 0)),
            'type' => $type,
            'types' => collect(['all' => __('All')] + $types)
                ->map(fn ($text, $option): array => ['text' => $text, 'link' => $this->link($device, $option, $status)])->all(),
            'status' => $status,
            'statuses' => collect(['all' => __('All'), 'up' => __('Up'), 'down' => __('Down')])
                ->map(fn ($text, $option): array => ['text' => $text, 'link' => $this->link($device, $type, $option)])->all(),
            'titles' => $slas->mapWithKeys(fn (Sla $sla): array => [$sla->sla_id => $this->title($sla)]),
            'hasDetails' => $slas->mapWithKeys(fn (Sla $sla): array => [$sla->sla_id => $this->hasDetails($device, $sla)]),
        ]);
    }

    public function show(Device $device, Sla $sla): View
    {
        $this->authorize('view', $device);

        abort_if((bool) $sla->deleted, 404);
        $sla->setRelation('device', $device);

        return view('device.tabs.sla', [
            'device' => $device,
            'sla' => $sla,
            'title' => $this->title($sla),
            'graphs' => ['device_sla' => __('Round Trip Time')] + $this->graphsFor($device, $sla),
        ]);
    }

    /**
     * The extra graphs of an SLA, by graph type => title. Juniper RPM probes only have the graphs there is data for.
     *
     * @return array<string, string>
     */
    private function graphsFor(Device $device, Sla $sla): array
    {
        if ($device->os !== 'junos') {
            return self::TYPE_GRAPHS[$sla->rtt_type] ?? [];
        }

        $graphs = [];
        foreach (self::JUNOS_GRAPHS as $graph => [$title, $metric]) {
            if ($this->rrdExists($sla, $metric)) {
                $graphs[$graph] = $title; // translated by the view, like TYPE_GRAPHS
            }
        }

        return $graphs;
    }

    /**
     * Whether an SLA has a detail page, checks only as many files as needed to tell
     */
    private function hasDetails(Device $device, Sla $sla): bool
    {
        if ($device->os !== 'junos') {
            return isset(self::TYPE_GRAPHS[$sla->rtt_type]);
        }

        foreach (self::JUNOS_GRAPHS as [, $metric]) {
            if ($this->rrdExists($sla, $metric)) {
                return true;
            }
        }

        return false;
    }

    private function rrdExists(Sla $sla, ?string $metric): bool
    {
        try {
            return Rrd::checkRrdExists(RrdNaming::metricName($sla->metricIdentity($metric ?? $sla->rtt_type)));
        } catch (RrdException) {
            return false;
        }
    }

    private function title(Sla $sla): string
    {
        return 'SLA #' . $sla->sla_nr . ' - ' . $this->typeName($sla->rtt_type)
            . ($sla->tag ? ': ' . $sla->tag : '')
            . ($sla->owner ? ' (' . __('Owner') . ': ' . $sla->owner . ')' : '');
    }

    private function typeName(string $type): string
    {
        $key = "modules.slas.types.$type";
        $translation = __($key);

        return $translation === $key ? ucfirst($type) : $translation;
    }

    private function link(Device $device, string $type, string $status): string
    {
        return route('device.slas', [
            'device' => $device->device_id,
            'view' => $type === 'all' ? null : $type,
            'opstatus' => $status === 'all' ? null : $status,
        ]);
    }
}
