@props(['summary', 'device'])

<div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3 tw:p-3">
    @if($summary['totalDraw'] !== null)
        <div class="tw:me-2">
            <div class="tw:text-2xl tw:font-semibold tw:tabular-nums"><x-poe-watts :value="$summary['totalDraw']" /></div>
        </div>
    @endif

    @foreach([
        ['enabled', $summary['enabledCount'], true],
        ['disabled', $summary['disabledCount'], false],
        ['unknown', $summary['unknownCount'], null],
    ] as [$state, $count, $enabled])
        @if($enabled !== null || $count > 0)
            <x-poe-state :enabled="$enabled" :count="$count"
                :href="route('device.ports', ['device' => $device->device_id, 'view' => 'poe', 'filter' => ['poe' => ['eq' => $state]]])" />
        @endif
    @endforeach

    @if($slot->isNotEmpty())
        <div class="tw:ms-auto">{{ $slot }}</div>
    @endif
</div>
