@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
    <x-option-bar name="Neighbours" :options="$selections" :selected="$selection"></x-option-bar>
@if($selection == 'list')
    <table class="table table-hover table-condensed" id="neighbour-table">
        <thead>
            <tr>
                <th>Local Port</th>
                <th>Remote Device</th>
                <th>Remote Port</th>
                <th>Protocol</th>
            </tr>
        </thead>
        <tbody>
@foreach($links as $link)
            <tr>
                <td>
                @if($link->port)
                    <x-port-link :port="$link->port" />
                    <br />{{$link->port->ifAlias}}
                @endif
                <td>
                @if($link->remoteDevice)
                    <x-device-link :device="$link->remoteDevice" />
                    <br />{{$link->remoteDevice->hardware}}
                @else
                    {{$link->remote_hostname}}
                    <br />{{$link->remote_platform}}
                @endif
                @if($link->protocol === 'fdb' && ! $link->remote_port_id)
                    <br /><small>FDB-inferred endpoint; not necessarily directly connected</small>
                @endif
                </td>
                <td>
                @if($link->remotePort)
                    <x-port-link :port="$link->remotePort" />
                    <br />{{$link->remotePort->ifAlias}}
                @elseif($link->protocol === 'fdb' && $link->remote_port)
                    MAC: {{$link->remote_port}}
                @else
                    {{$link->remote_port}}
                @endif
                </td>
                </td>
                <td>{{ strtoupper($link->protocol) }}</td>
            </tr>
@endforeach
        </tbody>
    </table>
@elseif($selection == 'map')
    <div id="netmap"></div>

@push('scripts')
@include('map.partials.vis-popups')
<script>
var network_nodes = new vis.DataSet({queue: {delay: 100}});
var network_edges = new vis.DataSet({queue: {delay: 100}});

$.post( '{{ route('maps.getdevicelinks') }}', {device: {{$device->device_id}}, link_types: @json($link_types)})
    .done(function( data ) {
        var devices = [];
        $.each(data, function( link_id, link ) {
            var this_edge = link['style'];
            this_edge['id'] = link_id;
            this_edge['from'] = link['ldev'];
            this_edge['to'] = link['rdev'];
            this_edge['label'] = link['ifnames'];
            this_edge['port_id'] = link['port_id'];

            network_edges.add(this_edge);
            devices[link['ldev']] = true;
            if (link['endpoint']) {
                network_nodes.add({
                    id: link['rdev'],
                    label: link['endpoint']['label'],
                    title: link['endpoint']['title'],
                    shape: 'ellipse',
                    color: {border: '#8a6d3b', background: '#fff8e5'},
                });
            } else {
                devices[link['rdev']] = true;
            }
        });

        $.post( '{{ route('maps.getdevices') }}', {devices: Object.keys(devices)})
            .done(function( data ) {
                $.each(data, function( dev_id, dev ) {
                    var this_dev = {id: dev_id, label: dev["sname"], shape: "box"};
                    if (dev["style"]) {
                        // Merge the style if it has been defined
                        this_dev = Object.assign(dev["style"], this_dev);
                    }
                    network_nodes.add(this_dev);
                });

                network_nodes.flush();
            });
        network_edges.flush();
    });


var height = $(window).height() - 100;
$('#netmap').height(height + 'px');

// create a network
var container = document.getElementById('netmap');
var options = {{ Js::from($visoptions) }};
var data = {
    nodes: network_nodes,
    edges: network_edges,
    stabilize: true
};

var network = new vis.Network(container, data, options);
visPopups.attach(network, {
    ports: true,
    portUrl: function(edgeId) {
        var edge = network_edges.get(edgeId);
        var portId = edge ? edge['port_id'] : String(edgeId).split('.')[0];
        return route('port.popup', {port: portId, from: '-1d'});
    },
});
network.on('click', function (properties) {
    if (properties.nodes.length > 0 && !String(properties.nodes[0]).startsWith('fdb-endpoint-')) {
       window.location.href = route('device.neighbours', {device: properties.nodes[0], selection: 'map'});
    }
});
</script>
@endpush
@endif
</x-device.page>
@endsection

@section('javascript')
@if($selection == 'map')
    <script src="{{ asset('js/vis-network.min.js') }}"></script>
    <script src="{{ asset('js/vis-data.min.js') }}"></script>
@endif
@endsection
