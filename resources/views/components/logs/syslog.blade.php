@props([
    'device' => null,
    'filterName',
    'filter' => [],
    'filterFields' => [],
    'from' => '',
    'to' => '',
    'perPage' => 50,
    'today' => null,
    'rememberRange' => false,
])

<x-panel title="{{ __('Syslog') }}">
    <x-slot:table>
        <div class="table-responsive">
            <table id="syslog" class="table table-hover table-condensed table-striped" data-url="{{ route('table.syslog') }}">
                <thead>
                <tr>
                    <th data-column-id="label" data-sortable="false"></th>
                    <th data-column-id="timestamp" data-order="desc">{{ __('Timestamp') }}</th>
                    <th data-column-id="level">{{ __('Level') }}</th>
                    <th data-column-id="device_id">{{ __('device.attributes.hostname') }}</th>
                    <th data-column-id="program">{{ __('Program') }}</th>
                    <th data-column-id="msg">{{ __('Message') }}</th>
                    <th data-column-id="priority">{{ __('Priority') }}</th>
                </tr>
                </thead>
            </table>
        </div>
    </x-slot:table>
</x-panel>

<template id="syslog-filter">
    <x-filter :name="$filterName" :fields="$filterFields" :initial="$filter" />
</template>

<template id="syslog-range">
    <x-date-range-picker :start="$from" :end="$to" :reload="! $rememberRange" :today="$today" class="form-control tw:min-w-64" />
</template>

@push('scripts')
<script>
    (function () {
        let filter = @js($filter);
        let from = @js($from);
@if($today && ! session('preferences.timezone_static'))
        from = Math.floor(new Date().setHours(0, 0, 0, 0) / 1000); // the session may not have the timezone of the browser yet
@endif
        let perPage = @js($perPage);
        const lastSaves = {};
        // one at a time for each preference, so the last choice is the one that stays
        const savePreference = function (pref, value) {
            const save = () => $.ajax({url: @js(route('preferences.store')), type: 'POST', data: {pref: pref, value: value}});

            return lastSaves[pref] = $.when(lastSaves[pref]).then(save, save);
        };
        let lastSelection = 0;
        // a slow save must not keep the page from opening, or replace a range selected after it
        const saveThenOpen = function (pref, value, open) {
            const selection = ++lastSelection;
            savePreference(pref, value);
            Promise.race([
                Promise.allSettled(Object.values(lastSaves)),
                new Promise((resolve) => setTimeout(resolve, 5000)),
            ]).then(() => selection === lastSelection && open());
        };

        $("#syslog").on('initialize.rs.jquery.bootgrid', function () {
            $(this).data('.rs.jquery.bootgrid').rowCount = perPage;
        }).on('load.rs.jquery.bootgrid', function () {
            const selected = $(this).bootgrid('getRowCount');
            if (selected === perPage) {
                return;
            }

            perPage = selected;
            // all can be too much to load on every visit
            if (perPage !== -1) {
                savePreference('syslog_per_page', perPage)
                    .fail((xhr) => toastr.error(xhr.responseJSON?.message ?? @js(__('Request failed'))));
            }
        });

        const grid = $("#syslog").bootgrid({
            ajax: true,
            rowCount: [50, 100, 250, 500, -1],
            templates: {
                header: "<div id=\"@{{ctx.id}}\" class=\"@{{css.header}}\"><div class=\"syslog-actionbar tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2\"><div class=\"syslog-filter\"></div><div class=\"tw:flex tw:items-center tw:gap-2\"><div class=\"syslog-range\"></div><p class=\"@{{css.actions}}\"></p></div></div></div>",
                search: "" // replaced by the filter bar
            },
            labels: {
                infos: "Showing @{{ctx.start}} to @{{ctx.end}}"
            },
            post: function () {
                return {
                    device: @js($device?->device_id),
                    from: from,
                    to: @js($to),
                    filter: filter,
                };
            }
        });

        $('.syslog-filter').append(document.getElementById('syslog-filter').content.cloneNode(true));
        const range = document.getElementById('syslog-range').content.cloneNode(true);
        range.querySelector('[data-start]').dataset.start = from;
        $('.syslog-range').append(range);

        $(window).on('filter:apply', function (event) {
            const { name, filters, initial } = event.originalEvent.detail;
            if (!initial && name === @js($filterName)) {
                filter = filters;
                grid.bootgrid('reload');
            }
        });

        $('.syslog-range').on('date-range-today', function () {
            const url = new URL(window.location.href);
            url.searchParams.set('from', 'today');
            url.searchParams.delete('to');
            const open = () => window.location.href = url.toString();
            @js($rememberRange) ? saveThenOpen('syslog_from', 'today', open) : open();
        });
@if($rememberRange)

        // dates entered by hand are gone after a refresh
        const pageUrl = new URL(window.location.href);
        if (['from', 'to'].some((name) => /^\d+$/.test(pageUrl.searchParams.get(name)))) {
            pageUrl.searchParams.delete('from');
            pageUrl.searchParams.delete('to');
            window.history.replaceState(window.history.state, '', pageUrl);
        }

        // the picker also sends its initial range, wait until that is done
        document.addEventListener('alpine:initialized', () => $('.syslog-range').on('date-range-changed', function (event) {
            const { start, end, relativeStartSeconds } = event.originalEvent.detail;
            const from = relativeStartSeconds ? LibreNMS.Date.toShortOffset(relativeStartSeconds) : (start ? LibreNMS.Date.toUrl(start) : '');
            const to = end ? LibreNMS.Date.toUrl(end) : '';

            const url = new URL(window.location.href);
            url.searchParams.set('from', from);
            url.searchParams.set('to', to);
            const open = () => window.location.href = url.toString();

            // only the preset buttons are remembered, clear forgets them
            const enteredByHand = !relativeStartSeconds && (from || to);
            if (enteredByHand) {
                lastSelection++;
                open();
            } else {
                saveThenOpen('syslog_from', from || 'default', open);
            }
        }));
@endif
    })();
</script>
@endpush
