@extends('layouts.librenmsv1')

@section('title', __('map.custom.title.edit'))

@section('content')

@include('map.custom-background-modal')
@include('map.custom-node-modal')
@include('map.custom-edit-help-modal')
@include('map.custom-edge-modal')
@include('map.custom-map-modal')
@include('map.custom-legend-modal')
@include('map.custom-map-list-modal')

<div id="custom-map-context-menu"
     class="tw:hidden tw:fixed tw:z-50 tw:min-w-48 tw:bg-white tw:dark:bg-dark-gray-400 tw:text-slate-800 tw:dark:text-dark-white-100 tw:border tw:border-gray-200 tw:dark:border-dark-gray-100 tw:rounded-lg tw:shadow-xl tw:py-1 tw:text-sm
">
  <div id="context-menu-header" class="tw:px-3 tw:py-1.5 tw:font-bold tw:border-b tw:border-gray-100 tw:dark:border-dark-gray-300 tw:text-xs tw:text-slate-500 tw:dark:text-dark-white-300 tw:truncate"></div>
  <div id="context-menu-items" class="tw:flex tw:flex-col"></div>
</div>

<div class="container-fluid">
  <div class="row" id="control-row">
    <div class="col-md-5">
      <button type=button value="mapedit" id="map-editButton" class="btn btn-primary" onclick="editMapSettings()">{{ __('map.custom.edit.map.edit') }}</button>
      <button type=button value="mapbg" id="map-bgButton" class="btn btn-primary" onclick="editMapBackground()">{{ __('map.custom.edit.bg.title') }}</button>
      <button type=button value="mapbg" id="map-bgEndAdjustButton" class="btn btn-primary" onclick="endBackgroundMapAdjust()" style="display:none">{{ __('map.custom.edit.bg.adjust_map_finish') }}</button>
      <button type=button value="editnodedefaults" id="map-nodeDefaultsButton" class="btn btn-primary" onclick="nodeEdit(newnodeconf)">{{ __('map.custom.edit.node.edit_defaults') }}</button>
      <button type=button value="editedgedefaults" id="map-edgeDefaultsButton" class="btn btn-primary" onclick="edgeEditDefaults()">{{ __('map.custom.edit.edge.edit_defaults') }}</button>
      <button type=button value="togglelegend" id="map-legendToggleButton" class="btn btn-primary" onclick="toggleLegend()">{{ __('map.custom.edit.map.legend_toggle') }}</button>
    </div>
    <div class="col-md-2">
      <center>
          <h4><a id="title" href="{{ route('maps.custom.show', $map_id) }}">{{ $name }}</a></h4>
      </center>
    </div>
    <div class="col-md-5 text-right">
      <button type=button value="mapselectall" id="map-selectallButton" class="btn btn-primary" onclick="network.selectNodes(network_nodes.getIds());" title="{{ __('map.custom.edit.map.multiselect_info') }}">{{ __('map.custom.edit.map.selectall') }}</button>
      <button type=button value="mapsave" id="map-saveDataButton" class="btn btn-primary" style="display: none" onclick="saveMapData();">{{ __('map.custom.edit.map.save') }}</button>
      <button type=button value="maplist" id="map-listButton" class="btn btn-primary" onclick="mapList();">{{ __('map.custom.edit.map.list') }}</button>
    </div>
  </div>
  <div class="row" id="control-map-sep">
    <div class="col-md-12">
      <hr>
    </div>
  </div>
  <div class="row" id="alert-row">
    <div class="col-md-12">
      <div class="alert alert-warning" role="alert" id="alert">{{ __('map.custom.view.loading') }}</div>
    </div>
  </div>
  <div class="row">
    <div class="col-md-12">
        <div id="map-container">
            <div id="custom-map"></div>
            <x-geo-map id="custom-map-bg-geo-map"
                       :init="$background_type == 'map'"
                       :width="$map_conf['width']"
                       :height="$map_conf['height']"
                       :config="$background_config"
                       readonly
            />
    </div>
  </div>
</div>
@endsection

@section('javascript')
<script type="text/javascript" src="{{ asset('js/vis-network.min.js') }}"></script>
<script type="text/javascript" src="{{ asset('js/vis-data.min.js') }}"></script>
<script type="text/javascript" src="{{ asset('js/leaflet.js') }}"></script>
<script type="text/javascript" src="{{ asset('js/L.Control.Locate.min.js') }}"></script>
<script type="text/javascript" src="{{ asset('js/leaflet-image.js') }}"></script>
@endsection

@push('styles')
    <style>
        #map-container {
            display: grid;
            grid-template: 1fr / 1fr;
            place-items: center;
            width: max-content;
            margin: 0 auto;
            position: relative;
        }
        #custom-map {
            grid-column: 1 / 1;
            grid-row: 1 / 1;
            z-index: 2;
        }
        #custom-map-bg-geo-map {
            grid-column: 1 / 1;
            grid-row: 1 / 1;
            z-index: 1;
        }
    </style>
@endpush

@section('scripts')
@include('map.partials.custom-map-via')
<script type="text/javascript">
    var bgtype = {{ Js::from($background_type) }};
    var bgdata = {{ Js::from($background_config) }};
    var network;
    var network_height;
    var network_width;
    var network_nodes = new vis.DataSet({queue: {delay: 100}});
    var network_edges = new vis.DataSet({queue: {delay: 100}});
    var edge_nodes_map = [];
    var node_device_map = {};
    var custom_image_base = "{{ $base_url }}images/custommap/icons/";
    var nodeimage_base = route('maps.nodeimage.index') + '/';
    var network_options = {{ Js::from($map_conf) }}

    function edgeNodesRemove(nm_id, edgeid) {
        // Remove old item from map if it exists
        if (nm_id in edge_nodes_map) {
            const edge_idx = edge_nodes_map[nm_id].indexOf(edgeid);
            if (edge_idx >= 0) {
                edge_nodes_map[nm_id].splice(edge_idx, 1);
            }
        }
    }

    function edgeNodesUpdate(edgeid, node1_id, node2_id, old_node1_id, old_node2_id) {
        var nm_id = node1_id < node2_id ? node1_id + '.' + node2_id : node2_id + '.' + node1_id;
        var old_nm_id = old_node1_id < old_node2_id ? old_node1_id + '.' + old_node2_id : old_node2_id + '.' + old_node1_id;

        // No update is needed if the new and old are the same
        if (nm_id == old_nm_id) {
            return;
        }

        if (old_node1_id > 0 && old_node2_id > 0) {
            edgeNodesRemove(old_nm_id, edgeid);
        }

        if (!(nm_id in edge_nodes_map)) {
            edge_nodes_map[nm_id] = [];
        }
        edge_nodes_map[nm_id].push(edgeid);
    }

    function getMidOffests(pos1, pos2) {
        // First work out which pos is on the left-hand side
        var left_pos;
        var right_pos;
        if(pos1.x < pos2.x) {
            left_pos = pos1;
            right_pos = pos2;
        } else {
            left_pos = pos2;
            right_pos = pos1;
        }

        // The X axis needs to move left/right based on whether the line rises or falls
        var x_diff = right_pos.y - left_pos.y;
        // The Y axis needs to move up always based on how far apart the left and right nodes are
        var y_diff = left_pos.x - right_pos.x;

        // Calculate how far each mid point needs to move
        var tot_diff = Math.abs(x_diff) + Math.abs(y_diff);
        return {x: Math.round(edge_sep * (x_diff / tot_diff)), y: Math.round(edge_sep * (y_diff / tot_diff))};
    }

    function getMidPos(edgeid, from_id, to_id) {
        var nm_id = from_id < to_id ? from_id + '.' + to_id : to_id + '.' + from_id;
        const node_links = nm_id in edge_nodes_map ? edge_nodes_map[nm_id] : [];

        var node_offsets = [];
        node_links.forEach((link_edgeid) => {
            // Ignore the edge we are creating
            if (link_edgeid == edgeid) {
                return;
            }

            // Save the offset in the hash
            let link_mid = network_nodes.get(link_edgeid + "_mid");
            let link_mid_offset = link_mid.x + '.' + link_mid.y;
            node_offsets[link_mid_offset] = true;
        });

        var pos = network.getPositions([from_id, to_id]);

        const offsets = getMidOffests(pos[from_id], pos[to_id]);

        // Calculate the center point
        var mid_center = {x: (pos[from_id].x + pos[to_id].x) >> 1, y: (pos[from_id].y + pos[to_id].y) >> 1};
        var mids = [mid_center];
        for (let i = 1; i < node_links.length; i++) {
            let multiplier = ((i + 1) >> 1);
            let this_x = mid_center.x;
            let this_y = mid_center.y;
            if(i & 1) {
                // Odd numbers go the normal direction
                mids.push({x: mid_center.x + (multiplier * offsets.x), y: mid_center.y + (multiplier * offsets.y)});
            } else {
                // Even numbers go the opposite direction
                mids.push({x: mid_center.x - (multiplier * offsets.x), y: mid_center.y - (multiplier * offsets.y)});
            }
        }

        // Find the first unused mid point from the center
        for (let i = 0; i < mids.length; i++) {
            let this_offset = mids[i].x + '.' + mids[i].y;
            if (!(this_offset in node_offsets)) {
                return {x: mids[i].x, y: mids[i].y};
            }
        }

        // Default to mid point
        return {x: mid_center.x, y: mid_center.y};
    }

    function fixNodePos(nodeid, node) {
        var move=false;
        if ( node_align && !nodeid.endsWith("_mid") && !customMapVia.parseWaypointId(nodeid)) {
            node.x = Math.round(node.x / node_align) * node_align;
            node.y = Math.round(node.y / node_align) * node_align;
            move = true;
        }
        if ( node.x < {{ $hmargin }} ) {
            node.x = {{ $hmargin }};
            move = true;
        } else if ( node.x > network_width - {{ $hmargin }} ) {
            node.x = network_width - {{ $hmargin }};
            move = true;
        }
        if ( node.y < {{ $vmargin }} ) {
            node.y = {{ $vmargin }};
            move = true;
        } else if ( node.y > network_height - {{ $vmargin }} ) {
            node.y = network_height - {{ $vmargin }};
            move = true;
        }
        return move;
    }

    function CreateNetwork() {
        // Flush the nodes and edges so they are rendered immediately
        network_nodes.flush();
        network_edges.flush();

        var container = document.getElementById('custom-map');
        var options = network_options || {};
        options.nodes = options.nodes || {};
        options.nodes.scaling = {
            min: 10,
            max: 30,
            label: {
                enabled: false,
                drawThreshold: 0,
                maxVisible: 100000
            }
        };
        options.edges = options.edges || {};
        options.edges.scaling = {
            min: 1,
            max: 15,
            label: {
                enabled: false,
                drawThreshold: 0,
                maxVisible: 100000
            }
        };

        // Set up the triggers for adding and editing map items
        options['manipulation']['addNode'] = function (data, callback) {
                callback(null);
                var node = structuredClone(newnodeconf);
                node.id = "new" + newcount++;
                node.label = "New Node";
                node.x = node_align ? Math.round(data.x / node_align) * node_align : data.x;
                node.y = node_align ? Math.round(data.y / node_align) * node_align : data.y;
                node.add = true;
                nodeEdit(node);
            }
        options['manipulation']['editNode'] = function (data, callback) {
                callback(null);
                checkEditNode(data);
            }
        options['manipulation']['deleteNode'] = function (data, callback) {
                callback(null);
                deleteItems(data.edges, data.nodes);
            }
        options['manipulation']['addEdge'] = function (data, callback) {
                // Because we deal with multiple edges, do not use the default callback
                callback(null);

                // Do not allow linking to the same node
                if(data.to == data.from) {
                    return;
                }
                // Do not allow linking to the mid point or waypoint nodes
                if(isNaN(data.to) && (data.to.endsWith("_mid") || customMapVia.parseWaypointId(data.to))) {
                    return;
                }
                if(isNaN(data.from) && (data.from.endsWith("_mid") || customMapVia.parseWaypointId(data.from))) {
                    return;
                }

                var edgeid = "new" + newcount++;

                edgeNodesUpdate(edgeid, data.from, data.to, -1, -1);
                const mid_pos = getMidPos(edgeid, data.from, data.to);

                // Default to using the center point
                var mid_x = mid_pos.x;
                var mid_y = mid_pos.y;

                var mid = {id: edgeid + "_mid", shape: "dot", size: 3, x: mid_x, y: mid_y, label: ''};

                var edge1 = structuredClone(newedgeconf);
                edge1.id = edgeid + "_from";
                edge1.from = data.from;
                edge1.to = edgeid + "_mid";

                var edge2 = structuredClone(newedgeconf);
                edge2.id = edgeid + "_to";
                edge2.from = data.to;
                edge2.to = edgeid + "_mid";

                var edgedata = {id: edgeid, mid: mid, edge1: edge1, edge2: edge2, add: true}

                edgeEdit(edgedata);
            }
        options['manipulation']['editEdge'] = { editWithoutDrag: editExistingEdge };
        options['manipulation']['deleteEdge'] = function (data, callback) {
            callback(null);
            deleteEdges(data.edges);
        };

        network = new vis.Network(container, {nodes: network_nodes, edges: network_edges, stabilize: true}, options);

        // width/height might be % get values in pixels
        network_height = $($(container).children(".vis-network")[0]).height() || $(container).height();
        network_width = $($(container).children(".vis-network")[0]).width() || $(container).width();
        container._mapWidth = network_width;
        container._mapHeight = network_height;
        container._visNetwork = network;

        var centreY = Math.round(network_height / 2);
        var centreX = Math.round(network_width / 2);
        network.moveTo({position: {x: centreX, y: centreY}, scale: 1});

        setCustomMapBackground('custom-map', bgtype, bgdata, network);

        network.on('doubleClick', function (properties) {
            edge_id = null;
            if (properties.nodes.length > 0) {
                node_id = properties.nodes[0];
                node = network_nodes.get(node_id);
                $("#nodeModalLabel").text('{{ __('map.custom.edit.node.edit') }}');
                $(".single-node").show();
                checkEditNode(node);
            } else if (properties.edges.length > 0) {
                edge_id = properties.edges[0].split("_")[0];
                edge = network_edges.get(edge_id + "_to");
                editExistingEdge(edge, null);
            }
        });

        network.on('dragEnd', function (data) {
            if(data.edges.length > 0 || data.nodes.length > 0) {
                // Make sure a node is not dragged outside the canvas
                nodepos = network.getPositions(data.nodes);
                legendMoved = false;
                $.each( nodepos, function( nodeid, node ) {
                    if ( nodeid.startsWith("legend_") ) {
                        // Only move the legend once
                        if (legendMoved) {
                            return;
                        }
                        legendMoved = true;

                        // Get the current node config
                        cur_node = network_nodes.get(nodeid);

                        // Move the header relative to the node movement
                        legend.x = legend.x + node.x - cur_node.x;
                        legend.y = legend.y + node.y - cur_node.y;

                        // Make sure the top of the legend is still on the map
                        fixNodePos("legend", legend);

                        redrawLegend();

                        // Make sure the bottom of the legend is still on the map
                        legendEndNode = network_nodes.get("legend_" + (legend.steps - 1))
                        moveUp = legendEndNode.y - network_height + {{ $vmargin }};
                        if (moveUp > 0) {
                            legend.y -= moveUp;
                            redrawLegend();
                        }

                        return;
                    }
                    let move = fixNodePos(nodeid, node);
                    if ( move ) {
                        network.moveNode(nodeid, node.x, node.y);
                    }
                    node.id = nodeid;
                    network_nodes.update(node);
                });

                rebuildMovedWaypointEdges(data.nodes);
                repositionBezierNodes();
                $("#map-saveDataButton").show();
            }
        });

        network.on('oncontext', function (params) {
            if (params.event.shiftKey) return;
            params.event.preventDefault();

            // Make sure the add node / add edge modes are not active
            network.disableEditMode();
            network.enableEditMode();

            var domX = params.event.clientX;
            var domY = params.event.clientY;
            var nodeId = network.getNodeAt(params.pointer.DOM);
            var edgeId = network.getEdgeAt(params.pointer.DOM);

            var menuItems = [];
            var menuHeader = '';

            var recenter = false;
            if (nodeId) {
                var label;
                if(nodeId.endsWith("_mid")) {
                    menuHeader = "{{ __('Edge') }}";
                    label = "{{ __('Edit Edge') }} (E)";
                    recenter = nodeId;
                } else if (customMapVia.parseWaypointId(nodeId)) {
                    menuHeader = "{{ __('Edge') }}";
                    label = "{{ __('Edit Edge') }} (E)";
                    const waypointId = nodeId;
                    menuItems.push({
                        icon: 'fa-solid fa-trash',
                        label: "{{ __('map.custom.edit.edge.remove_waypoint') }}",
                        action: function () { removeWaypoints([waypointId]); }
                    });
                } else if (nodeId.startsWith("legend_")) {
                    menuHeader = "{{ __('Legend') }}";
                    label = "{{ __('Edit Legend') }} (E)";
                } else {
                    menuHeader = "{{ __('Node') }}";
                    label = "{{ __('Edit Node') }} (E)";
                }
                const node = network_nodes.get(nodeId);
                menuItems.push({
                    icon: 'fa-solid fa-pen',
                    label: label,
                    action: function () { checkEditNode(node); }
                });
            } else if (edgeId) {
                const edge = network_edges.get(edgeId);
                menuHeader = "{{ __('Edge') }}";
                menuItems.push({
                    icon: 'fa-solid fa-pen',
                    label: "{{ __('Edit Edge') }} (E)",
                    action: function () { editExistingEdge(edge, null); }
                });
                const subedge = customMapVia.parseSubedgeId(edgeId);
                if (subedge) {
                    const clickPos = params.pointer.canvas;
                    menuItems.push({
                        icon: 'fa-solid fa-circle-dot',
                        label: "{{ __('map.custom.edit.edge.add_waypoint') }}",
                        action: function () { addWaypointToEdge(subedge.edgeid, subedge.half, subedge.insertAt, clickPos); }
                    });
                }
                recenter = edgeId;
            } else {
                menuHeader = "{{ __('Map') }}";
                menuItems.push({
                    icon: 'fa-solid fa-circle-plus',
                    label: "{{ __('Add Node') }} (N)",
                    action: function () { network.addNodeMode(); }
                });
                menuItems.push({
                    icon: 'fa-solid fa-circle-arrow-right',
                    label: "{{ __('Add Edge') }} (M)",
                    action: function () { network.addEdgeMode(); }
                });
                menuItems.push({ divider: true });
                menuItems.push({
                    icon: 'fa-solid fa-pen',
                    label: "{{ __('map.custom.edit.map.edit') }}",
                    action: function () { editMapSettings(); }
                });
                menuItems.push({
                    icon: 'fa-solid fa-image',
                    label: "{{ __('map.custom.edit.bg.title') }}",
                    action: function () { editMapBackground(); }
                });
                menuItems.push({
                    icon: 'fa-solid fa-network-wired',
                    label: "{{ __('map.custom.edit.node.edit_defaults') }}",
                    action: function () { nodeEdit(newnodeconf); }
                });
                menuItems.push({
                    icon: 'fa-solid fa-arrows-left-right-to-line',
                    label: "{{ __('map.custom.edit.edge.edit_defaults') }}",
                    action: function () { edgeEditDefaults(); }
                });
                menuItems.push({
                    icon: 'fa-solid fa-bars',
                    label: "{{ __('map.custom.edit.map.legend_toggle') }}",
                    action: function () { toggleLegend(); }
                });
                if($("#map-saveDataButton").is(":visible")) {
                    menuItems.push({
                        icon: 'fa-solid fa-floppy-disk',
                        label: "{{ __('map.custom.edit.map.save') }} (S)",
                        action: function () { saveMapData(); }
                    });
                }
            }

            if (recenter) {
                menuItems.push({
                    icon: 'fa-solid fa-arrows-to-circle',
                    label: "{{ __('Recenter Edge') }} (C)",
                    action: function () { recenterEdge(recenter); }
                });
            }

            menuItems.push({ divider: true });
            menuItems.push({
                icon: 'fa-solid fa-circle-question',
                label: "{{ __('Help') }} (?)",
                action: function () { Alpine.$data(document.getElementById("showHelpContainer")).toggleHelp(); }
            });

            showContextMenu(menuHeader, menuItems, domX, domY);
        });
    }

    function recenterEdge(edgeId) {
        const edgedata = getEdgeData(edgeId);
        const pos = network.getPositions([edgedata.edge1.from, edgedata.edge2.from]);
        const mid_pos = getMidPos(edgedata.id, edgedata.edge1.from, edgedata.edge2.from);

        edgedata.mid.x = mid_pos.x;
        edgedata.mid.y = mid_pos.y;
        network_nodes.update([edgedata.mid]);
        repositionBezierNodes();
        $("#map-saveDataButton").show();
    }

    function editMapSettings() {
        $('#mapModal').modal({backdrop: 'static', keyboard: false}, 'show');
    }

    var newedgeconf = @json($newedge_conf);
    var newnodeconf = @json($newnode_conf);
    var newcount = 1;

    // Make sure the new edge config has an appropriate label value
    if (!("label" in newedgeconf)) {
        newedgeconf.label = "xx%";
    } else if (newedgeconf.label == null) {
        newedgeconf.label = "xx%";
    } else if (typeof(newedgeconf.label) == 'boolean') {
        newedgeconf.label = newedgeconf.label ? "xx%" : "";
    }

    var edge_port_map = {};

    function mapList() {
        if($("#map-saveDataButton").is(":visible")) {
            $('#mapListModal').modal({backdrop: 'static', keyboard: false}, 'show');
        } else {
            viewList();
        }
    }

    function viewList() {
        window.location.href = "{{ route('maps.custom.index') }}";
    }

    // The {type, scale} arrow style of an edge. Map edges store it in arrow_type/arrow_scale, as their
    // arrows may have been moved onto a waypoint segment; the new edge defaults only have vis.js arrows.
    function edgeArrowStyle(edge) {
        if (edge.arrow_type !== undefined && edge.arrow_type !== null) {
            return {type: edge.arrow_type, scale: parseFloat(edge.arrow_scale) || 0.6};
        }
        var arrows = edge.arrows || {};
        var head = (arrows.to && arrows.to.enabled) ? arrows.to
                 : (arrows.from && arrows.from.enabled) ? arrows.from
                 : null;
        if (!head) {
            return {type: 'none', scale: 0.6};
        }
        return {type: head.type || 'arrow', scale: head.scaleFactor || 0.6};
    }

    function swapArrows(reverse) {
        // Flip the map-level arrow direction, then rebuild each edge from its stored per-edge style.
        // Going through rebuildEdgeChain keeps the waypoint chains and arrowhead placement correct.
        reverse_arrows = reverse ? 1 : 0;
        network_edges.getIds().forEach(function (id) {
            if (typeof id === 'string' && id.endsWith("_from")) {
                rebuildEdgeChain(id.slice(0, -5));
            }
        });
        network_edges.flush();
    }

    function legendPctColour(pct) {
        if (pct < 0) {
            return "black";
        } else if (pct < 50) {
            // 100% green and slowly increase the red until we get to yellow
            return '#' + parseInt(5.1 * pct).toString(16).padStart(2, 0) + 'ff00';
        } else if (pct < 100) {
            // 100% red and slowly remove green to go from yellow to red
            return '#ff' + parseInt(5.1 * (100.0 - pct)).toString(16).padStart(2, 0) + '00';
        } else if (pct < 150) {
            // 100% red and slowly increase blue to go purple
            return '#ff00' + parseInt(5.1 * (pct - 100.0)).toString(16).padStart(2, 0);
        }

        // Default to purple for links over 150%
        return '#ff00ff';
    }

    function toggleLegend() {
        var width = $("#mapwidth").val();
        var mapwdith = 100;
        if (!isNaN(width)) {
            mapwidth = width;
        } else if (width.includes("px")) {
            mapwidth = width.replace("px", "");
        } else if (width.includes("%")) {
            mapwidth = window.innerWidth * width.replace("%", "") / 100;
        }

        // Update the x and y coordinates
        if (legend.x < 0) {
            legend.x = mapwidth - 50;
            legend.y = 100;
        } else {
            legend.x = -1;
            legend.y = -1;
        }
        redrawLegend();
    }

    function redrawLegend() {
        // Save list of selected nodes because we are going to remove and re-add the legend
        selectedNodes = network.selectionHandler.getSelectedNodes().map((n) => {return n.id});

        // Clear out the old legend
        old_nodes = network_nodes.get({filter: function(node) { return node.id.startsWith("legend_") }});
        old_nodes.forEach((node) => {
            network_nodes.remove(node.id);
        });
        if (legend.x >= 0) {
            let y_pos = legend.y;
            let y_inc = legend.font_size + 10;

            let legend_header = {id: "legend_header", label: "<b>Legend</b>", shape: "box", borderWidth: 0, x: legend.x, y: y_pos, font: {multi: 'html', size: legend.font_size}, color: {background: "white"}};
            network_nodes.add(legend_header);
            y_pos += y_inc;

            if (!(Boolean(legend.hide_invalid))) {
                let this_colour = 'black';
                if(legend.colours) {
                    this_colour = legend.colours['-1'];
                }
                let legend_invalid = {id: "legend_invalid", label: "???", title: "Link is down or link speed is not defined", shape: "box", borderWidth: 0, x: legend.x, y: y_pos, font: {face: 'courier new', size: legend.font_size, color: "white"}, color: {background: this_colour}};
                y_pos += y_inc;
                network_nodes.add(legend_invalid);
            }

            if(legend.colours) {
                let i = 0;
                Object.keys(legend.colours).sort((a,b) => parseInt(a) > parseInt(b)).forEach((pct_key) => {
                    let this_pct = parseFloat(pct_key);
                    if(!isNaN(this_pct) && this_pct >= 0.0) {
                        let legend_step = {id: "legend_" + i.toString(), label: this_pct.toString().padStart(3, " ") + "%", shape: "box", borderWidth: 0, x: legend.x, y: y_pos, font: {face: 'courier new', size: legend.font_size, color: "black"}, color: {background: legend.colours[pct_key]}};
                        network_nodes.add(legend_step);
                        y_pos += y_inc;
                        i++;
                    }
                });
            } else {
                let pct_step;
                if (Boolean(legend.hide_overspeed)) {
                    pct_step = 100.0 / (legend.steps - 1);
                } else {
                    pct_step = 150.0 / (legend.steps - 1);
                }
                for (let i=0; i < legend.steps; i++) {
                    let this_pct = Math.round(pct_step * i);
                    let legend_step = {id: "legend_" + i.toString(), label: this_pct.toString().padStart(3, " ") + "%", shape: "box", borderWidth: 0, x: legend.x, y: y_pos, font: {face: 'courier new', size:
 legend.font_size, color: "black"}, color: {background: legendPctColour(this_pct)}};
                    network_nodes.add(legend_step);
                    y_pos += y_inc;
                }
            }
            network_nodes.flush();
        }

        // Re-select nodes if multiple nodes are selected
        if (selectedNodes.length > 1) {
            network.selectNodes(selectedNodes);
        }
    }

    function editMapSuccess(data) {
        $("#title").text(data.name);
        $("#savemap-alert").attr("class", "col-sm-12");
        $("#savemap-alert").text("");

        edge_sep = parseInt(data.edge_separation);
        node_align = parseInt(data.node_align);
        if(reverse_arrows != parseInt(data.reverse_arrows)) {
            swapArrows(Boolean(parseInt(data.reverse_arrows)));
        }
        reverse_arrows = parseInt(data.reverse_arrows);

        // update dimensions
        network_options.width = data.width;
        network_options.height = data.height;
        $("#custom-map-bg-geo-map").css('width', data.width).css('height', data.height);

        // Re-create the network because network.setSize() blanks out the map
        CreateNetwork();

        $('#mapModal').modal('hide');
    }

    function editMapCancel() {
        mapSettingsReset();
        $('#mapModal').modal('hide');
        $("#savemap-alert").attr("class", "col-sm-12");
        $("#savemap-alert").text("");
    }

    function saveMapData() {
        $("#map-saveDataButton").attr('disabled', 'disabled');
        var nodes = {};
        var edges = {};

        $.each(network_nodes.get(), function (node_idx, node) {
            if(node.id.startsWith("legend_")) {
                return;
            } else if(customMapVia.parseWaypointId(node.id)) {
                // waypoint dot node - persisted via its edge's waypoints field, not as a map node
                return;
            } else if(node.id.endsWith("_mid")) {
                edgeid = node.id.split("_")[0];
                edge1 = network_edges.get(edgeid + "_from");
                edge2 = network_edges.get(edgeid + "_to");
                var arrow_style = edgeArrowStyle(edge1);
                // The displayed label may have been relocated to a waypoint segment, so read the flags from the stored via_label
                var label_src = (edge1.via_label !== undefined && edge1.via_label !== null) ? edge1.via_label : edge1.label;
                edges[edgeid] = {id: edgeid, text_colour: edge1.font.color, text_size: edge1.font.size, text_face: edge1.font.face, text_align: edge1.font.align, from: edge1.from, to: edge2.from, showpct: (label_src != null && label_src.includes("xx%")), showbps: (label_src != null && label_src.includes("bps")), label: (node.label || ''), fixed_width: (edge1.width || null), port_id: edge1.title, style: edge1.smooth.type, arrow_type: arrow_style.type, arrow_scale: arrow_style.scale, mid_x: node.x, mid_y: node.y, waypoints: collectEdgeWaypoints(edgeid), reverse: (edgeid in edge_port_map ? edge_port_map[edgeid].reverse : false)};
            } else {
                if(node.icon.code) {
                    node.icon = node.icon.code.charCodeAt(0).toString(16);
                } else {
                    node.icon = null;
                }
                if(node.image && "unselected" in node.image) {
                    if(node.image.unselected.indexOf(custom_image_base) == 0) {
                        node.image.unselected = node.image.unselected.replace(custom_image_base, "");
                        node.nodeimage = null;
                    } else if(node.image.unselected.indexOf(nodeimage_base) == 0) {
                        node.nodeimage = node.image.unselected.replace(nodeimage_base, "");
                        node.image = undefined;
                    } else {
                        node.image = undefined;
                        node.nodeimage = null;
                    }
                }
                nodes[node.id] = node;
            }
        });

        $.ajax({
            url: '{{ route('maps.custom.data.save', ['map' => $map_id]) }}',
            data: JSON.stringify({
                newnodeconf: newnodeconf,
                newedgeconf: newedgeconf,
                nodes: nodes,
                edges: edges,
                legend_x: legend.x,
                legend_y: legend.y,
                legend_steps: legend.steps,
                legend_font_size: legend.font_size,
                legend_hide_invalid: legend.hide_invalid,
                legend_hide_overspeed: legend.hide_overspeed,
                legend_colours: legend.colours,
            }),
            contentType: "application/json",
            dataType: 'json',
            type: 'POST'
        }).done(function (data, status, resp) {
            $("#map-saveDataButton").hide();
            $("#alert-row").hide();

            // Re-read the map from the DB in case any items were modified
            refreshMap();
        }).fail(function (resp, status, error) {
            var data = resp.responseJSON;
            if (data['message']) {
                let alert_content = $("#alert");
                alert_content.text(data['message']);
                alert_content.attr("class", "col-sm-12 alert alert-danger");
            } else {
                let alert_content = $("#alert");
                alert_content.text('{{ __('map.custom.edit.map.save_error', ['code' => '?']) }}'.replace('?', resp.status));
                alert_content.attr("class", "col-sm-12 alert alert-danger");
            }
        }).always(function (resp, status, error) {
            $("#map-saveDataButton").removeAttr('disabled');
        });
    }

    function editMapBackground() {
        $('#bgModal').modal('show');
    }

    function checkEditNode(data) {
        // If we have an ID that is non numeric, we can check node type further
        if(data.id && isNaN(data.id)) {
            // Editing a mid point or waypoint node triggers editing the edge
            if(data.id.endsWith("_mid") || customMapVia.parseWaypointId(data.id)) {
                edge = network_edges.get((data.id.split("_")[0]) + "_to");
                editExistingEdge(edge, null);
                return;
            }

            // Legend nodes cannot be edited
            if (data.id.startsWith("legend_") ) {
                $('#mapLegendModal').modal({backdrop: 'static', keyboard: false}, 'show');
                return;
            }
        }
        nodeEdit(data);
    }

    function edgeLabel(show_pct, show_bps, default_val) {
        var label = '';
        if(show_pct) {
            label = 'xx%';
        }
        if(show_bps) {
            if(Boolean(label.length)) {
                label += "\n";
            }
            label += 'xx bps';
        }
        if(Boolean(label.length)) {
            return label;
        }
        return default_val;
    }

    function getEdgeData (edgeId) {
        const edgeinfo = edgeId.split("_");

        const mid = network_nodes.get(edgeinfo[0] + "_mid");
        const edge1 = network_edges.get(edgeinfo[0] + "_from");
        const edge2 = network_edges.get(edgeinfo[0] + "_to");

        return {id: edgeinfo[0], mid: mid, edge1: edge1, edge2: edge2}
    }

    function editExistingEdge (edge, callback) {
        if(callback) {
            callback(null);
        }

        edgeEdit(getEdgeData(edge.id));
    }

    // VIA waypoints: gather the waypoint node positions for an edge, keyed by half (from/to).
    // Scans all nodes (rather than counting up from 0) so it is robust to gaps after a removal.
    function collectEdgeWaypoints(edgeid) {
        var wp = {from: [], to: []};
        network_nodes.get().forEach(function (n) {
            var parsed = customMapVia.parseWaypointId(n.id);
            if (parsed && parsed.edgeid === edgeid) {
                wp[parsed.half].push({i: parsed.index, x: Math.round(n.x), y: Math.round(n.y)});
            }
        });
        ['from', 'to'].forEach(function (half) {
            wp[half] = wp[half].sort((a, b) => a.i - b.i).map((p) => [p.x, p.y]);
        });
        return (wp.from.length === 0 && wp.to.length === 0) ? null : wp;
    }

    // Remove the waypoint nodes and pass-through segments for an edge (leaves the canonical _from/_to/_mid).
    function removeEdgeWaypointArtifacts(edgeid) {
        network_edges.getIds().forEach(function (id) {
            if (customMapVia.isWaypointSegmentId(id) && id.startsWith(edgeid + "_")) {
                network_edges.remove(id);
            }
        });
        network_nodes.getIds().forEach(function (id) {
            var wp = customMapVia.parseWaypointId(id);
            if (wp && wp.edgeid === edgeid) {
                network_nodes.remove(id);
            }
        });
    }

    // Apply the arrow style and route both halves of an edge through their waypoints, using the same
    // rendering as the viewer and widget. Returns the nodes and edges to add/update in the network.
    function buildEdgeChain(edgeid, edge1, edge2, wp, node1Pos, node2Pos, midPos) {
        wp = wp || {};
        edge1.arrows = customMapVia.getArrows(reverse_arrows, edge1.arrow_type, edge1.arrow_scale);
        edge2.arrows = customMapVia.getArrows(reverse_arrows, edge2.arrow_type, edge2.arrow_scale);
        var fromExtras = customMapVia.getEdgeExtras(edgeid, edge1, 'from', wp.from, node1Pos, midPos, 3);
        var toExtras = customMapVia.getEdgeExtras(edgeid, edge2, 'to', wp.to, node2Pos, midPos, 3);
        return {
            nodes: fromExtras.nodes.concat(toExtras.nodes),
            edges: [edge1, edge2].concat(fromExtras.segments, toExtras.segments),
        };
    }

    // Rebuild an edge's waypoint chain from the current network state (used after add/remove without a server round-trip).
    function rebuildEdgeChain(edgeid) {
        // Apply queued updates first, otherwise the edge/mid read below are stale and would overwrite them
        network_nodes.flush();
        network_edges.flush();
        var edge1 = network_edges.get(edgeid + "_from");
        var edge2 = network_edges.get(edgeid + "_to");
        if (!edge1 || !edge2) {
            return;
        }
        var wp = collectEdgeWaypoints(edgeid);
        removeEdgeWaypointArtifacts(edgeid);
        // Read live positions from the network: node ids may be numbers or strings and the DataSet is queued
        var pos = network.getPositions([edge1.from, edge2.from, edgeid + "_mid"]);
        var chain = buildEdgeChain(edgeid, edge1, edge2, wp, pos[edge1.from], pos[edge2.from], pos[edgeid + "_mid"]);

        network_nodes.update(chain.nodes);
        network_edges.update(chain.edges);
        network_nodes.flush();
        network_edges.flush();
    }

    // Add a waypoint at canvas position pos to one half of an edge, as waypoint number insertAt of that half
    // (the sub-edge that was clicked), renumbering the following waypoints.
    function addWaypointToEdge(edgeid, half, insertAt, pos) {
        if (!network_edges.get(edgeid + "_" + half) || !pos) {
            return;
        }
        var wps = (collectEdgeWaypoints(edgeid) || {from: [], to: []})[half];
        if (wps.length >= customMapVia.maxWaypoints) {
            toastr.warning("{{ __('map.custom.edit.edge.waypoint_limit', ['max' => 25]) }}");
            return;
        }
        wps.splice(Math.min(insertAt, wps.length), 0, [Math.round(pos.x), Math.round(pos.y)]);
        network_nodes.getIds().forEach(function (id) {
            var wp = customMapVia.parseWaypointId(id);
            if (wp && wp.edgeid === edgeid && wp.half === half) {
                network_nodes.remove(id);
            }
        });
        network_nodes.add(wps.map((wp, i) => ({id: customMapVia.waypointId(edgeid, half, i), shape: "dot", size: 3, x: wp[0], y: wp[1], label: ''})));
        network_nodes.flush();
        rebuildEdgeChain(edgeid);
        $("#map-saveDataButton").show();
        $("#map-renderButton").show();
    }

    // Remove waypoint dots and redraw their edges without them (the remaining waypoints are kept)
    function removeWaypoints(nodeIds) {
        var edges = {};
        nodeIds.forEach(function (nodeid) {
            var wp = customMapVia.parseWaypointId(nodeid);
            if (wp) {
                edges[wp.edgeid] = true;
                network_nodes.remove(nodeid);
            }
        });
        // Flush the queued removals so rebuildEdgeChain no longer sees the deleted waypoints
        network_nodes.flush();
        Object.keys(edges).forEach((edgeid) => rebuildEdgeChain(edgeid));
        if (nodeIds.length > 0) {
            $("#map-saveDataButton").show();
        }
    }

    // Moving a waypoint changes the length of its half-link, so re-centre the label of its edge
    function rebuildMovedWaypointEdges(nodeIds) {
        var edges = {};
        nodeIds.forEach(function (nodeid) {
            var wp = customMapVia.parseWaypointId(nodeid);
            if (wp) {
                edges[wp.edgeid] = true;
            }
        });
        if (Object.keys(edges).length > 0) {
            network_nodes.flush();
            Object.keys(edges).forEach((edgeid) => rebuildEdgeChain(edgeid));
        }
    }

    // Delete the edges owning the given vis edge ids (_from, _to and waypoint segments), each one once
    function deleteEdges(visEdgeIds) {
        new Set(visEdgeIds.map((id) => String(id).split("_")[0])).forEach((edgeid) => deleteEdge(edgeid));
    }

    // Delete the selected edges and nodes. Waypoint dots are removed from their edge; real map nodes
    // delete their edges too. Edges connected to selected waypoints only are kept.
    function deleteItems(delEdges, delNodes) {
        var realNodes = delNodes.filter((nodeid) => ! customMapVia.parseWaypointId(nodeid));
        removeWaypoints(delNodes.filter((nodeid) => customMapVia.parseWaypointId(nodeid)));

        if (realNodes.length > 0 || delNodes.length === 0) {
            deleteEdges(delEdges);
            $.each( realNodes, function( node_idx, nodeid ) {
                network_nodes.remove(nodeid);
                network_nodes.flush();
            });
        }

        $("#map-saveDataButton").show();
    }

    function deleteEdge(edgeid) {
        const edge1 = network_edges.get(edgeid + "_from");
        const edge2 = network_edges.get(edgeid + "_to");

        // Do not error if the edge has already been removed
        if (!edge1 && !edge2) return;

        var nm_id = edge1.from < edge2.from ? edge1.from + '.' + edge2.from : edge2.from + '.' + edge1.from;
        edgeNodesRemove(nm_id, edgeid);
        removeEdgeWaypointArtifacts(edgeid);
        network_edges.remove(edgeid + "_to");
        network_edges.remove(edgeid + "_from");
        network_edges.flush();
        network_nodes.remove(edgeid + "_mid");
        network_nodes.flush();
        $("#map-saveDataButton").show();
    }

    // dynamic edges use hidden via nodes that are not repositioned when physics is disabled
    function repositionBezierNodes() {
        if (network) {
            network_nodes.flush();
            network_edges.flush();
            network.body.emitter.emit('_repositionBezierNodes');
            network.redraw();
        }
    }

    // vis-network ignores blank labels on update, so remove and re-add the node to clear it
    // connected edges are dropped and re-added from the edge DataSet automatically
    function recreateNode(node) {
        network_nodes.flush();
        network_nodes.remove(node.id);
        network_nodes.flush();
        network_nodes.add(node);
        network_nodes.flush();
    }

    function refreshMap() {
        edge_nodes_map = [];
        $.get( '{{ route('maps.custom.data', ['map' => $map_id]) }}')
            .done(function( data ) {
                // Add/update nodes
                $.each( data.nodes, function( nodeid, node) {
                    var node_cfg = {};
                    node_cfg.id = nodeid;
                    node_cfg.device_id = node.device_id;
                    node_cfg.linked_map_id = node.linked_map_id;
                    if(node.device_id) {
                        node_device_map[nodeid] = {device_id: node.device_id, device_name: node.device_name, device_image: node.device_image};
                        node_cfg.title = "Device " + node.device_id;
                    } else if(node.linked_map_id) {
                        node_cfg.title = "Link to map " + node.linked_map_id;
                    } else {
                        node_cfg.title = null;
                    }
                    node_cfg.label = node.label;
                    node_cfg.shape = node.style;
                    node_cfg.borderWidth = node.border_width;
                    node_cfg.x = node.x_pos;
                    node_cfg.y = node.y_pos;
                    node_cfg.font = {face: node.text_face, size: node.text_size, color: node.text_colour, background: '#FFFFFF'};
                    node_cfg.size = node.size;
                    node_cfg.color = {background: node.colour_bg, border: node.colour_bdr};
                    node_cfg.scaling = {min: 10, max: 30, label: {enabled: false, drawThreshold: 0, maxVisible: 100000}};
                    if(node.style == "icon") {
                        node_cfg.icon = {face: 'FontAwesome', code: String.fromCharCode(parseInt(node.icon, 16)), size: node.size, color: node.colour_bdr};
                    } else {
                        node_cfg.icon = {};
                    }
                    if(node.style == "image" || node.style == "circularImage") {
                        if(node.image) {
                            node_cfg.image = {unselected: custom_image_base + node.image};
                        } else if(node.nodeimage) {
                            node_cfg.image = {unselected: route('maps.nodeimage.show', {image: node.nodeimage})};
                        } else if (node.device_image) {
                            node_cfg.image = {unselected: node.device_image};
                        } else {
                            // If we do not get a valid image from the database, use defaults
                            node_cfg.shape = newnodeconf.shape;
                            node_cfg.icon = newnodeconf.icon;
                            node_cfg.image = newnodeconf.image || undefined;
                        }
                    } else {
                        node_cfg.image = undefined;
                    }
                    if(! ["ellipse", "circle", "database", "box", "text"].includes(node.style)) {
                        node_cfg.font.background = "#FFFFFF";
                    }

                    if (network_nodes.get(nodeid)) {
                        network_nodes.update(node_cfg);
                    } else {
                        network_nodes.add([node_cfg]);
                    }
                });

                $.each( data.edges, function( edgeid, edge) {
                    edgeNodesUpdate(edgeid, edge.custom_map_node1_id, edge.custom_map_node2_id, -1, -1);

                    var mid_x = edge.mid_x;
                    var mid_y = edge.mid_y;

                    var mid = {id: edgeid + "_mid", shape: "dot", size: 0, x: mid_x, y: mid_y, label: edge.label, scaling: {min: 10, max: 30, label: {enabled: false, drawThreshold: 0, maxVisible: 100000}}};
                    mid.size = 3;

                    var edge1 = {id: edgeid + "_from", from: edge.custom_map_node1_id, to: edgeid + "_mid", arrow_type: edge.arrow_type, arrow_scale: edge.arrow_scale, font: {face: edge.text_face, size: edge.text_size, color: edge.text_colour, align: edge.text_align, background: '#FFFFFF'}, scaling: {min: 1, max: 15, label: {enabled: false, drawThreshold: 0, maxVisible: 100000}}, smooth: customMapVia.smoothForStyle(edge.style), arrowStrikethrough: false};
                    var edge2 = {id: edgeid + "_to", from: edge.custom_map_node2_id, to: edgeid + "_mid", arrow_type: edge.arrow_type, arrow_scale: edge.arrow_scale, font: {face: edge.text_face, size: edge.text_size, color: edge.text_colour, align: edge.text_align, background: '#FFFFFF'}, scaling: {min: 1, max: 15, label: {enabled: false, drawThreshold: 0, maxVisible: 100000}}, smooth: customMapVia.smoothForStyle(edge.style), arrowStrikethrough: false};
                    if(edge.fixed_width) {
                        edge1.width = edge2.width = parseFloat(edge.fixed_width) || null;
                    }

                    // Special case for curved lines
                    if(edge2.smooth.type == "curvedCW") {
                        edge2.smooth.type = "curvedCCW";
                    } else if (edge2.smooth.type == "curvedCCW") {
                        edge2.smooth.type = "curvedCW";
                    }
                    if(edge.port_id) {
                        edge_port_map[edgeid] = {port_id: edge.port_id, port_name: edge.port_name, reverse: edge.reverse};
                        edge1.title = edge2.title = edge.port_id;
                    } else {
                        edge1.title = edge2.title = '';
                    }
                    edge1.label = edge2.label = edgeLabel(edge.showpct, edge.showbps, '');
                    edge1.via_label = edge2.via_label = edge1.label;

                    // VIA waypoints: rebuild any waypoint chain from the (authoritative) server data
                    removeEdgeWaypointArtifacts(edgeid);
                    var chain = buildEdgeChain(edgeid, edge1, edge2, edge.waypoints,
                        customMapVia.nodePos(data.nodes, edge.custom_map_node1_id), customMapVia.nodePos(data.nodes, edge.custom_map_node2_id), {x: mid_x, y: mid_y});

                    network_nodes.update([mid].concat(chain.nodes));
                    network_edges.update(chain.edges);
                });

                // Remove any nodes that are not in the database, includes edges
                $.each( network_nodes.getIds(), function( node_idx, nodeid ) {
                    if(nodeid.endsWith('_mid')) {
                        edgeid = nodeid.split("_")[0];
                        if(! (edgeid in data.edges)) {
                            removeEdgeWaypointArtifacts(edgeid);
                            network_nodes.remove(edgeid + "_mid");
                            network_edges.remove(edgeid + "_to");
                            network_edges.remove(edgeid + "_from");
                        }
                    } else if(customMapVia.parseWaypointId(nodeid)) {
                        // waypoint node - cleaned up together with its edge, leave it here
                    } else {
                        if(! (nodeid in data.nodes)) {
                            network_nodes.remove(nodeid);
                        }
                    }
                });

                // Add the legend back to the map
                redrawLegend();

                // Flush in order to make sure nodes exist for edges to connect to
                network_nodes.flush();
                network_edges.flush();
                repositionBezierNodes();
                $("#alert").empty();
                $("#alert-row").hide();
            });

        // Initialise map if it does not exist
        if (! network) {
            CreateNetwork();
        }
    }

    function showContextMenu(header, items, x, y) {
        var $menu = $('#custom-map-context-menu');
        var $header = $('#context-menu-header');
        var $items = $('#context-menu-items');

        if (header) {
            $header.text(header).show();
        } else {
            $header.hide();
        }

        $items.empty();
        items.forEach(function (item) {
            if (item.divider) {
                $items.append('<div class="tw:border-t tw:border-gray-100 tw:dark:border-dark-gray-300 tw:my-1"></div>');
                return;
            }
            var $btn = $('<button type="button" class="tw:w-full tw:text-left tw:px-3 tw:py-1.5 tw:hover:bg-blue-50 tw:dark:hover:bg-dark-gray-300 tw:flex tw:items-center tw:gap-2 tw:text-slate-700 tw:dark:text-dark-white-200 tw:transition-colors"></button>');
            if (item.icon) {
                $btn.append($('<i class="' + item.icon + ' tw:w-4 tw:text-center tw:text-slate-400 tw:dark:text-dark-white-400"></i>'));
            }
            $btn.append($('<span></span>').text(item.label));
            $btn.on('click', function () {
                closeContextMenu();
                if (item.action) item.action();
            });
            $items.append($btn);
        });

        $menu.show().removeClass('tw:hidden');

        var menuW = $menu.outerWidth() || 200;
        var menuH = $menu.outerHeight() || 200;
        var winW = $(window).width();
        var winH = $(window).height();

        if (x + menuW > winW - 10) x = winW - menuW - 10;
        if (y + menuH > winH - 10) y = winH - menuH - 10;

        $menu.css({ left: x + 'px', top: y + 'px' });
    }

    function closeContextMenu () {
        $('#custom-map-context-menu').hide().addClass('tw:hidden');
    }

    function observeEditMode() {
        const targetNode = document.getElementsByClassName("vis-manipulation")[0];

        // Start observing the target node for configured mutations
        new MutationObserver((mutationList, observer) => {
            for (const mutation of mutationList) {
                if (mutation.addedNodes.length) {
                    if(Array.from(mutation.addedNodes).some(({classList}) => classList.contains("vis-back"))) {
                        document.getElementById("custom-map").classList.add("tw:cursor-crosshair")
                    }
                } else if (mutation.removedNodes.length) {
                    if(Array.from(mutation.removedNodes).some(({classList}) => classList.contains("vis-back"))) {
                        document.getElementById("custom-map").classList.remove("tw:cursor-crosshair")
                    }
                }
            }
        }).observe(targetNode, {attributes: false, childList: true, subtree: false});
    }

    $(document).ready(function () {
        refreshMap();

        // watch for addNode/editNode
        observeEditMode();

        // bind event to close context menu
        if (!$(document).data('custommap-context-bound')) {
            $(document).data('custommap-context-bound', true)
                .on('click', function (e) {
                    if (!$(e.target).closest('#custom-map-context-menu').length) {
                        closeContextMenu();
                    }
                });
        }

        $(document).on('keydown.map-container', function (e) {
            if (!network || Alpine.$data(document.getElementById("showHelpContainer")).showHelp) return;
            if (['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) {
                return;
            }
            if (e.key === 'Escape') {
                // Close context menu
                closeContextMenu();

                // Make sure the add node / add edge modes are not active
                network.disableEditMode();
                network.enableEditMode();
            } else if (e.ctrlKey && e.key === 'a') {
                e.preventDefault();
                network.selectNodes(network_nodes.getIds());
            } else if (e.key === 'Delete' || e.key === 'Backspace') {
                e.preventDefault();
                deleteItems(network.getSelectedEdges(), network.getSelectedNodes());
            } else if (e.key === '?') {
                e.preventDefault();
                Alpine.$data(document.getElementById("showHelpContainer")).toggleHelp();
            } else if (e.key.toLowerCase() === 'n') {
                e.preventDefault();
                network.addNodeMode();
            } else if (e.key.toLowerCase() === 'm') {
                e.preventDefault();
                network.addEdgeMode();
            } else if (e.key.toLowerCase() === 'c') {
                e.preventDefault();
                // Get a unique list of selected nodes (including edges)
                const selectedNodes = network.getSelectedNodes();
                const selectedEdges = network.getSelectedEdges();
                selectedEdges.forEach((edgeId) => {
                    const nodeId = edgeId.split("_")[0] + "_mid";
                    if (! selectedNodes.includes(nodeId)) {
                        selectedNodes.push(nodeId);
                    }
                });

                selectedNodes.forEach((nodeId) => {
                    if(nodeId.endsWith("_mid")) {
                        recenterEdge(nodeId);
                    }
                });
            } else if (e.key.toLowerCase() === 'e') {
                e.preventDefault();
                const selectedNodes = network.getSelectedNodes();
                var nodeId;
                if (selectedNodes.length === 1) {
                    nodeId = selectedNodes[0];
                } else {
                    const selectedEdges = network.getSelectedEdges();
                    if (selectedEdges.length === 1) {
                        nodeId = selectedEdges[0].split("_")[0] + "_mid";
                    }
                }
                if (nodeId) {
                    const node = network_nodes.get(nodeId);
                    checkEditNode(node);
                }
            } else if (e.key.toLowerCase() === 's') {
                e.preventDefault();
                saveMapData();
            } else if (e.key === 'ArrowUp' || e.key === 'ArrowDown' || e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
                const selectedNodes = network.getSelectedNodes();
                const selectedEdges = network.getSelectedEdges();
                selectedEdges.forEach((edgeId) => {
                    const nodeId = edgeId.split("_")[0] + "_mid";
                    if (! selectedNodes.includes(nodeId)) {
                        selectedNodes.push(nodeId);
                    }
                });

                if (selectedNodes.length) {
                    e.preventDefault();

                    selectedNodes.forEach((nodeId) => {
                        const node = network_nodes.get(nodeId);
                        if (e.key === 'ArrowUp') node.y -= node_align;
                        if (e.key === 'ArrowDown') node.y += node_align;
                        if (e.key === 'ArrowLeft') node.x -= node_align;
                        if (e.key === 'ArrowRight') node.x += node_align;
                        network_nodes.update([node]);
                    });

                    rebuildMovedWaypointEdges(selectedNodes);
                    repositionBezierNodes();
                    $("#map-saveDataButton").show();
                }
            }

        });

    });

    document.addEventListener('alpine:init', () => {
        Alpine.data('customEditData', () => ({
            showHelp: false,

            toggleHelp() {
                this.showHelp = !this.showHelp;
            }
        }));
    });
</script>
@endsection

