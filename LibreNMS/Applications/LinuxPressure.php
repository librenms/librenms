<?php

namespace LibreNMS\Applications;

use App\Facades\Rrd;
use App\Models\Application;
use LibreNMS\Data\Store\Rrd as RrdStore;

class LinuxPressure extends ApplicationDefinition
{
    public const string TYPE = 'linux_pressure';
    protected const ?string DOCS = 'Linux Pressure';

    protected const array GRAPHS = [
        'cpu' => 'CPU Pressure',
        'io' => 'IO Pressure',
        'memory' => 'Memory Pressure',
        'irq' => 'IRQ Pressure',
        'stall_time' => 'Stall Time',
    ];

    /**
     * Every resource and stall type the kernel can report, in display order, keyed
     * the same as the latest averages the poller saves to $application->data.
     *
     * @var array<string, array{resource: string, stall_type: string, label: string}>
     */
    private const array PRESSURE_TYPES = [
        'cpu_some' => ['resource' => 'cpu', 'stall_type' => 'some', 'label' => 'CPU some'],
        'cpu_full' => ['resource' => 'cpu', 'stall_type' => 'full', 'label' => 'CPU full'],
        'io_some' => ['resource' => 'io', 'stall_type' => 'some', 'label' => 'IO some'],
        'io_full' => ['resource' => 'io', 'stall_type' => 'full', 'label' => 'IO full'],
        'memory_some' => ['resource' => 'memory', 'stall_type' => 'some', 'label' => 'Memory some'],
        'memory_full' => ['resource' => 'memory', 'stall_type' => 'full', 'label' => 'Memory full'],
        'irq_full' => ['resource' => 'irq', 'stall_type' => 'full', 'label' => 'IRQ full'],
    ];

    private const array AVERAGES = ['avg10', 'avg60', 'avg300'];

    /**
     * Picks one of four views from the request options and builds it.
     *
     * - pressure :: the per resource graphs for the system or the selected cgroup, the default
     * - resources :: the resources graphed against each other, for the system or the selected cgroup
     * - overview :: a table of the latest averages for the system and every cgroup
     * - compare :: one pressure type graphed across every cgroup, picked by the compare option
     *
     * Cgroup names have slashes in them, so the RRD safe form of the name is what is
     * used in the cgroup option and the real name is only used as the label.
     */
    protected function buildDevicePage(ApplicationPage $page, Application $application): void
    {
        $data = $application->data ?? [];

        $cgroupLabels = [];
        foreach ($data['cgroups'] ?? [] as $cgroup) {
            $cgroupLabels[RrdStore::safeName($cgroup)] = $cgroup;
        }
        $hasCgroups = $cgroupLabels !== [];

        $compareTypes = $this->compareTypes($data['cgroup_pressure'] ?? []);

        $selectedCgroup = $page->option('cgroup');
        if ($selectedCgroup !== null && ! isset($cgroupLabels[$selectedCgroup])) {
            $selectedCgroup = null;
        }

        $compareKey = $page->option('compare');
        $requestedView = $page->option('view');
        if ($hasCgroups && $compareKey !== null && isset($compareTypes[$compareKey])) {
            $view = 'compare';
        } elseif ($requestedView === 'resources' || ($hasCgroups && $requestedView === 'overview')) {
            $view = $requestedView;
        } else {
            $view = 'pressure';
        }

        $viewChoices = ['' => 'Pressure', 'resources' => 'Resources'];
        if ($hasCgroups) {
            $viewChoices['overview'] = 'Overview';
        }
        $viewSelected = match ($view) {
            'pressure' => '',
            'compare' => false,
            default => $view,
        };
        $page->addFilter('View', 'view', $viewChoices, $viewSelected, ['cgroup' => $selectedCgroup]);

        if ($hasCgroups) {
            $page->addFilter('Compare', 'compare', array_map(fn (array $type): string => $type['label'], $compareTypes), $view === 'compare' ? $compareKey : false);

            // picking a cgroup stays on the resources view when already on it
            $cgroupSelected = in_array($view, ['pressure', 'resources']) ? $selectedCgroup : false;
            $page->addFilter('Cgroups', 'cgroup', ['' => 'System'] + $cgroupLabels, $cgroupSelected, ['view' => $view === 'resources' ? 'resources' : null]);
        }

        match ($view) {
            'overview' => $this->overviewTable($page, $application, $cgroupLabels, $compareTypes),
            'compare' => $this->compareGraphs($page, $application, $compareTypes[$compareKey]),
            'resources' => $this->resourceGraphs($page, $application, $selectedCgroup),
            default => $this->pressureGraphs($page, $application, $selectedCgroup),
        };
    }

    /**
     * Finds the pressure types worth offering to compare across cgroups.
     *
     * @param  array<string, array<string, mixed>>  $cgroupPressure  latest averages from $application->data['cgroup_pressure'],
     *                                                               keyed by cgroup then pressure type, such as
     *                                                               ['system.slice/cron.service' => ['cpu_some' => ['avg10' => 0.5, ...]]]
     * @return array<string, array{resource: string, stall_type: string, label: string}> the subset of PRESSURE_TYPES
     *                                                                                   at least one cgroup reports, or all of them
     *                                                                                   if none do, as data from before the averages
     *                                                                                   were saved has none
     */
    private function compareTypes(array $cgroupPressure): array
    {
        $compareTypes = array_filter(self::PRESSURE_TYPES, function (string $pressureKey) use ($cgroupPressure): bool {
            foreach ($cgroupPressure as $pressure) {
                if (isset($pressure[$pressureKey])) {
                    return true;
                }
            }

            return false;
        }, ARRAY_FILTER_USE_KEY);

        return $compareTypes === [] ? self::PRESSURE_TYPES : $compareTypes;
    }

    /**
     * Adds one table with a row for the system wide pressure and one per cgroup, with
     * avg10, avg60, and avg300 columns for each pressure type. Missing values show as '-'.
     *
     * @param  array<string, string>  $cgroupLabels  real cgroup names keyed by their RRD safe name
     * @param  array<string, array{resource: string, stall_type: string, label: string}>  $compareTypes  pressure types to make columns for
     */
    private function overviewTable(ApplicationPage $page, Application $application, array $cgroupLabels, array $compareTypes): void
    {
        $headers = ['Cgroup'];
        foreach ($compareTypes as $type) {
            foreach (self::AVERAGES as $average) {
                $headers[] = $type['label'] . ' ' . $average;
            }
        }

        $rowSources = [
            ['label' => 'System', 'url' => $application->deviceAppsUrl(), 'pressure' => $application->data['system_pressure'] ?? []],
        ];
        foreach ($cgroupLabels as $safeCgroup => $cgroup) {
            $rowSources[] = [
                'label' => $cgroup,
                'url' => $application->deviceAppsUrl(['cgroup' => $safeCgroup]),
                'pressure' => $application->data['cgroup_pressure'][$cgroup] ?? [],
            ];
        }

        $rows = [];
        foreach ($rowSources as $rowSource) {
            $row = [view('apps.peer-link', ['label' => $rowSource['label'], 'url' => $rowSource['url']])];
            foreach (array_keys($compareTypes) as $pressureKey) {
                foreach (self::AVERAGES as $average) {
                    $value = $rowSource['pressure'][$pressureKey][$average] ?? null;
                    $row[] = is_numeric($value) ? number_format((float) $value, 2) : '-';
                }
            }
            $rows[] = $row;
        }

        $page->addTable('Percent Stalled', $headers, $rows);
    }

    /**
     * Adds a graph for stall time and each average, each with a line per cgroup.
     *
     * @param  array{resource: string, stall_type: string, label: string}  $compareType  the pressure type to compare
     */
    private function compareGraphs(ApplicationPage $page, Application $application, array $compareType): void
    {
        $averageTitles = [
            'total' => 'Stall Time',
            'avg10' => 'Percent Stalled, avg10',
            'avg60' => 'Percent Stalled, avg60',
            'avg300' => 'Percent Stalled, avg300',
        ];
        foreach ($averageTitles as $average => $averageTitle) {
            $page->addGraph($compareType['label'] . ' ' . $averageTitle, $this->graphType('cgroups'), [
                'id' => $application->app_id,
                'resource' => $compareType['resource'],
                'stall_type' => $compareType['stall_type'],
                'average' => $average,
            ]);
        }
    }

    /**
     * Adds a graph per stall type and average, each with a line per resource.
     *
     * @param  ?string  $selectedCgroup  RRD safe cgroup name, or null for the system wide pressure
     */
    private function resourceGraphs(ApplicationPage $page, Application $application, ?string $selectedCgroup): void
    {
        foreach (['some', 'full'] as $stallType) {
            foreach (self::AVERAGES as $average) {
                $page->addGraph(ucfirst($stallType) . ' ' . $average, $this->graphType('resources'), [
                    'id' => $application->app_id,
                    'stall_type' => $stallType,
                    'average' => $average,
                    'cgroup' => $selectedCgroup,
                ]);
            }
        }
    }

    /**
     * Adds the per resource graphs. IRQ is left out when its RRD does not exist, as only
     * 6.1+ kernels with CONFIG_IRQ_TIME_ACCOUNTING report it.
     *
     * @param  ?string  $selectedCgroup  RRD safe cgroup name, or null for the system wide pressure
     */
    private function pressureGraphs(ApplicationPage $page, Application $application, ?string $selectedCgroup): void
    {
        $graphs = self::GRAPHS;

        $rrdPrefix = $selectedCgroup === null ? 'system' : 'cgroup___' . $selectedCgroup;
        $irqRrd = Rrd::name($application->device->hostname, ['app', self::TYPE, $application->app_id, $rrdPrefix . '___irq___full']);
        if (! Rrd::checkRrdExists($irqRrd)) {
            unset($graphs['irq']);
        }

        $page->addGraphs($graphs, ['cgroup' => $selectedCgroup]);
    }
}
