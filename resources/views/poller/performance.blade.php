@extends('poller.index')

@section('title', __('Poller Performance'))

@section('content')

@parent

<x-panel title="{{ __('Total Poller Time') }}">
    <x-graph-row type="global_poller_perf" columns="responsive" legend="yes"></x-graph-row>
</x-panel>

<x-panel>
    <x-slot:heading class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
        <h3 class="panel-title">{{ __('Total Poller Time Per Module') }}</h3>
        <form method="GET" action="{{ route('poller.performance') }}" class="tw:flex tw:gap-2">
            <select name="module" aria-label="{{ __('Module') }}" class="form-control input-sm tw:w-auto" onchange="this.form.submit()">
                <option value="all" @selected($module === 'all')>{{ __('All modules') }}</option>
                @foreach($modules as $name)
                    <option value="{{ $name }}" @selected($module === $name)>{{ $name }}</option>
                @endforeach
            </select>
            <select name="period" aria-label="{{ __('Period') }}" class="form-control input-sm tw:w-auto" onchange="this.form.submit()">
                @foreach($periods as $name)
                    <option value="{{ $name }}" @selected($period === $name)>{{ __("settings.settings.graphs.row.normal.options.$name") }}</option>
                @endforeach
            </select>
        </form>
    </x-slot:heading>
    <x-graph :type="$graph_type" :vars="$graph_vars" :width="(int) session('screen_width', 1000)" :height="250" legend="yes" class="tw:w-full" img-class="tw:w-full tw:h-auto"></x-graph>
</x-panel>

@endsection
