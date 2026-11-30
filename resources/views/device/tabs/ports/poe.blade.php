@if($data['portCount'] === 0)
    <x-panel><p class="tw:mb-0!">{{ __('port.poe.no_readings') }}</p></x-panel>
@else
    <x-panel>
        <x-slot:slot class="tw:p-0!">
            <x-poe-summary :summary="$data" :device="$device">
                <x-toggle size="sm" :label="__('Graphs')" :checked="$data['graphs']" x-data="{}" x-on:change="
                    const params = new URLSearchParams(window.location.search);
                    $event.target.checked ? params.set('graphs', 1) : params.delete('graphs');
                    window.location.search = params.toString();
                " />
            </x-poe-summary>
        </x-slot:slot>
    </x-panel>

    <div class="tw:pb-4">
        <x-filter name="device.ports" :fields="$data['filterFields']" :initial="$data['filter']" :reload="true"/>
    </div>

    @if($data['supplyVoltages']->isNotEmpty())
        <x-panel :title="__('port.poe.supply_voltage')">
            <dl class="tw:flex tw:flex-wrap tw:gap-x-8 tw:gap-y-3 tw:mb-0!">
                @foreach($data['supplyVoltages'] as $sensor)
                    <div>
                        <dt>{{ $sensor->sensor_descr }}</dt>
                        <dd class="tw:tabular-nums"><x-label :status="$sensor->currentStatus()">{{ $sensor->formatValue() }}</x-label></dd>
                    </div>
                @endforeach
            </dl>
            @if($data['graphs'])
                @foreach($data['supplyVoltages'] as $sensor)
                    <x-graph-row loading="lazy" :type="$sensor->getGraphType()" :vars="['id' => $sensor->sensor_id]" :title="$sensor->sensor_descr" columns="responsive" legend="yes" />
                @endforeach
            @endif
        </x-panel>
    @endif

    <x-panel>
        <x-slot:table>
            <div class="tw:overflow-x-auto">
                <table class="table table-hover tw:mb-0!">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Port') }}</th>
                            <th scope="col">{{ __('port.poe.title') }}</th>
                            @if($data['hasClass'])
                                <th scope="col" class="tw:text-right!">{{ __('port.poe.class') }}</th>
                            @endif
                            @foreach($data['powerColumns'] as $column)
                                <th scope="col" class="tw:text-right! tw:whitespace-nowrap">{{ __("port.poe.$column") }}</th>
                            @endforeach
                            @if($data['voltages']->isNotEmpty())
                                <th scope="col" class="tw:text-right! tw:whitespace-nowrap">{{ __('port.poe.voltage') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($data['poePorts'] as $port)
                            @php($voltage = $data['voltages']->get($port->ifIndex))
                            <tr>
                                <th scope="row" class="tw:align-middle!">
                                    <a href="{{ route('device.port', ['device' => $device, 'port' => $port, 'view' => 'poe']) }}">{{ $port->getLabel() }}</a>
                                    @if($port->ifAlias)
                                        <div class="tw:font-normal text-muted">{{ $port->ifAlias }}</div>
                                    @endif
                                </th>
                                <td class="tw:align-middle!">
                                    <x-poe-state :enabled="$port->poe->enabled" />
                                    @if($port->poe->status && ! in_array($port->poe->status, [\LibreNMS\Enum\PoeStatus::Disabled, \LibreNMS\Enum\PoeStatus::Unknown], true))
                                        <span class="tw:ml-2 text-muted">{{ $port->poe->status->label() }}</span>
                                    @endif
                                </td>
                                @if($data['hasClass'])
                                    <td class="tw:text-right tw:tabular-nums tw:align-middle!">{{ $port->poe->class ?? '—' }}</td>
                                @endif
                                @foreach($data['powerColumns'] as $column)
                                    <td class="tw:text-right tw:tabular-nums tw:whitespace-nowrap tw:align-middle! {{ $column === 'consumption' ? 'tw:font-semibold' : '' }}">
                                        <x-poe-watts :value="$port->poe->$column" />
                                    </td>
                                @endforeach
                                @if($data['voltages']->isNotEmpty())
                                    <td class="tw:text-right tw:tabular-nums tw:whitespace-nowrap tw:align-middle!">{{ $voltage?->formatValue() ?? '—' }}</td>
                                @endif
                            </tr>
                            @if($data['graphs'] && ($port->poe->hasPowerReadings() || $voltage))
                                <tr>
                                    <td colspan="{{ 2 + ($data['hasClass'] ? 1 : 0) + count($data['powerColumns']) + ($data['voltages']->isNotEmpty() ? 1 : 0) }}">
                                        @if($port->poe->hasPowerReadings())
                                            <x-graph-row loading="lazy" type="port_poe" :port="$port" columns="responsive" legend="yes" />
                                        @endif
                                        @if($voltage)
                                            <x-graph-row loading="lazy" :type="$voltage->getGraphType()" :vars="['id' => $voltage->sensor_id]" :title="__('port.poe.voltage')" columns="responsive" legend="yes" />
                                        @endif
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-slot:table>
    </x-panel>
@endif
