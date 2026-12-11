<x-panel>
    <x-slot:slot class="tw:p-0!">
    <table id="ports-nd" class="table table-condensed table-hover table-striped tw:mt-1 tw:mb-0!">
        <thead>
        <tr>
            @empty($port)
            <th data-column-id="interface">Port</th>
            @endempty
            <th data-column-id="mac_address">MAC address</th>
            @config('mac_oui.enabled')
            <th data-column-id="mac_oui" data-sortable="false" data-width="150px" data-visible="false">Vendor</th>
            @endconfig
            <th data-column-id="ipv6_address">IPv6 address</th>
            <th data-column-id="remote_device" data-sortable="false">Remote device</th>
            <th data-column-id="remote_interface" data-sortable="false">Remote interface</th>
        </tr>
        </thead>
    </table>
    </x-slot:slot>
</x-panel>

<script>
    $("#ports-nd").bootgrid({
        ajax: true,
        rowCount: [50, 100, 250],
        post: function () {
            return {
                device_id: @js($device->device_id),
                port_id: @js($port->port_id ?? null),
            };
        },
        url: "{{ route('table.ipv6-nd') }}",
    });
</script>
