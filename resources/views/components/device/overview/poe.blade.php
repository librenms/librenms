@props(['device', 'summary'])

@if($summary && $summary['portCount'] > 0)
    <x-device.overview.panel :title="__('port.poe.title')" icon="fa fa-bolt"
        :href="route('device.ports', ['device' => $device->device_id, 'view' => 'poe'])">
        <x-poe-summary :summary="$summary" :device="$device" />
    </x-device.overview.panel>
@endif
