@extends('layouts.librenmsv1')

@section('content')
    <x-device.page :device="$device">
        <x-option-bar :name="__('Graphs')" :options="$graph_options" :selected="$graph ?? 'none'" />

        <x-panel>
            <x-vpn.tunnel-table :tunnels="$tunnels" :graph="$graph" />
        </x-panel>
    </x-device.page>
@endsection
