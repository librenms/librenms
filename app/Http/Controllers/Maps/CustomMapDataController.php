<?php

/**
 * CustomMapController.php
 *
 * Controller for custom maps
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
 * @copyright  2023 Steven Wilton
 * @author     Steven Wilton <swilton@fluentit.com.au>
 */

namespace App\Http\Controllers\Maps;

use App\Facades\LibrenmsConfig;
use App\Http\Controllers\Controller;
use App\Models\CustomMap;
use App\Models\CustomMapEdge;
use App\Models\CustomMapNode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\IfOperStatus;
use LibreNMS\Util\Number;

class CustomMapDataController extends Controller
{
    public function get(Request $request, CustomMap $map): JsonResponse
    {
        $this->authorize('view', $map);

        // eager load relationships
        $map->load(['nodes.device', 'nodes.device.location', 'nodes.linked_map']);

        $edges = [];
        $nodes = [];

        if ($map->legend_colours) {
            $sorted_colours = $map->legend_colours;
            ksort($sorted_colours, SORT_NUMERIC);
        }
        foreach ($map->edges as $edge) {
            $edgeid = $edge->custom_map_edge_id;
            $edges[$edgeid] = [
                'custom_map_edge_id' => $edge->custom_map_edge_id,
                'custom_map_node1_id' => $edge->custom_map_node1_id,
                'custom_map_node2_id' => $edge->custom_map_node2_id,
                'port_id' => $edge->port_id,
                'reverse' => $edge->reverse,
                'style' => $edge->style,
                'showpct' => $edge->showpct,
                'showbps' => $edge->showbps,
                'label' => $edge->label,
                'fixed_width' => $edge->fixed_width,
                'text_face' => $edge->text_face,
                'text_size' => $edge->text_size,
                'text_colour' => $edge->text_colour,
                'text_align' => $edge->text_align,
                'mid_x' => $edge->mid_x,
                'mid_y' => $edge->mid_y,
                'waypoints' => $edge->waypoints,
                'arrow_type' => $edge->arrow_type,
                'arrow_scale' => $edge->arrow_scale,
            ];
            if ($edge->port) {
                $edges[$edgeid]['device_id'] = $edge->port->device_id;
                $device = $edge->port->device;
                $edges[$edgeid]['port_name'] = $device->display . ' - ' . $edge->port->getLabel();

                // Get speed to and from
                if ($edge->reverse) {
                    [$speedto, $speedfrom] = $edge->port->getSpeeds();
                } else {
                    [$speedfrom, $speedto] = $edge->port->getSpeeds();
                }

                // Get the to/from rates
                if ($edge->reverse) {
                    $ratefrom = $edge->port->ifInOctets_rate * 8;
                    $rateto = $edge->port->ifOutOctets_rate * 8;
                } else {
                    $ratefrom = $edge->port->ifOutOctets_rate * 8;
                    $rateto = $edge->port->ifInOctets_rate * 8;
                }

                if ($speedto == 0) {
                    $edges[$edgeid]['port_topct'] = -1.0;
                    $edges[$edgeid]['port_frompct'] = -1.0;
                } else {
                    $edges[$edgeid]['port_topct'] = $rateto / $speedto * 100.0;
                    $edges[$edgeid]['port_frompct'] = $ratefrom / $speedfrom * 100.0;
                }
                if (! $edge->port->device->status) {
                    if ($map->legend_colours) {
                        $edges[$edgeid]['colour_to'] = $map->legend_colours['-2'];
                        $edges[$edgeid]['colour_from'] = $map->legend_colours['-2'];
                    } else {
                        $edges[$edgeid]['colour_to'] = 'darkred';
                        $edges[$edgeid]['colour_from'] = 'darkred';
                    }
                } elseif ($edge->port->ifOperStatus != IfOperStatus::Up) {
                    // If the port is not online, show the same as device down
                    $edges[$edgeid]['colour_to'] = $map->legend_colours['-2'] ?? '#8b0000';
                    $edges[$edgeid]['colour_from'] = $map->legend_colours['-2'] ?? '#8b0000';
                } else {
                    if ($map->legend_colours) {
                        $edges[$edgeid]['colour_to'] = $this->fixedColour($sorted_colours, $edges[$edgeid]['port_topct']);
                        $edges[$edgeid]['colour_from'] = $this->fixedColour($sorted_colours, $edges[$edgeid]['port_frompct']);
                    } else {
                        $edges[$edgeid]['colour_to'] = $this->speedColour($edges[$edgeid]['port_topct']);
                        $edges[$edgeid]['colour_from'] = $this->speedColour($edges[$edgeid]['port_frompct']);
                    }
                }
                $edges[$edgeid]['port_topct'] = round($edges[$edgeid]['port_topct'], 2);
                $edges[$edgeid]['port_frompct'] = round($edges[$edgeid]['port_frompct'], 2);
                $edges[$edgeid]['port_tobps'] = $this->rateString($rateto);
                $edges[$edgeid]['port_frombps'] = $this->rateString($ratefrom);
                $edges[$edgeid]['width_to'] = $this->speedWidth($speedto);
                $edges[$edgeid]['width_from'] = $this->speedWidth($speedfrom);
            }
        }

        /** @var CustomMapNode $node */
        foreach ($map->nodes as $node) {
            $nodeid = $node->custom_map_node_id;
            $nodes[$nodeid] = [
                'custom_map_node_id' => $node->custom_map_node_id,
                'device_id' => $node->device_id,
                'linked_map_id' => $node->linked_custom_map_id,
                'linked_map_name' => $node->linked_map ? $node->linked_map->name : null,
                'label' => $node->label,
                'style' => $node->style,
                'icon' => $node->icon,
                'image' => $node->image,
                'nodeimage' => $node->nodeimage ? $node->nodeimage->custom_map_node_image_id : null,
                'size' => $node->size,
                'border_width' => $node->border_width,
                'text_face' => $node->text_face,
                'text_size' => $node->text_size,
                'text_colour' => $node->text_colour,
                'colour_bg' => $node->colour_bg,
                'colour_bdr' => $node->colour_bdr,
                'colour_bg_view' => $node->colour_bg,
                'colour_bdr_view' => $node->colour_bdr,
                'x_pos' => $node->x_pos,
                'y_pos' => $node->y_pos,
            ];

            // set status for linked map
            if ($node->linkedMapIsDown()) {
                $this->setNodeDownStyle($nodes[$nodeid], $request);
            }

            // set up linked device and status
            if ($node->device) {
                $warning_time = LibrenmsConfig::get('uptime_warning', 86400);

                $nodes[$nodeid]['device_name'] = $node->device->hostname . '(' . $node->device->sysName . ')';
                $nodes[$nodeid]['device_image'] = $node->device->icon;

                if ($node->device->disabled) {
                    $this->setNodeDisabledStyle($nodes[$nodeid]);
                } elseif (! $node->device->status) {
                    $this->setNodeDownStyle($nodes[$nodeid], $request);
                } elseif ($node->device->uptime < $warning_time && $node->device->uptime != 0) {
                    $this->setNodeWarningStyle($nodes[$nodeid], $request);
                }
            }
        }

        return response()->json(['nodes' => $nodes, 'edges' => $edges]);
    }

    public function save(Request $request, CustomMap $map): JsonResponse
    {
        $this->authorize('update', $map);

        $data = $this->validate($request, [
            'newnodeconf' => 'array',
            'newedgeconf' => 'array',
            'nodes' => 'array',
            'edges' => 'array',
            'legend_x' => 'integer',
            'legend_y' => 'integer',
            'legend_steps' => 'integer',
            'legend_font_size' => 'integer',
            'legend_hide_invalid' => 'boolean',
            'legend_hide_overspeed' => 'boolean',
            'legend_colours' => 'nullable|array',
            'edges.*' => 'array',
            'edges.*.from' => ['required', 'regex:/^(new)?\d+$/'],
            'edges.*.to' => ['required', 'regex:/^(new)?\d+$/'],
            'edges.*.port_id' => 'nullable|integer',
            'edges.*.reverse' => 'nullable|boolean',
            'edges.*.showpct' => 'nullable|boolean',
            'edges.*.showbps' => 'nullable|boolean',
            'edges.*.label' => 'nullable|string|max:255',
            'edges.*.fixed_width' => 'nullable|numeric|between:0,99.9',
            'edges.*.style' => 'required|string|max:50',
            'edges.*.text_face' => 'required|string|max:50',
            'edges.*.text_size' => 'required|integer|min:1',
            'edges.*.text_colour' => 'required|string|max:10',
            'edges.*.text_align' => 'nullable|in:horizontal,top,middle,bottom',
            'edges.*.mid_x' => 'required|numeric|between:-2147483648,2147483647',
            'edges.*.mid_y' => 'required|numeric|between:-2147483648,2147483647',
            'edges.*.waypoints' => 'nullable|array',
            'edges.*.waypoints.from' => 'nullable|array|max:25',
            'edges.*.waypoints.to' => 'nullable|array|max:25',
            'edges.*.waypoints.*.*' => 'array|size:2',
            'edges.*.waypoints.*.*.*' => 'numeric',
            'edges.*.arrow_type' => 'nullable|in:none,arrow,bar,circle,vee',
            'edges.*.arrow_scale' => 'nullable|numeric|between:0.1,10',
        ]);

        $map->load(['nodes', 'edges']);

        DB::transaction(function () use ($map, $data): void {
            $map->legend_x = $data['legend_x'];
            $map->legend_y = $data['legend_y'];
            $map->legend_steps = $data['legend_steps'];
            $map->legend_font_size = $data['legend_font_size'];
            $map->legend_hide_invalid = $data['legend_hide_invalid'];
            $map->legend_hide_overspeed = $data['legend_hide_overspeed'];
            $map->legend_colours = $data['legend_colours'];

            $map->save();

            $dbnodes = $map->nodes->keyBy('custom_map_node_id')->all();
            $dbedges = $map->edges->keyBy('custom_map_edge_id')->all();

            $nodesProcessed = [];
            $edgesProcessed = [];

            $newNodes = [];

            $map->newnodeconfig = $data['newnodeconf'];
            $map->newedgeconfig = $data['newedgeconf'];
            $map->save();

            foreach ($data['nodes'] as $nodeid => $node) {
                if (str_starts_with($nodeid, 'new')) {
                    $dbnode = new CustomMapNode;
                    $dbnode->map()->associate($map);
                } else {
                    $dbnode = $dbnodes[$nodeid];
                    if (! $dbnode) {
                        Log::error('Could not find existing node for node id ' . $nodeid);
                        abort(404);
                    }
                }
                $dbnode->device_id = $node['device_id'];
                $dbnode->linked_custom_map_id = $node['linked_map_id'];
                $dbnode->label = $node['label'];
                $dbnode->style = $node['shape'];
                $dbnode->icon = $node['icon'];
                $dbnode->image = $node['image']['unselected'] ?? '';
                $dbnode->node_image_id = $node['nodeimage'] ?? null;
                $dbnode->size = $node['size'];
                $dbnode->text_face = $node['font']['face'];
                $dbnode->text_size = $node['font']['size'];
                $dbnode->text_colour = $node['font']['color'];
                $dbnode->colour_bg = $node['color']['background'] ?? null;
                $dbnode->colour_bdr = $node['color']['border'] ?? null;
                $dbnode->border_width = $node['borderWidth'];
                $dbnode->x_pos = intval($node['x']);
                $dbnode->y_pos = intval($node['y']);

                $dbnode->save();
                $nodesProcessed[$dbnode->custom_map_node_id] = true;
                $newNodes[$nodeid] = $dbnode;
            }
            foreach ($data['edges'] as $edgeid => $edge) {
                if (str_starts_with($edgeid, 'new')) {
                    $dbedge = new CustomMapEdge;
                    $dbedge->map()->associate($map);
                } else {
                    $dbedge = $dbedges[$edgeid];
                    if (! $dbedge) {
                        Log::error('Could not find existing edge for edge id ' . $edgeid);
                        abort(404);
                    }
                }
                $dbedge->custom_map_node1_id = str_starts_with((string) $edge['from'], 'new') ? $newNodes[$edge['from']]->custom_map_node_id : $edge['from'];
                $dbedge->custom_map_node2_id = str_starts_with((string) $edge['to'], 'new') ? $newNodes[$edge['to']]->custom_map_node_id : $edge['to'];
                $dbedge->port_id = ($edge['port_id'] ?? null) ?: null;
                $dbedge->reverse = filter_var($edge['reverse'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $dbedge->showpct = filter_var($edge['showpct'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $dbedge->showbps = filter_var($edge['showbps'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $dbedge->label = ($edge['label'] ?? null) ?: '';
                $dbedge->fixed_width = $edge['fixed_width'] ?? null;
                $dbedge->style = $edge['style'];
                $dbedge->text_face = $edge['text_face'];
                $dbedge->text_size = $edge['text_size'];
                $dbedge->text_colour = $edge['text_colour'];
                $dbedge->text_align = $edge['text_align'] ?? 'horizontal';
                $dbedge->mid_x = intval($edge['mid_x']);
                $dbedge->mid_y = intval($edge['mid_y']);
                $dbedge->waypoints = $this->normaliseWaypoints($edge['waypoints'] ?? null);
                $dbedge->arrow_type = $edge['arrow_type'] ?? 'arrow';
                $dbedge->arrow_scale = $edge['arrow_scale'] ?? 0.6;

                $dbedge->save();
                $edgesProcessed[$dbedge->custom_map_edge_id] = true;
            }
            foreach ($map->edges as $edge) {
                if (! array_key_exists($edge->custom_map_edge_id, $edgesProcessed)) {
                    $edge->delete();
                }
            }
            foreach ($map->nodes as $node) {
                if (! array_key_exists($node->custom_map_node_id, $nodesProcessed)) {
                    $node->delete();
                }
            }
        });

        return response()->json(['id' => $map->custom_map_id]);
    }

    /**
     * Normalise the waypoints for an edge into integer [x, y] pairs keyed by half (from/to).
     * Returns null when there are no waypoints so the column stays empty for simple edges.
     *
     * @param  mixed  $waypoints
     * @return array{from: array<int, array{0: int, 1: int}>, to: array<int, array{0: int, 1: int}>}|null
     */
    private function normaliseWaypoints($waypoints): ?array
    {
        if (! is_array($waypoints)) {
            return null;
        }

        $result = [];
        foreach (['from', 'to'] as $half) {
            if (empty($waypoints[$half]) || ! is_array($waypoints[$half])) {
                continue;
            }

            foreach ($waypoints[$half] as $point) {
                if (is_array($point) && array_key_exists(0, $point) && array_key_exists(1, $point)) {
                    $result[$half][] = [intval($point[0]), intval($point[1])];
                }
            }
        }

        return empty($result) ? null : $result;
    }

    private function rateString(int $rate): string
    {
        return Number::formatSi($rate, 2, 3, 'bps');
    }

    private function fixedColour(array $colours, float $pct): string
    {
        $last_colour = 'black';
        foreach ($colours as $colour_pct => $colour) {
            if ($colour_pct > $pct) {
                break;
            }
            $last_colour = $colour;
        }

        return $last_colour;
    }

    private function speedColour(float $pct): string
    {
        // For the maths below, the 5.1 is worked out as 255 / 50
        // (255 being the max colour value and 50 is the max of the $pct calculation)
        if ($pct <= 0) {
            // Black if we can't determine the percentage or link speed strictly 0
            return '#000000';
        }
        if ($pct < 50) {
            // 100% green and slowly increase the red until we get to yellow
            return sprintf('#%02XFF00', (int) (5.1 * $pct));
        }
        if ($pct < 100) {
            // 100% red and slowly remove green to go from yellow to red
            return sprintf('#FF%02X00', (int) (5.1 * (100.0 - $pct)));
        }
        if ($pct < 150) {
            // 100% red and slowly increase blue to go purple
            return sprintf('#FF00%02X', (int) (5.1 * ($pct - 100.0)));
        }

        // Default to purple for links over 150%
        return '#FF00FF';
    }

    private function speedWidth(int $speed): float
    {
        if ($speed < 1000000) {
            return 1.0;
        }

        return (strlen((string) $speed) - 5) / 2.0;
    }

    /**
     * @param  array<string, mixed>  $node_data_array
     */
    protected function setNodeDisabledStyle(array &$node_data_array): void
    {
        $node_data_array['colour_bg_view'] = LibrenmsConfig::get('network_map_legend.di.border');
        $node_data_array['colour_bdr_view'] = LibrenmsConfig::get('network_map_legend.di.node');
    }

    /**
     * @param  array<string, mixed>  $node_data_array
     */
    protected function setNodeWarningStyle(array &$node_data_array, Request $request): void
    {
        $node_data_array['colour_bg_view'] = LibrenmsConfig::get('network_map_legend.wn.node');
        $node_data_array['colour_bdr_view'] = LibrenmsConfig::get('network_map_legend.wn.border');
        // Change the text colour as long as we have not been requested by the editor
        if ($request->headers->get('referer') && ! str_ends_with(parse_url($request->headers->get('referer'), PHP_URL_PATH), '/edit')) {
            $node_data_array['text_colour'] = 'darkorange';
        }
    }

    /**
     * @param  array<string, mixed>  $node_data_array
     */
    protected function setNodeDownStyle(array &$node_data_array, Request $request): void
    {
        $node_data_array['colour_bg_view'] = LibrenmsConfig::get('network_map_legend.dn.node');
        $node_data_array['colour_bdr_view'] = LibrenmsConfig::get('network_map_legend.dn.border');
        // Change the text colour as long as we have not been requested by the editor
        if ($request->headers->get('referer') && ! str_ends_with(parse_url($request->headers->get('referer'), PHP_URL_PATH), '/edit')) {
            $node_data_array['text_colour'] = 'darkred';
        }
    }

    /**
     * @param  array<string, mixed>  $node_data_array
     */
    protected function setNodeUpStyle(array &$node_data_array, CustomMapNode $node): void
    {
        $node_data_array['colour_bg_view'] = $node->colour_bg;
        $node_data_array['colour_bdr_view'] = $node->colour_bdr;
    }
}
