@extends('layouts.librenmsv1')

@section('title', __('VPN Tunnels'))

@section('content')
    <div class="container-fluid">
        <div class="panel panel-default">
            <div class="panel-heading tw:flex tw:flex-wrap tw:gap-x-4">
                <x-option-bar border="none" :name="__('VPN Tunnels')" :options="$status_options" :selected="$status" />
                <x-option-bar border="none" :name="__('Graphs')" :options="$graph_options" :selected="$graph ?? 'none'" />
            </div>
            <x-vpn.tunnel-table :tunnels="$tunnels" :graph="$graph" show-device />
        </div>
    </div>
@endsection
