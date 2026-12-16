@extends('poller.index')

@section('title', __('Pollers'))

@section('content')

@parent

@if( $pollers->isNotEmpty() )
<x-panel title="{{ __('Standard Pollers') }}">
    <div class="table-responsive">
        <table class="table table-striped table-bordered table-hover table-condensed">
            <tr>
                <th>{{ __('Poller Name') }}</th>
                <th>{{ __('Environment') }}</th>
                <th>{{ __('Devices Polled') }}</th>
                <th>{{ __('Total Poll Time') }}</th>
                <th>{{ __('Last Run') }}</th>
                <th>{{ __('Actions') }}</th>
            </tr>
            @foreach($pollers as $poller)
            <tr class="{{ $poller['row_class'] }}" id="row_{{ $poller['id'] }}">
                <td>{{ $poller['poller_name'] }}</td>
                <td>@include('poller.details', ['details' => $poller->poller_details])</td>
                <td>{{ $poller['devices'] }}</td>
                <td>{{ $poller['time_taken'] }} Seconds</td>
                <td>{{ \LibreNMS\Util\Time::format($poller['last_polled'], 'compact') }}</td>
                <td>
                    @can('delete', $poller)
                    @if($poller['long_not_polled'])
                        <button type='button' class='btn btn-danger btn-sm' aria-label={{ __('Delete') }} data-toggle='modal' data-target='#confirm-delete' data-id='{{ $poller['id'] }}' data-pollertype='delete-poller' name='delete-poller'><i class='fa fa-trash' aria-hidden='true'></i></button>
                    @endif
                    @endcan
                </td>
            </tr>
            @endforeach
        </table>
    </div>
</x-panel>
@endif

@if( $poller_cluster->isNotEmpty() )
@php($show_filters = $poller_cluster->count() > 2)
@php($show_group_filter = $cluster_groups->count() > 1)
<div x-data="pollerCluster()">
    <x-panel>
        <x-slot name="heading">
            <div class="tw:flex tw:flex-wrap tw:justify-between tw:items-center tw:gap-3">
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <h3 class="panel-title tw:mr-2">
                        <i class="fa fa-server" aria-hidden="true"></i> {{ __('Poller Cluster Health') }}
                    </h3>
                    @if($show_filters)
                        <button type="button" class="lnms-btn" :class="statusFilter === 'all' ? 'lnms-btn-primary' : 'lnms-btn-default'" @click="statusFilter = 'all'">
                            {{ __('All Nodes') }} <span class="lnms-btn-badge">{{ $poller_cluster->count() }}</span>
                        </button>
                        <button type="button" class="lnms-btn" :class="statusFilter === 'healthy' ? 'lnms-btn-success' : 'lnms-btn-default'" @click="statusFilter = statusFilter === 'healthy' ? 'all' : 'healthy'">
                            <i class="fa fa-check-circle" aria-hidden="true"></i> {{ __('Healthy') }} <span class="lnms-btn-badge">{{ $healthy_count }}</span>
                        </button>
                        @if($poller_cluster->count() > $healthy_count)
                            <button type="button" class="lnms-btn" :class="statusFilter === 'unhealthy' ? 'lnms-btn-danger' : 'lnms-btn-warning'" @click="statusFilter = statusFilter === 'unhealthy' ? 'all' : 'unhealthy'">
                                <i class="fa fa-exclamation-triangle" aria-hidden="true"></i> {{ __('Attention') }} <span class="lnms-btn-badge">{{ $poller_cluster->count() - $healthy_count }}</span>
                            </button>
                        @endif
                    @endif
                </div>

                @if($show_filters || $show_group_filter)
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
                        @if($show_group_filter)
                            <select class="lnms-input tw:w-auto" style="min-width: 180px;" x-model="groupFilter" aria-label="{{ __('Filter by poller group') }}">
                                <option value="all">{{ __('All Poller Groups') }}</option>
                                @foreach($cluster_groups as $group)
                                    <option value="{{ $group['id'] }}">#{{ $group['id'] }} {{ $group['group_name'] }} - {{ $group['devices_count'] }} {{ __('Devices') }}</option>
                                @endforeach
                            </select>
                        @endif
                        @if($show_filters)
                            <input type="text" class="lnms-input tw:w-auto" style="min-width: 240px;" x-model="search" placeholder="{{ __('Search poller name or node ID...') }}" aria-label="{{ __('Search pollers') }}">
                            @if($has_other_stats)
                                <x-toggle size="sm" model="expandAll">{{ __('Show All Jobs') }}</x-toggle>
                            @endif
                        @endif
                    </div>
                @endif
            </div>
        </x-slot>

        <x-slot name="table">
            <div class="table-responsive">
                <table class="table table-bordered table-condensed table-hover poller-cluster-table tw:mb-0 tw:w-full">
                    <thead>
                    <tr>
                        @if($has_other_stats)<th class="tw:w-7"></th>@endif
                        <th>{{ __('Name') }}</th>
                        <th>{{ __('Node ID') }}</th>
                        <th>{{ __('Version') }}</th>
                        <th>{{ __('Environment') }}</th>
                        <th>{{ __('Groups Served') }}</th>
                        <th>{{ __('Last Checkin') }}</th>
                        <th>{{ __('Job') }}</th>
                        <th class="text-center">{{ __('Workers') }}</th>
                        <th class="text-center">{{ __('Devices Actioned') }}<br><small class="text-muted">{{ __('Last Interval') }}</small></th>
                        <th class="text-center">{{ __('Devices Pending') }}</th>
                        <th>{{ __('Worker Seconds') }}<br><small class="text-muted">{{ __('Consumed/Maximum') }}</small></th>
                        @if($can_delete_any)<th class="text-center tw:w-10">{{ __('Actions') }}</th>@endif
                    </tr>
                    </thead>

                    <tbody>
                    @if($show_filters || $show_group_filter)
                        <tr x-show="!hasAnyMatches()" x-cloak>
                            <td colspan="{{ 11 + ($has_other_stats ? 1 : 0) + ($can_delete_any ? 1 : 0) }}" class="text-center text-muted tw:p-4">
                                {{ __('No pollers match your search or filter.') }}
                            </td>
                        </tr>
                    @endif

                    @foreach($poller_cluster as $poller)
                        @php($meta = $cluster_meta[$poller->id])
                        @php($stats = $poller->orderedStats())
                        @php($expandable = $stats->count() > 1)
                        @foreach($stats->isEmpty() ? [null] : $stats as $stat)
                            @php($isPrimary = $loop->first)
                            <tr @if($isPrimary)
                                    @class(['danger' => $meta['rowClass'] === 'danger', 'warning' => $meta['rowClass'] === 'warning', 'tw:cursor-pointer' => $expandable])
                                    x-show="matches({{ $poller->id }})"
                                    @if($expandable) @click="if (!$event.target.closest('button, a')) togglePoller({{ $poller->id }})" @endif
                                @else
                                    x-show="isExpanded({{ $poller->id }}) && matches({{ $poller->id }})" @unless($default_expanded) x-cloak @endunless
                                @endif>
                                @if($isPrimary)
                                    @if($has_other_stats)
                                        <td class="text-center">
                                            @if($expandable)
                                                <button type="button" class="btn btn-default btn-xs" @click="togglePoller({{ $poller->id }})" :aria-expanded="isExpanded({{ $poller->id }})" title="{{ __('Toggle job breakdown') }}">
                                                    <i class="fa" :class="isExpanded({{ $poller->id }}) ? 'fa-chevron-down' : 'fa-chevron-right'" aria-hidden="true"></i>
                                                </button>
                                            @endif
                                        </td>
                                    @endif
                                    <td>
                                        <div class="tw:flex tw:items-center tw:gap-2">
                                            <i class="fa fa-circle text-{{ $meta['rowClass'] }}" aria-hidden="true"></i>
                                            <span class="tw:font-bold">{{ $poller->poller_name }}</span>
                                            @if($poller->master)<span class="label label-primary">master</span>@endif
                                        </div>
                                    </td>
                                    <td @class(['danger' => $poller->node_id == ''])>{{ $poller->node_id }}</td>
                                    <td>{{ $poller->poller_version }}</td>
                                    <td>@include('poller.details', ['details' => $poller->poller_details])</td>
                                    <td>{{ $meta['groupNames'] }}</td>
                                    <td>
                                        <div>{{ \LibreNMS\Util\Time::format($poller->last_report, 'compact') }}</div>
                                        @if($poller->last_report)<small class="text-muted">{{ $poller->last_report->diffForHumans() }}</small>@endif
                                    </td>
                                @else
                                    <td colspan="7"></td>
                                @endif

                                @if($stat)
                                    @php($barClass = $isPrimary ? $meta['rowClass'] : ($stat->isOverloaded() ? 'warning' : 'success'))
                                    <td @class(['text-muted' => ! $isPrimary])>{{ $stat->poller_type }}</td>
                                    <td class="text-center">{{ $stat->workers }}</td>
                                    <td class="text-center">{{ $stat->devices }}</td>
                                    <td class="text-center">{{ $stat->depth }}</td>
                                    <td>
                                        <div class="tw:flex tw:justify-between tw:items-center tw:gap-2 tw:text-xs tw:mb-1">
                                            <span>{{ $stat->worker_seconds }} / {{ $stat->maxSeconds() }}</span>
                                            <strong @class(['text-danger' => $barClass === 'danger', 'text-warning' => $barClass === 'warning'])>{{ $stat->utilizationPercent() }}%</strong>
                                        </div>
                                        <div class="progress tw:mb-0 {{ $isPrimary ? 'tw:h-1.5' : 'tw:h-1' }}">
                                            <div class="progress-bar progress-bar-{{ $barClass }}" role="progressbar" aria-valuenow="{{ $stat->utilizationPercent() }}" aria-valuemin="0" aria-valuemax="100" style="width: {{ min(100, max(1, $stat->utilizationPercent())) }}%;"></div>
                                        </div>
                                    </td>
                                @else
                                    <td colspan="5">
                                        @if($poller->poller_version == \App\Queue\WorkerNode::VERSION && \App\Queue\QueueStatus::showPages())
                                            <a href="{{ route('poller.queues') }}">{{ __('Queue workers share the queues of their poller groups, see Queues') }}</a>
                                        @else
                                            <span class="text-muted">{{ __('No job statistics reported') }}</span>
                                        @endif
                                    </td>
                                @endif

                                @if($can_delete_any)
                                    <td class="text-center">
                                        @if($isPrimary && $meta['canDelete'])
                                            <button type="button" class="btn btn-danger btn-xs" aria-label="{{ __('Delete') }}" data-toggle="modal" data-target="#confirm-delete" data-id="{{ $poller->id }}" data-pollertype="delete-cluster-poller" name="delete-cluster-poller">
                                                <i class="fa fa-trash" aria-hidden="true"></i>
                                            </button>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
        </x-slot>

        <x-slot name="footer">
            <small class="text-muted">
                {{ __('Worker seconds indicates the maximum polling throughput a node can achieve in perfect conditions. If the consumed is close to the maximum, consider adding more threads, or better tuning your groups.') }}<br>
                {{ __('If there are devices pending but consumed worker seconds is low, your hardware is not sufficient for the number of devices and the poller cannot reach maximum throughput.') }}
            </small>
        </x-slot>
    </x-panel>
</div>
@endif

<div class="modal fade" id="confirm-delete" tabindex="-1" role="dialog" aria-labelledby="{{ __('Delete') }}" aria-hidden="true">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-hidden="true">&times;</button>
                <h5 class="modal-title" id="Delete">{{ __('Confirm Delete') }}</h5>
            </div>
            <div class="modal-body">
                <p>{{ __('Please confirm that you would like to delete this poller.') }}</p>
            </div>
            <div class="modal-footer">
                <form role="form" class="remove_token_form">
                    @csrf
                    <button type="button" class="btn btn-default" data-dismiss="modal">{{ __('Cancel') }}</button>
                    <button type="submit" class="btn btn-danger danger" id="poller-removal"
                            data-target="poller-removal">{{ __('Delete') }}
                    </button>
                    <input type="hidden" name="id" id="id" value="">
                    <input type="hidden" name="pollertype" id="pollertype" value="">
                    <input type="hidden" name="confirm" id="confirm" value="yes">
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@push('styles')
<style>
    .poller-cluster-table > tbody > tr > td {
        vertical-align: middle;
    }
</style>
@endpush

@section('scripts')
<script>
    function pollerCluster() {
        return {
            statusFilter: 'all',
            groupFilter: 'all',
            search: '',
            expandAll: {{ Js::from($default_expanded ?? false) }},
            expanded: {},
            pollers: {{ Js::from($cluster_meta ?? []) }},
            init() {
                this.$watch('expandAll', () => { this.expanded = {}; });
            },
            togglePoller(id) {
                this.expanded[id] = !this.isExpanded(id);
            },
            isExpanded(id) {
                return this.expanded[id] ?? this.expandAll;
            },
            matches(id) {
                const p = this.pollers[id];
                if (!p) return false;
                if (this.statusFilter === 'healthy' && p.rowClass !== 'success') return false;
                if (this.statusFilter === 'unhealthy' && p.rowClass === 'success') return false;
                if (this.groupFilter !== 'all' && !p.groupIds.includes(Number(this.groupFilter))) return false;
                const q = this.search.trim().toLowerCase();
                return q === '' || p.name.toLowerCase().includes(q) || p.nodeId.toLowerCase().includes(q);
            },
            hasAnyMatches() {
                return Object.keys(this.pollers).some(id => this.matches(id));
            }
        };
    }

    $('#confirm-delete').on('show.bs.modal', function (e) {
        id = $(e.relatedTarget).data('id');
        pollertype = $(e.relatedTarget).data('pollertype');
        $("#id").val(id);
        $("#pollertype").val(pollertype);
    });

    $('#poller-removal').on("click", function (e) {
        e.preventDefault();
        var id = $("#id").val();
        var pollertype = $("#pollertype").val();
        var url;
        if (pollertype === 'delete-poller') {
            url = route('poller.destroy', {poller: id});
        } else {
            url = route('poller-cluster.destroy', {poller_cluster: id});
        }
        $.ajax({
            type: 'DELETE',
            url: url,
            success: function (result) {
                if (result.status == 0) {
                    toastr.success(result.message);
                    if (pollertype === 'delete-poller') {
                        $("#row_" + id).remove();
                    } else {
                        location.reload();
                    }
                }
                else {
                    toastr.error(result.message);
                }
                $("#confirm-delete").modal('hide');
            },
            error: function () {
                toastr.error('{{ __('An error occurred deleting this poller.') }}');
                $("#confirm-delete").modal('hide');
            }
        });
    });
</script>
@endsection
