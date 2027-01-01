{{-- $rows: display ready rows from LibreNMS\Applications\Haproxy::statusRow() --}}
@php($columns = [__('Type'), __('Name'), __('Status'), __('Mode'), __('Check'), __('Check Description'), __('Check Health'), __('Weight'), __('Last Change'), __('Last Session')])
<x-panel :title="__('Status')">
    <x-slot:table>
        <x-table :columns="$columns" :rows="$rows" :empty="__('No data')" striped>
            <x-slot:body>
                @foreach($rows as $row)
                    <tr>
                        <td>{{ $row['type'] }}</td>
                        <td>
                            @if($row['url'])
                                <a href="{{ $row['url'] }}">{{ $row['name'] }}</a>
                            @else
                                {{ $row['name'] }}
                            @endif
                        </td>
                        <td><span class="label {{ $row['statusClass'] }}">{{ $row['status'] }}</span></td>
                        <td>{{ $row['mode'] }}</td>
                        <td>{{ $row['check'] }}</td>
                        <td>{{ $row['checkDescription'] }}</td>
                        <td>{{ $row['checkHealth'] }}</td>
                        <td>{{ $row['weight'] }}</td>
                        <td>{{ $row['lastChange'] }}</td>
                        <td>{{ $row['lastSession'] }}</td>
                    </tr>
                @endforeach
            </x-slot:body>
        </x-table>
    </x-slot:table>
</x-panel>
