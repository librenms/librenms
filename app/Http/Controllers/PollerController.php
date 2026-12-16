<?php

namespace App\Http\Controllers;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Poller;
use App\Models\PollerCluster;
use App\Models\PollerGroup;
use App\View\SettingPresenter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class PollerController extends Controller
{
    public $rrdstep;

    public function __construct()
    {
        $this->rrdstep = LibrenmsConfig::get('rrd.step');
    }

    public function logTab(Request $request): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
    {
        $this->authorize('viewAny', PollerCluster::class);

        return view('poller.log', [
            'current_tab' => 'log',
            'filter' => $request->input('filter', 'active'),
        ]);
    }

    public function groupsTab(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
    {
        $this->authorize('viewAny', PollerGroup::class);

        return view('poller.groups', [
            'current_tab' => 'groups',
            'poller_groups' => PollerGroup::query()->withCount('devices')->get(),
            'default_group_id' => LibrenmsConfig::get('default_poller_group'),
            'ungrouped_count' => Device::where('poller_group', 0)->count(),
        ]);
    }

    public function pollerTab(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
    {
        $this->authorize('viewAny', PollerCluster::class);

        $pollerCluster = PollerCluster::with('stats')->orderBy('poller_name')->get();
        $clusterGroups = $this->clusterGroups($pollerCluster);
        $clusterMeta = $this->clusterMeta($pollerCluster, $clusterGroups);

        return view('poller.poller', [
            'current_tab' => 'poller',
            'pollers' => $this->poller(),
            'poller_cluster' => $pollerCluster,
            'cluster_meta' => $clusterMeta,
            'cluster_groups' => $clusterGroups,
            'healthy_count' => $clusterMeta->where('rowClass', 'success')->count(),
            'has_other_stats' => $pollerCluster->contains(fn (PollerCluster $poller): bool => $poller->stats->count() > 1),
            'default_expanded' => $pollerCluster->count() <= 2,
            'can_delete_any' => $clusterMeta->contains('canDelete', true),
        ]);
    }

    public function settingsTab(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
    {
        $this->authorize('poller.update');
        $pollerClusters = PollerCluster::all()->keyBy('id');

        return view('poller.settings', [
            'current_tab' => 'settings',
            'settings' => $this->pollerSettings($pollerClusters),
            'poller_cluster' => $pollerClusters,
        ]);
    }

    public function performanceTab(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
    {
        $this->authorize('viewAny', PollerCluster::class);

        return view('poller.performance', ['current_tab' => 'performance']);
    }

    protected function pollerStatus($poller, $last)
    {
        $since_last_poll = (int) Carbon::parse($last)->diffInSeconds(null, true);

        $poller->row_class = $this->checkTimeSinceLastPoll($since_last_poll);
        $poller->long_not_polled = $since_last_poll > ($this->rrdstep * 2);

        return $poller;
    }

    private function poller()
    {
        return Poller::query()->orderBy('poller_name')->get()->map(fn ($poller) => $this->pollerStatus($poller, $poller->last_polled));
    }

    /**
     * Presentation and filter metadata for each poller cluster node keyed by id.
     *
     * @param  Collection<int, PollerCluster>  $pollers
     * @param  Collection<int, array{id: int, group_name: string, devices_count: int}>  $clusterGroups
     * @return Collection<int, array{name: string, nodeId: string, rowClass: string, groupIds: list<int>, groupNames: string, canDelete: bool}>
     */
    private function clusterMeta(Collection $pollers, Collection $clusterGroups): Collection
    {
        return $pollers->mapWithKeys(function (PollerCluster $poller) use ($clusterGroups): array {
            $sinceLastReport = (int) Carbon::parse($poller->last_report)->diffInSeconds(null, true);
            $rowClass = $this->checkTimeSinceLastPoll($sinceLastReport);

            if ($rowClass === 'success' && $poller->orderedStats()->first()?->isOverloaded()) {
                $rowClass = 'warning';
            }

            $groupIds = $poller->groupIds();

            return [$poller->id => [
                'name' => (string) $poller->poller_name,
                'nodeId' => (string) $poller->node_id,
                'rowClass' => $rowClass,
                'groupIds' => $groupIds,
                'groupNames' => implode(', ', array_map(
                    fn (int $gid): string => $clusterGroups->get($gid)['group_name'] ?? (string) $gid,
                    $groupIds
                )),
                'canDelete' => $sinceLastReport > ($this->rrdstep * 2) && Gate::allows('delete', $poller),
            ]];
        });
    }

    /**
     * @param  Collection<int, PollerCluster>  $pollerCluster
     * @return Collection<int, array{id: int, group_name: string, devices_count: int}>
     */
    private function clusterGroups(Collection $pollerCluster): Collection
    {
        $usedGroupIds = $pollerCluster->flatMap(fn (PollerCluster $poller): array => $poller->groupIds())->unique()->sort()->values();
        $groups = PollerGroup::query()->whereIn('id', $usedGroupIds)->withCount('devices')->get()->keyBy('id');
        $ungroupedCount = $usedGroupIds->count() > 1 && $usedGroupIds->contains(0) ? Device::where('poller_group', 0)->count() : 0;

        return $usedGroupIds->mapWithKeys(function (int $gid) use ($groups, $ungroupedCount): array {
            $groupModel = $groups->get($gid);

            return [$gid => [
                'id' => $gid,
                'group_name' => $gid === 0 ? (string) __('General') : ($groupModel !== null ? (string) $groupModel->group_name : __('Group') . ' #' . $gid),
                'devices_count' => $gid === 0 ? $ungroupedCount : ($groupModel !== null ? (int) $groupModel->devices_count : 0),
            ]];
        });
    }

    private function checkTimeSinceLastPoll(int $seconds): string
    {
        if ($seconds >= $this->rrdstep) {
            return 'danger';
        }
        if ($seconds >= ($this->rrdstep * 0.95)) {
            return 'warning';
        }

        return 'success';
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function pollerSettings($pollers): Collection
    {
        $groups = PollerGroup::list();

        return $pollers->map(fn (PollerCluster $poller): array => array_map(
            fn (array $setting): array => SettingPresenter::present($setting, 'poller.settings'),
            $poller->configDefinition($groups)
        ));
    }

    /**
     * Remove the specified poller from storage.
     */
    public function destroy(Poller $poller): JsonResponse
    {
        $this->authorize('delete', $poller);

        $id = $poller->id;
        $poller_name = e($poller->poller_name);

        if ($poller->delete()) {
            return response()->json([
                'status' => 0,
                'message' => "Poller: <i>$poller_name ($id), has been deleted.</i>",
            ]);
        }

        return response()->json([
            'status' => 1,
            'message' => "Poller: <i>$poller_name ($id), has NOT been deleted.</i>",
        ]);
    }

    /**
     * Remove the specified poller cluster node from storage.
     */
    public function destroyCluster(PollerCluster $pollerCluster): JsonResponse
    {
        $this->authorize('delete', $pollerCluster);

        $id = $pollerCluster->id;
        $poller_name = e($pollerCluster->poller_name);

        if ($pollerCluster->stats()->delete() !== false && $pollerCluster->delete()) {
            return response()->json([
                'status' => 0,
                'message' => "Poller: <i>$poller_name ($id), has been deleted.</i>",
            ]);
        }

        return response()->json([
            'status' => 1,
            'message' => "Poller: <i>$poller_name ($id), has NOT been deleted.</i>",
        ]);
    }
}
