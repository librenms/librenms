@php
    $noDataLabel = __('No data');
    $noOutageLabel = __('No outage');
    $tooltipDays = array_map(
        static fn (array $day): array => [
            'date' => $day['date'],
            'outages' => $day['outages'],
        ],
        $availability['days']
    );
@endphp
<x-device.overview.panel :title="__('Availability (90 days)')" icon="fa fa-check-circle">
    <div class="tw:p-3"
         x-data="{
            days: @js($tooltipDays),
            noDataLabel: @js($noDataLabel),
            noOutageLabel: @js($noOutageLabel),
            activeIndex: null,
            activeEl: null,
            x: 0,
            y: 0,
            show(index, el) {
                this.activeIndex = index;
                this.activeEl = el;
                this.place();
            },
            hide() {
                this.activeIndex = null;
                this.activeEl = null;
            },
            place() {
                if (!this.activeEl) {
                    return;
                }
                const rect = this.activeEl.getBoundingClientRect();
                this.x = rect.left + rect.width / 2;
                this.y = rect.top;
                this.$nextTick(() => {
                    const width = this.$refs.tip?.offsetWidth || 0;
                    const padding = 8;
                    this.x = Math.max(padding + width / 2, Math.min(window.innerWidth - padding - width / 2, this.x));
                });
            }
         }"
         @scroll.window="activeIndex !== null && place()"
         @resize.window="activeIndex !== null && place()">
        <div class="tw:flex tw:items-center tw:gap-px" @mouseleave="hide()">
            @foreach($availability['days'] as $index => $day)
                <div @mouseenter="show({{ $index }}, $el)"
                     class="tw:relative tw:h-10 tw:flex-1 tw:cursor-pointer tw:rounded-sm {{ $day['color'] }}"></div>
            @endforeach
        </div>
        <div x-ref="tip" x-show="activeIndex !== null" x-cloak
             :style="`left:${x}px; top:${y - 8}px; transform:translate(-50%, -100%);`"
             class="tw:pointer-events-none tw:fixed tw:z-9999 tw:min-w-70 tw:whitespace-nowrap tw:rounded tw:border tw:border-gray-300 tw:bg-white tw:px-4 tw:py-3 tw:shadow-md">
            <template x-if="activeIndex !== null">
                <div>
                    <div class="tw:mb-1 tw:font-bold tw:text-gray-800" x-text="days[activeIndex].date"></div>
                    <template x-if="days[activeIndex].outages === null">
                        <div class="tw:text-gray-400" x-text="noDataLabel"></div>
                    </template>
                    <template x-if="days[activeIndex].outages !== null && days[activeIndex].outages.length === 0">
                        <div class="tw:text-green-600" x-text="noOutageLabel"></div>
                    </template>
                    <template x-if="days[activeIndex].outages !== null && days[activeIndex].outages.length > 0">
                        <div>
                            <template x-for="(outage, idx) in days[activeIndex].outages" :key="idx">
                                <div class="tw:text-red-500" x-text="outage"></div>
                            </template>
                        </div>
                    </template>
                </div>
            </template>
        </div>
        <div class="tw:mt-1 tw:flex tw:justify-between tw:text-sm tw:text-gray-400">
            <span>{{ __('90 days ago') }}</span>
            <strong class="{{ $availability['totalColor'] }}">{{ $availability['total'] }}% {{ __('uptime') }}</strong>
            <span>{{ __('Today') }}</span>
        </div>
    </div>
</x-device.overview.panel>
