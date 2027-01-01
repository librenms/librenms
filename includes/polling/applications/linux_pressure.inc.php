<?php

use App\Models\Eventlog;
use Illuminate\Support\Facades\Log;
use LibreNMS\Exceptions\JsonAppException;
use LibreNMS\RRD\RrdDefinition;

$name = 'linux_pressure';

try {
    $returned = json_app_get($device, $name, 1);
} catch (JsonAppException $jsonAppException) {
    Log::info($name . ':' . $jsonAppException->getCode() . ':' . $jsonAppException->getMessage());
    update_application($app, 'ERROR: ' . $jsonAppException->getCode() . ':' . $jsonAppException->getMessage(), []); // Set empty metrics and error message

    return;
}

// avg10, avg60, and avg300 are the percent of that many seconds spent stalled.
// total is a counter of microseconds spent stalled.
$rrd_def = RrdDefinition::make()
    ->addDataset('avg10', 'GAUGE', 0, 100)
    ->addDataset('avg60', 'GAUGE', 0, 100)
    ->addDataset('avg300', 'GAUGE', 0, 100)
    ->addDataset('total', 'DERIVE', 0);

// The system wide pressure and each cgroup are all handled the same, differing
// only in what the RRDs and metrics are named and what averages become metrics.
$pressure_sources = [
    [
        'rrd_prefix' => 'system',
        'metric_prefix' => 'system',
        'cgroup' => null,
        'metric_averages' => ['avg10', 'avg60', 'avg300'],
        'pressure' => $returned['data']['system'] ?? [],
    ],
];

// Only present if the extend is ran with -c or -r.
$cgroups = [];
// real cgroup names keyed by their ID, for the page and graphs to find the RRDs by
$cgroup_ids = [];
foreach ($returned['data']['cgroups'] ?? [] as $cgroup => $cgroup_pressure) {
    // The ID used in RRD names. Rrd::safeName would turn both foo@bar.service and
    // foo_bar.service into foo_bar.service, so instead every byte outside
    // [A-Za-z0-9.,-] is escaped as _XX hex, _ included. This can not collide,
    // is already RRD safe, and never contains the ___ separator.
    // system.slice/getty@tty1.service -> system.slice_2Fgetty_40tty1.service
    $cgroup_id = preg_replace_callback(
        '/[^A-Za-z0-9.,\-]/',
        fn (array $match): string => sprintf('_%02X', ord($match[0])),
        (string) $cgroup
    );

    // The longest RRD a cgroup can have is the one for memory some.
    $longest_rrd_filename = implode('-', ['app', $name, $app->app_id, 'cgroup___' . $cgroup_id . '___memory___some']) . '.rrd';
    if (strlen($longest_rrd_filename) > 255) {
        Log::info($name . ': skipping cgroup "' . $cgroup . '" as the name is too long for a RRD filename');
        continue;
    }

    $cgroups[] = $cgroup;
    $cgroup_ids[$cgroup_id] = $cgroup;
    $pressure_sources[] = [
        'rrd_prefix' => 'cgroup___' . $cgroup_id,
        'metric_prefix' => 'cgroup_' . $cgroup,
        // just avg300 so a pile of cgroups does not turn into a even bigger pile of metrics
        'cgroup' => $cgroup,
        'metric_averages' => ['avg300'],
        'pressure' => $cgroup_pressure,
    ];
}

$metrics = [];

// The latest averages, saved to $app->data for the overview table. Keyed by
// "$resource_$stall_type", such as cpu_some, each holding avg10, avg60, and avg300.
$system_pressure = [];
$cgroup_pressure = [];

// One RRD per resource and stall type as not every kernel reports all of them.
// irq requires 6.1+ and only has full, while cpu only has full on 5.13+.
foreach ($pressure_sources as $pressure_source) {
    foreach (['cpu', 'io', 'memory', 'irq'] as $resource) {
        foreach (['some', 'full'] as $stall_type) {
            $pressure = $pressure_source['pressure'][$resource][$stall_type] ?? null;
            if (! is_array($pressure)) {
                continue;
            }

            $fields = [
                'avg10' => $pressure['avg10'] ?? null,
                'avg60' => $pressure['avg60'] ?? null,
                'avg300' => $pressure['avg300'] ?? null,
                'total' => $pressure['total'] ?? null,
            ];

            $rrd_name = ['app', $name, $app->app_id, $pressure_source['rrd_prefix'] . '___' . $resource . '___' . $stall_type];
            // resource, stall_type, source, and cgroup keep each RRD a separate series for the
            // backends that build series from the tags, such as InfluxDB, instead of the RRD name
            $tags = [
                'name' => $name,
                'app_id' => $app->app_id,
                'resource' => $resource,
                'stall_type' => $stall_type,
                'source' => $pressure_source['cgroup'] === null ? 'system' : 'cgroup',
                'rrd_def' => $rrd_def,
                'rrd_name' => $rrd_name,
            ];
            if ($pressure_source['cgroup'] !== null) {
                $tags['cgroup'] = $pressure_source['cgroup'];
            }
            app('Datastore')->put($device, 'app', $tags, $fields);

            $latest_averages = [
                'avg10' => $fields['avg10'],
                'avg60' => $fields['avg60'],
                'avg300' => $fields['avg300'],
            ];
            if ($pressure_source['cgroup'] === null) {
                $system_pressure[$resource . '_' . $stall_type] = $latest_averages;
            } else {
                $cgroup_pressure[$pressure_source['cgroup']][$resource . '_' . $stall_type] = $latest_averages;
            }

            // total is left out as a raw counter is of no use for alerting
            foreach ($pressure_source['metric_averages'] as $average) {
                $metric_name = $pressure_source['metric_prefix'] . '_' . $resource . '_' . $stall_type . '_' . $average;
                // application_metrics.metric is a varchar(64), which a long cgroup name will not fit in
                if (strlen($metric_name) <= 64) {
                    $metrics[$metric_name] = $fields[$average];
                }
            }
        }
    }
}

// log any cgroups that have showed up or gone away since the last poll
sort($cgroups);
$old_cgroups = $app->data['cgroups'] ?? [];
$added_cgroups = array_diff($cgroups, $old_cgroups);
$removed_cgroups = array_diff($old_cgroups, $cgroups);
if (count($added_cgroups) > 0 || count($removed_cgroups) > 0) {
    $log_message = 'Linux Pressure Cgroup Change:';
    $log_message .= count($added_cgroups) > 0 ? ' Added ' . implode(',', $added_cgroups) : '';
    $log_message .= count($removed_cgroups) > 0 ? ' Removed ' . implode(',', $removed_cgroups) : '';
    Eventlog::log($log_message, $device['device_id'], 'application');
}

$app->data = [
    'cgroups' => $cgroups,
    'cgroup_ids' => $cgroup_ids,
    'system_pressure' => $system_pressure,
    'cgroup_pressure' => $cgroup_pressure,
];

update_application($app, 'OK', $metrics);
