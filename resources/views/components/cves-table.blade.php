@props([
    'device' => null,
    'filterFields' => [],
    'filter' => [],
])

@php($showDeviceCount = $device === null)
@php($filterName = $device === null ? 'cves' : 'device.cves')

<template id="cves-filter-template"><x-filter :name="$filterName" :fields="$filterFields" :initial="$filter" /></template>
<div class="alert alert-warning">
    <i class="fa-solid fa-flask"></i>
    {{ __('This feature is in beta. Vulnerabilities are matched automatically against the NVD database and may include false positives or miss some issues, so please verify the data here for accuracy before acting on it.') }}
</div>
<x-panel>
    <x-slot:heading class="tw:flex tw:justify-between">
        <h3 class="panel-title">{{ __('Vulnerabilities') }}</h3>
    </x-slot>

    <x-slot:table>
        <div class="table-responsive">
            <table id="cves" class="table table-hover table-condensed table-striped"
                   data-url="{{ route('table.cves') }}" data-export-url="{{ route('table.cves.export') }}">
                <thead>
                <tr>
                    <th data-column-id="cve_id" data-width="140px">{{ __('CVE') }}</th>
                    <th data-column-id="severity" data-width="100px">{{ __('Severity') }}</th>
                    <th data-column-id="cvss_score" data-order="desc" data-width="80px">{{ __('CVSS') }}</th>
                    <th data-column-id="published_at" data-width="120px">{{ __('Published') }}</th>
                    @if($showDeviceCount)
                        <th data-column-id="device_count" data-width="120px">{{ __('Devices Affected') }}</th>
                    @endif
                    <th data-column-id="summary" data-sortable="false" data-width="700px">{{ __('Summary') }}</th>
                </tr>
                </thead>
            </table>
        </div>
    </x-slot:table>
</x-panel>

<style>
    /* Keep the CVE id on one line; let the summary wrap within its column. */
    #cves > tbody > tr > td:first-child { white-space: nowrap; }
    #cves > tbody > tr > td:last-child { white-space: normal; }
</style>

@push('scripts')
<script>
    (function () {
        let filter = @js($filter);
        const deviceId = @js($device?->device_id);
        const grid = bootgridWithExport($("#cves"), {
            ajax: true,
            rowCount: [50, 100, 250, -1],
            templates: {
                header: "<div id=\"@{{ctx.id}}\" class=\"@{{css.header}}\"><div class=\"cves-actionbar tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2\"><p class=\"@{{css.actions}}\"></p></div></div>",
                search: ""
            },
            post: function () {
                return deviceId ? { filter, device: deviceId } : { filter };
            }
        });

        $('#cves-header .cves-actionbar').prepend($('#cves-filter-template')[0].content.cloneNode(true));

        window.addEventListener('filter:apply', function (event) {
            if (event.detail.name === @js($filterName)) {
                filter = event.detail.filters;
                grid.bootgrid('reload');
            }
        });
    })();
</script>
@endpush
