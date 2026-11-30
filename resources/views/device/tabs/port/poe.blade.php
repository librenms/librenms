@if($power)
    <x-panel :title="__('port.poe.readings')">
        <dl class="tw:flex tw:flex-wrap tw:gap-x-8 tw:gap-y-3 tw:mb-0!">
            <div>
                <dt>{{ __('port.poe.title') }}</dt>
                <dd><x-poe-state :enabled="$power->enabledState()" /></dd>
            </div>
            @if($power->status !== null)
                <div>
                    <dt>{{ __('port.poe.status') }}</dt>
                    <dd>{{ $power->status->label() }}</dd>
                </div>
            @endif
            @foreach($powerColumns as $column => $label)
                @if($power->$column !== null)
                    <div>
                        <dt>{{ __($label) }}</dt>
                        <dd class="tw:tabular-nums"><x-poe-watts :value="$power->$column" /></dd>
                    </div>
                @endif
            @endforeach
        </dl>
    </x-panel>
@endif

@if($hasGraph)
    <x-panel :title="__('port.poe.history')">
        <x-graph-row type="port_poe" :port="$port" columns="responsive" />
    </x-panel>
@endif
