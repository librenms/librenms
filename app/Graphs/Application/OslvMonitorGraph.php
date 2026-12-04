<?php

namespace App\Graphs\Application;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;
use Illuminate\Support\Str;
use LibreNMS\Interfaces\Data\Graphing\GraphFamily;

/**
 * The stats of the oslv_monitor totals, or of one oslvm when the oslvm parameter names it.
 * Each graph is the unit of its vertical label and the stats it shows, rrd keeps each stat in a file of its own.
 */
class OslvMonitorGraph extends ApplicationGraph implements GraphFamily
{
    private const string PREFIX = 'oslv_monitor_';

    /**
     * The graphs by the subtype after oslv_monitor_: the unit in graph.application.oslv_monitor.units
     * and each stat with its label in graph.application.oslv_monitor.labels, null to show the name of the stat
     *
     * @var array<string, array{string, array<string, string|null>}>
     */
    private const array GRAPHS = [
        'blocks' => ['blocks_per_sec', ['read-blocks' => 'read', 'written-blocks' => 'written']],
        'burst_count' => ['events_per_sec', ['nr_bursts' => 'bursts']],
        'burst_time' => ['secs_per_sec', ['burst-time' => 'burst_time']],
        'bytes_rwd' => ['bytes_per_sec', ['rbytes' => 'read', 'wbytes' => 'write', 'dbytes' => 'discard']],
        'cgroups_mem_misc' => ['bytes', [
            'anon' => null, 'file' => null, 'kernel' => null, 'kernel_stack' => null, 'pagetables' => null, 'sec_pagetables' => null,
            'percpu' => null, 'vmalloc' => null, 'shmem' => null, 'file_mapped' => null, 'file_dirty' => null, 'file_writeback' => null,
            'swapcached' => null, 'anon_thp' => null, 'file_thp' => null, 'shmem_thp' => null, 'inactive_anon' => null, 'active_anon' => null,
            'slab_reclaimable' => null, 'slab_unreclaimable' => null, 'slab' => null,
        ]],
        'cgroups_pg' => ['per_sec', [
            'pgactivate' => null, 'pgdeactivate' => null, 'pglazyfree' => null, 'pglazyfreed' => null, 'pgrefill' => null, 'pgscan' => null,
            'pgscan_direct' => null, 'pgscan_khugepaged' => null, 'pgscan_kswapd' => null, 'pgsteal' => null, 'pgsteal_direct' => null,
            'pgsteal_khugepaged' => null, 'pgsteal_kswapd' => null,
        ]],
        'cgroups_thp_activity' => ['per_sec', ['thp_fault_alloc' => null, 'thp_collapse_alloc' => null, 'thp_swpout' => null, 'thp_swpout_fallback' => null]],
        'cgroups_workingset' => ['per_sec', [
            'workingset_refault_anon' => null, 'workingset_refault_file' => null, 'workingset_activate_anon' => null, 'workingset_activate_file' => null,
            'workingset_restore_anon' => null, 'workingset_restore_file' => null, 'workingset_nodereclaim' => null,
        ]],
        'cgroups_zswap_activity' => ['kbytes', ['zswpin' => null, 'zswpout' => null, 'zswpwb' => null]],
        'cgroups_zswap' => ['bytes', ['zswap' => 'zswap', 'zswapped' => 'zswapped']],
        'cows' => ['cows_per_sec', ['copy-on-write-faults' => 'cow_faults']],
        'cpu_percent' => ['percent', ['percent-cpu' => 'cpu_percent']],
        'etimes' => ['seconds', ['elapsed-times' => 'elapsed_time']],
        'faults' => ['faults_per_sec', ['minor-faults' => 'minor', 'major-faults' => 'major']],
        'mem_percent' => ['percent', ['percent-memory' => 'memory_percent']],
        'ops_rwd' => ['ops_per_sec', ['rios' => 'read', 'wios' => 'write', 'dios' => 'discard']],
        'procs' => ['count', ['procs' => 'processes']],
        'recv_sent_msgs' => ['msgs_per_sec', ['received-messages' => 'received', 'sent-messages' => 'sent']],
        'rss' => ['kbytes', ['rss' => 'rss']],
        // the cgroups backend reports bytes, the others blocks
        'rwd_amount' => ['blocks_per_sec', ['rbytes' => 'read', 'wbytes' => 'write', 'dbytes' => 'discard', 'read-blocks' => 'read', 'written-blocks' => 'written']],
        'signals_taken' => ['signals_per_sec', ['signals-taken' => 'signals']],
        'sizes' => ['kbytes', ['data-size' => 'data', 'stack-size' => 'stack', 'text-size' => 'text']],
        'sock' => ['bytes', ['sock' => null]],
        'swaps' => ['swaps_per_sec', ['swaps' => 'swaps']],
        'switches' => ['switches_per_sec', ['voluntary-context-switches' => 'voluntary', 'involuntary-context-switches' => 'involuntary']],
        'throttled_count' => ['events_per_sec', ['nr_throttled' => 'throttled']],
        'throttled_time' => ['secs_per_sec', ['throttled-time' => 'throttled_time']],
        'time' => ['secs_per_sec', ['cpu-time' => 'cpu', 'system-time' => 'system', 'user-time' => 'user']],
        'vsz' => ['kbytes', ['virtual-size' => 'vsz']],
    ];

    public static function subtypes(): array
    {
        return array_map(fn (string $graph) => self::PREFIX . $graph, array_keys(self::GRAPHS));
    }

    /**
     * The stats of the graph that have a file, those the oslvm does not report are left out
     */
    public function getSeries(): array
    {
        $oslvm = $this->oslvm();
        $metric = $this->metric($oslvm === null ? [] : ['oslvm' => $oslvm]);
        $style = new SeriesStyle(fill: true);

        $series = [];
        foreach (self::GRAPHS[$this->graph()][1] as $stat => $label) {
            $series[$stat] = new DataSeries($metric, $stat, $label === null ? $stat : __('graph.application.oslv_monitor.labels.' . $label), style: $style);
        }

        return $series;
    }

    /**
     * The device, the application, the graph and the oslvm, such as server1::Oslv Monitor Rss::www1
     */
    public function getTitle(): string
    {
        $oslvm = $this->oslvm();

        return parent::getTitle() . ($oslvm === null ? '' : '::' . $oslvm);
    }

    protected function validation(): array
    {
        return [...parent::validation(), 'oslvm' => 'nullable|string'];
    }

    protected function options(): GraphOptions
    {
        $graph = $this->graph();
        $unit = $graph === 'rwd_amount' && ($this->application()->data['backend'] ?? null) === 'cgroups' ? 'bytes_per_sec' : self::GRAPHS[$graph][0];
        $label = __('graph.application.oslv_monitor.units.' . $unit);

        return new GraphOptions(verticalLabel: $label, legendTitle: $label);
    }

    /**
     * The graph of the subtype, such as rss for oslv_monitor_rss
     */
    private function graph(): string
    {
        return Str::after($this->params->subtype, self::PREFIX);
    }

    /**
     * The oslvm to show the stats of, null for the totals
     */
    private function oslvm(): ?string
    {
        $oslvm = $this->params->input->string('oslvm');

        return $oslvm === '' ? null : $oslvm;
    }
}
