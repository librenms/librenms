@if($total > 0)
    <x-device.overview.panel :title="__('Vulnerabilities')" icon="fa fa-shield" :href="$url">
        <div class="tw:flex tw:flex-wrap tw:gap-3 tw:p-3">
            <a class="lnms-btn lnms-btn-default" href="{{ $url }}">{{ __('Total') }}: <span class="lnms-btn-badge">{{ $total }}</span></a>
            @foreach($severities as $severity)
                <a class="lnms-btn {{ $severity['class'] }}" role="button" href="{{ $url }}">{{ $severity['label'] }}: <span class="lnms-btn-badge">{{ $severity['count'] }}</span></a>
            @endforeach
        </div>
    </x-device.overview.panel>
@endif
