@extends('layouts.librenmsv1')

@section('title', __('Vlans'))

@section('content')
    <div class="container-fluid">
        <template id="vlan-filter-template"><x-filter name="vlans" :fields="$filterFields" :initial="$filter" /></template>
        <x-panel>
            <x-slot:slot class="tw:p-0!">
            <x-tabs>
                <x-tab name="{{ __('Devices') }}">
                    <table id="vlan-devices" class="table table-hover table-condensed table-striped">
                        <thead>
                        <tr>
                            <th data-column-id="device">{{ __('Device') }}</th>
                            <th data-column-id="vlan" data-order="asc">{{ __('VLAN') }}</th>
                            <th data-column-id="ports_count">{{ __('Ports') }}</th>
                            <th data-column-id="name">{{ __('Local Name') }}</th>
                            <th data-column-id="domain" data-visible="false">{{ __('Domain') }}</th>
                            <th data-column-id="type">{{ __('Type') }}</th>
                            <th data-column-id="state" data-formatter="state">{{ __('State') }}</th>
                        </tr>
                        </thead>
                    </table>
                </x-tab>
                <x-tab value="image" name="{{ __('Ports') }}">
                    <table id="vlan-ports" class="table table-hover table-condensed table-striped">
                        <thead>
                        <tr>
                            <th data-column-id="device">{{ __('Device') }}</th>
                            <th data-column-id="port">{{ __('Port') }}</th>
                            <th data-column-id="vlan" data-order="asc">{{ __('VLAN') }}</th>
                            <th data-column-id="untagged">{{ __('Untagged') }}</th>
                            <th data-column-id="state">{{ __('State') }}</th>
                            <th data-column-id="cost">{{ __('Cost') }}</th>
                        </tr>
                        </thead>
                    </table>
                </x-tab>
            </x-tabs>
            </x-slot:slot>
        </x-panel>
    </div>
@endsection

@push('scripts')
    <script>
        var filter = @js($filter);
        var portsGrid;

        const gridTemplates = {
            header: "<div id=\"@{{ctx.id}}\" class=\"@{{css.header}}\"><div class=\"actionBar tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2\"><p class=\"@{{css.actions}}\"></p></div></div>",
            search: ""
        };

        window.addEventListener('tab-change', function (event) {
            const ports = event.detail === 'image';
            if (ports && !portsGrid) { // only load the ports when needed
                portsGrid = $("#vlan-ports").bootgrid({
                    ajax: true,
                    templates: gridTemplates,
                    post: function () {
                        return {filter: filter}
                    },
                    url: "{{ route('table.vlan-ports') }}"
                });
            }
            $(ports ? "#vlan-ports-header .actionBar" : "#vlan-devices-header .actionBar").prepend($filterBar);
        });
        var grid = $("#vlan-devices").bootgrid({
            ajax: true,
            templates: gridTemplates,
            post: function () {
                return {filter: filter}
            },
            url: "{{ route('table.vlan-devices') }}",
            formatters: {
                state: function(column, row) {
                    console.log(column, row);
                    if (row[column.id] === null) {
                        return ''; // VLAN only reported by a port
                    }

                    const isOperational = row[column.id];
                    const statusText = isOperational ? "operational" : "suspended";
                    const cssClass = isOperational ? "text-success" : "text-danger";

                    return `<span class="${cssClass}">${statusText}</span>`;
                }
            }
        });

        const $filterBar = $($('#vlan-filter-template')[0].content.cloneNode(true)).children();
        $("#vlan-devices-header .actionBar").prepend($filterBar);

        $(window).on('filter:apply', function (event) {
            if (event.originalEvent.detail.name === 'vlans') {
                filter = event.originalEvent.detail.filters;
                if (portsGrid) {
                    portsGrid.bootgrid('reload');
                }
                $("#vlan-devices").bootgrid('reload');
            }
        });
    </script>
@endpush
