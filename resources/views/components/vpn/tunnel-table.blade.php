@props([
    'tunnels',
    'graph' => null,
    'showDevice' => false,
])
<x-table :rows="$tunnels" :empty="__('No VPN tunnels found.')">
    <x-slot:head>
        <tr>
            @if($showDevice)
                <th>{{ __('Device') }}</th>
            @endif
            <th>{{ __('Name') }}</th>
            <th>{{ __('Local Address') }}</th>
            <th>{{ __('Peer Address') }}</th>
            <th>{{ __('Status') }}</th>
        </tr>
    </x-slot:head>
    <x-slot:body>
        @foreach($tunnels as $tunnel)
            <tr>
                @if($showDevice)
                    <td><x-device-link :device="$tunnel->device" tab="vpn" /></td>
                @endif
                <td class="tw:font-semibold">{{ $tunnel->displayName() }}</td>
                @foreach([[$tunnel->local_addr, $tunnel->local_port], [$tunnel->peer_addr, $tunnel->peer_port]] as [$address, $port])
                    <td>
                        {{ $address ?: '-' }}
                        @if($port)
                            <small class="text-muted">{{ __('Port') }} {{ $port }}</small>
                        @endif
                    </td>
                @endforeach
                <td><x-label :status="$tunnel->tunnel_status->severity()">{{ $tunnel->tunnel_status->label() }}</x-label></td>
            </tr>
            @if($graph)
                <tr>
                    <td colspan="{{ $showDevice ? 5 : 4 }}">
                        <x-graph-row loading="lazy" :device="$tunnel->device" :type="'vpntunnel_' . $graph" :vars="['id' => $tunnel->tunnel_id]" columns="responsive" legend="yes" />
                    </td>
                </tr>
            @endif
        @endforeach
    </x-slot:body>
</x-table>
