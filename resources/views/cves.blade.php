@extends('layouts.librenmsv1')

@section('title', __('Vulnerabilities'))

@section('content')
    <div class="container-fluid">
        <x-cves-table :filter-fields="$filterFields" :filter="$filter" />
    </div>
@endsection
