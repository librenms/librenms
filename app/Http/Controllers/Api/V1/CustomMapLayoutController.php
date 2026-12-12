<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\MetaDocument;
use App\Models\CustomMap;
use App\Models\CustomMapEdge;
use App\Models\CustomMapNode;
use App\Models\Port;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A map's full node/edge layout, replaced as a whole.
 *
 * This is a singleton sub-resource rather than a JSON:API relationship: a
 * layout has no identity of its own, and the nodes and edges of a map are
 * always read and written together, not one at a time.
 */
class CustomMapLayoutController extends Controller
{
    public function show(Request $request, CustomMap $customMap): MetaDocument
    {
        $this->authorize('view', $customMap);

        return $this->renderLayout($customMap);
    }

    public function update(Request $request, CustomMap $customMap): MetaDocument
    {
        $this->authorize('update', $customMap);

        $data = $request->validate([
            'nodes' => ['present', 'array'],
            'nodes.*.id' => ['nullable', 'integer'],
            'nodes.*.tempId' => ['nullable', 'string'],
            'nodes.*.deviceId' => ['nullable', 'integer'],
            'nodes.*.linkedMapId' => ['nullable', 'integer'],
            'nodes.*.label' => ['required', 'string'],
            'nodes.*.shape' => ['required', 'string'],
            'nodes.*.icon' => ['nullable', 'string'],
            'nodes.*.image' => ['nullable', 'string'],
            'nodes.*.size' => ['required', 'integer'],
            'nodes.*.borderWidth' => ['required', 'integer'],
            'nodes.*.font' => ['required', 'array'],
            'nodes.*.font.face' => ['required', 'string'],
            'nodes.*.font.size' => ['required', 'integer'],
            'nodes.*.font.color' => ['required', 'string'],
            'nodes.*.color' => ['required', 'array'],
            'nodes.*.color.background' => ['nullable', 'string'],
            'nodes.*.color.border' => ['nullable', 'string'],
            'nodes.*.position' => ['required', 'array'],
            'nodes.*.position.x' => ['required', 'integer'],
            'nodes.*.position.y' => ['required', 'integer'],
            'edges' => ['present', 'array'],
            'edges.*.id' => ['nullable', 'integer'],
            'edges.*.sourceNodeId' => ['required'],
            'edges.*.targetNodeId' => ['required'],
            'edges.*.portId' => ['nullable', 'integer'],
            'edges.*.isReversed' => ['required', 'boolean'],
            'edges.*.showPercentage' => ['required', 'boolean'],
            'edges.*.showBandwidth' => ['required', 'boolean'],
            'edges.*.label' => ['nullable', 'string'],
            'edges.*.fixedWidth' => ['nullable', 'numeric'],
            'edges.*.style' => ['required', 'string'],
            'edges.*.font' => ['required', 'array'],
            'edges.*.font.face' => ['required', 'string'],
            'edges.*.font.size' => ['required', 'integer'],
            'edges.*.font.color' => ['required', 'string'],
            'edges.*.font.align' => ['required', 'string'],
            'edges.*.midpoint' => ['required', 'array'],
            'edges.*.midpoint.x' => ['required', 'integer'],
            'edges.*.midpoint.y' => ['required', 'integer'],
        ]);

        DB::transaction(function () use ($customMap, $data): void {
            $this->replaceLayout($customMap, $data['nodes'], $data['edges']);
        });

        return $this->renderLayout($customMap->fresh());
    }

    private function renderLayout(CustomMap $customMap): MetaDocument
    {
        $customMap->load('nodes', 'edges');

        return new MetaDocument([
            'nodes' => $customMap->nodes->map($this->nodeToArray(...))->values()->all(),
            'edges' => $customMap->edges->map($this->edgeToArray(...))->values()->all(),
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     */
    private function replaceLayout(CustomMap $customMap, array $nodes, array $edges): void
    {
        $customMap->load('nodes', 'edges');
        $existingNodes = $customMap->nodes->keyBy('custom_map_node_id');
        $existingEdges = $customMap->edges->keyBy('custom_map_edge_id');

        // a new node has no database id yet, so edges created in the same request
        // reference it by the client-supplied tempId instead
        $nodesByTempId = [];

        // only a node saved in this request may be referenced by an edge below, an
        // omitted node is about to be deleted and would otherwise cascade the edge with it
        $survivingNodeIds = [];

        foreach ($nodes as $node) {
            $dbNode = isset($node['id']) ? $existingNodes->pull($node['id']) : null;
            abort_if(isset($node['id']) && $dbNode === null, 404, 'Node ' . ($node['id'] ?? '') . ' not found.');
            $dbNode ??= (new CustomMapNode)->map()->associate($customMap);

            $dbNode->device_id = $node['deviceId'] ?? null;
            $dbNode->linked_custom_map_id = $this->authorizedLinkedMapId($node['linkedMapId'] ?? null);
            $dbNode->label = $node['label'];
            $dbNode->style = $node['shape'];
            $dbNode->icon = $node['icon'] ?? null;
            $dbNode->image = $node['image'] ?? '';
            $dbNode->size = $node['size'];
            $dbNode->border_width = $node['borderWidth'];
            $dbNode->text_face = $node['font']['face'];
            $dbNode->text_size = $node['font']['size'];
            $dbNode->text_colour = $node['font']['color'];
            $dbNode->colour_bg = $node['color']['background'] ?? null;
            $dbNode->colour_bdr = $node['color']['border'] ?? null;
            $dbNode->x_pos = $node['position']['x'];
            $dbNode->y_pos = $node['position']['y'];
            $dbNode->save();

            $survivingNodeIds[] = $dbNode->custom_map_node_id;
            if (isset($node['tempId'])) {
                $nodesByTempId[$node['tempId']] = $dbNode;
            }
        }

        foreach ($edges as $edge) {
            $dbEdge = isset($edge['id']) ? $existingEdges->pull($edge['id']) : null;
            abort_if(isset($edge['id']) && $dbEdge === null, 404, 'Edge ' . ($edge['id'] ?? '') . ' not found.');
            $dbEdge ??= (new CustomMapEdge)->map()->associate($customMap);

            $dbEdge->custom_map_node1_id = $this->resolveNodeId($edge['sourceNodeId'], $nodesByTempId, $survivingNodeIds);
            $dbEdge->custom_map_node2_id = $this->resolveNodeId($edge['targetNodeId'], $nodesByTempId, $survivingNodeIds);
            $dbEdge->port_id = $this->authorizedPortId($edge['portId'] ?? null);
            $dbEdge->reverse = $edge['isReversed'];
            $dbEdge->showpct = $edge['showPercentage'];
            $dbEdge->showbps = $edge['showBandwidth'];
            $dbEdge->label = $edge['label'] ?? '';
            $dbEdge->fixed_width = $edge['fixedWidth'] ?? null;
            $dbEdge->style = $edge['style'];
            $dbEdge->text_face = $edge['font']['face'];
            $dbEdge->text_size = $edge['font']['size'];
            $dbEdge->text_colour = $edge['font']['color'];
            $dbEdge->text_align = $edge['font']['align'];
            $dbEdge->mid_x = $edge['midpoint']['x'];
            $dbEdge->mid_y = $edge['midpoint']['y'];
            $dbEdge->save();
        }

        foreach ($existingEdges as $removed) {
            $removed->delete();
        }

        // deleted last: an edge still pointing at one of these would otherwise
        // cascade-delete with it before the edge update above could rewire it
        foreach ($existingNodes as $removed) {
            $removed->delete();
        }
    }

    /**
     * @param  array<string, CustomMapNode>  $nodesByTempId
     * @param  array<int, int>  $survivingNodeIds  ids of the nodes saved in this same request
     */
    private function resolveNodeId(mixed $reference, array $nodesByTempId, array $survivingNodeIds): int
    {
        if (is_int($reference) || (is_string($reference) && ctype_digit($reference))) {
            $id = (int) $reference;
            abort_if(! in_array($id, $survivingNodeIds, true), 422, "Unknown node reference: $reference");

            return $id;
        }

        $node = $nodesByTempId[$reference] ?? null;
        abort_if($node === null, 422, "Unknown node reference: $reference");

        return $node->custom_map_node_id;
    }

    /**
     * A linked map may only be set if the user can view it, so a map doesn't
     * expose the name of one its nodes links to that the user can't otherwise see.
     */
    private function authorizedLinkedMapId(?int $linkedMapId): ?int
    {
        if ($linkedMapId === null) {
            return null;
        }

        $linkedMap = CustomMap::find($linkedMapId);
        abort_if($linkedMap === null, 404, "Linked map $linkedMapId not found.");
        $this->authorize('view', $linkedMap);

        return $linkedMapId;
    }

    /**
     * A port may only be set if the user can view it, for the same reason as a linked map.
     */
    private function authorizedPortId(?int $portId): ?int
    {
        if ($portId === null) {
            return null;
        }

        $port = Port::find($portId);
        abort_if($port === null, 404, "Port $portId not found.");
        $this->authorize('view', $port);

        return $portId;
    }

    /**
     * @return array<string, mixed>
     */
    private function nodeToArray(CustomMapNode $node): array
    {
        return [
            'id' => $node->custom_map_node_id,
            'deviceId' => $node->device_id,
            'linkedMapId' => $node->linked_custom_map_id,
            'label' => $node->label,
            'shape' => $node->style,
            'icon' => $node->icon,
            'image' => $node->image,
            'size' => $node->size,
            'borderWidth' => $node->border_width,
            'font' => [
                'face' => $node->text_face,
                'size' => $node->text_size,
                'color' => $node->text_colour,
            ],
            'color' => [
                'background' => $node->colour_bg,
                'border' => $node->colour_bdr,
            ],
            'position' => ['x' => $node->x_pos, 'y' => $node->y_pos],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function edgeToArray(CustomMapEdge $edge): array
    {
        return [
            'id' => $edge->custom_map_edge_id,
            'sourceNodeId' => $edge->custom_map_node1_id,
            'targetNodeId' => $edge->custom_map_node2_id,
            'portId' => $edge->port_id,
            'isReversed' => (bool) $edge->reverse,
            'showPercentage' => (bool) $edge->showpct,
            'showBandwidth' => (bool) $edge->showbps,
            'label' => $edge->label,
            'fixedWidth' => $edge->fixed_width,
            'style' => $edge->style,
            'font' => [
                'face' => $edge->text_face,
                'size' => $edge->text_size,
                'color' => $edge->text_colour,
                'align' => $edge->text_align,
            ],
            'midpoint' => ['x' => $edge->mid_x, 'y' => $edge->mid_y],
        ];
    }
}
