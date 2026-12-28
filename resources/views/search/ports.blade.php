{{-- ports with a matching description and the hosts seen on them, one row per MAC --}}
@php($showVendor = \App\Facades\LibrenmsConfig::get('mac_oui.enabled'))
<div class="panel panel-default tw:rounded-t-none! tw:border-t-0!">
    <x-table class="tw:mb-0">
        <x-slot:head>
            <tr>
                <th>{{ __('search.port_list.port') }}</th>
                <th>{{ __('search.port_list.description') }}</th>
                <th>{{ __('search.port_list.host') }}</th>
                <th>{{ __('search.port_list.mac') }}</th>
                @if($showVendor)
                    <th>{{ __('search.port_list.vendor') }}</th>
                @endif
                <th>{{ __('search.port_list.status') }}</th>
            </tr>
        </x-slot:head>
        <x-slot:body>
            @foreach($ports as $port)
                @php($seen = $hosts[$port->port_id] ?? ['total' => 0, 'hosts' => []])
                @foreach($seen['hosts'] ?: [null] as $host)
                    <tr>
                        @if($loop->first)
                            <td rowspan="{{ $loop->count }}">@include('search.partials.port', ['port' => $port])</td>
                            <td rowspan="{{ $loop->count }}" class="tw:wrap-anywhere" x-html="highlightText(@js($port->getDescription()))">{{ $port->getDescription() }}</td>
                        @endif
                        <td class="tw:whitespace-nowrap">
                            @if($host && $host['ips'])
                                @include('search.partials.ip', ['ip' => $host['ips'][0]])
                                @include('search.partials.more', ['hidden' => count($host['ips']) - 1, 'url' => route('search', ['q' => $host['mac'], 'view' => 'host'])])
                            @else
                                -
                            @endif
                        </td>
                        <td class="tw:whitespace-nowrap">
                            @if($host)
                                @include('search.partials.mac', ['mac' => $host['mac'], 'hideVendor' => true])
                                @if($loop->last)
                                    @include('search.partials.more', ['hidden' => $seen['total'] - $loop->count, 'url' => route('search', ['q' => '', 'filter' => ['port_id' => ['eq' => $port->port_id]]])])
                                @endif
                            @else
                                -
                            @endif
                        </td>
                        @if($showVendor)
                            <td>{{ ($host ? \LibreNMS\Util\Mac::parse($host['mac'])->vendor() : '') ?: '-' }}</td>
                        @endif
                        @if($loop->first)
                            <td rowspan="{{ $loop->count }}">{{ \App\Http\Controllers\Search\PortDescriptionQuery::status($port) ?: '-' }}</td>
                        @endif
                    </tr>
                @endforeach
            @endforeach
        </x-slot:body>
    </x-table>
    @if($ports->hasPages())
        <div class="tw:m-3">{{ $ports->links('pagination::tailwind') }}</div>
    @endif
</div>
