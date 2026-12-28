@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
    @unless($data['has_mapping'])
        <div class="alert alert-info">
            {{ __('This device\'s OS is not mapped to an NVD product, so it cannot be scanned for CVEs.') }}
        </div>
    @endunless

    <x-cves-table :device="$device" :filter-fields="$data['filterFields']" :filter="$data['filter']" />
</x-device.page>
@endsection
