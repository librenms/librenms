@if($data['portCount'] === 0)
    <x-panel><p class="tw:mb-0!">{{ __('port.poe.no_readings') }}</p></x-panel>
@else
    <x-panel>
        <x-slot:slot class="tw:p-0!">
            <x-poe-summary :summary="$data" :device="$device" />
        </x-slot:slot>
    </x-panel>

    <x-panel>
        <x-slot:table>
            <div class="tw:overflow-x-auto">
                <table class="table table-hover tw:mb-0!">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Port') }}</th>
                            <th scope="col">{{ __('port.poe.title') }}</th>
                            @foreach($data['powerColumns'] as $label)
                                <th scope="col" class="tw:text-right! tw:whitespace-nowrap">{{ __($label) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($data['poePorts'] as $port)
                            <tr>
                                <th scope="row" class="tw:align-middle!">
                                    <a href="{{ route('device.port', ['device' => $device, 'port' => $port, 'view' => 'poe']) }}">{{ $port->getLabel() }}</a>
                                    @if($port->ifAlias)
                                        <div class="tw:font-normal text-muted">{{ $port->ifAlias }}</div>
                                    @endif
                                </th>
                                <td class="tw:align-middle!">
                                    <x-poe-state :enabled="$port->poe->enabledState()" />
                                    @if($port->poe->status && ! in_array($port->poe->status, [\LibreNMS\Enum\PoeStatus::Disabled, \LibreNMS\Enum\PoeStatus::Unknown], true))
                                        <span class="tw:ml-2 text-muted">{{ $port->poe->status->label() }}</span>
                                    @endif
                                </td>
                                @foreach($data['powerColumns'] as $column => $label)
                                    <td class="tw:text-right tw:tabular-nums tw:whitespace-nowrap tw:align-middle! {{ $column === 'consumption_mw' ? 'tw:font-semibold' : '' }}">
                                        <x-poe-watts :value="$port->poe->$column" />
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-slot:table>
    </x-panel>
@endif
