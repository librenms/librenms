@props(['summary'])

<div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3 tw:p-3">
    @if($summary['totalDraw'] !== null)
        <div class="tw:me-2">
            <div class="tw:text-sm text-muted">{{ __('port.poe.reported_draw') }}</div>
            <div class="tw:text-2xl tw:font-semibold tw:tabular-nums"><x-poe-watts :value="$summary['totalDraw']" /></div>
            <small class="text-muted">{{ trans_choice('port.poe.reporting_draw', $summary['reportingDraw']) }}</small>
        </div>
    @endif

    @foreach([
        [$summary['enabledCount'], true],
        [$summary['disabledCount'], false],
        [$summary['unknownCount'], null],
    ] as [$count, $enabled])
        @if($enabled !== null || $count > 0)
            <x-poe-state :enabled="$enabled" :count="$count" />
        @endif
    @endforeach
</div>
