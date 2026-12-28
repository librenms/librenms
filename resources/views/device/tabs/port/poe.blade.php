@if($power)
    <x-panel :title="__('port.poe.readings')">
        <dl class="tw:flex tw:flex-wrap tw:gap-x-8 tw:gap-y-3 tw:mb-0!">
            <div>
                <dt>{{ __('port.poe.title') }}</dt>
                <dd><x-poe-state :enabled="$power->enabled" /></dd>
            </div>
            @if($power->status !== null)
                <div>
                    <dt>{{ __('port.poe.status') }}</dt>
                    <dd>{{ $power->status->label() }}</dd>
                </div>
            @endif
            @if($power->class !== null)
                <div>
                    <dt>{{ __('port.poe.class') }}</dt>
                    <dd class="tw:tabular-nums">{{ $power->class }}</dd>
                </div>
            @endif
            @foreach(['consumption', 'available', 'allocated', 'peak'] as $column)
                @if($power->$column !== null)
                    <div>
                        <dt>{{ __("port.poe.$column") }}</dt>
                        <dd class="tw:tabular-nums"><x-poe-watts :value="$power->$column" /></dd>
                    </div>
                @endif
            @endforeach
            @if($voltage)
                <div>
                    <dt>{{ __('port.poe.voltage') }}</dt>
                    <dd class="tw:tabular-nums">{{ $voltage->formatValue() }}</dd>
                </div>
            @endif
        </dl>
    </x-panel>
@endif

@if($hasGraph || $voltage)
    <x-panel :title="__('port.poe.history')">
        @if($hasGraph)
            <x-graph-row type="port_poe" :port="$port" columns="responsive" legend="yes" />
        @endif
        @if($voltage)
            <x-graph-row :type="$voltage->getGraphType()" :vars="['id' => $voltage->sensor_id]" :title="__('port.poe.voltage')" columns="responsive" legend="yes" />
        @endif
    </x-panel>
@endif
