<?php

use Illuminate\Support\Facades\Log;
use LibreNMS\Exceptions\JsonAppException;
use LibreNMS\RRD\RrdDefinition;

$name = 'syslog-ng';

try {
    $data = json_app_get($device, $name)['data'];
} catch (JsonAppException $jsonAppException) {
    Log::info("$name:{$jsonAppException->getCode()}:{$jsonAppException->getMessage()}");
    update_application($app, "{$jsonAppException->getCode()}:{$jsonAppException->getMessage()}");

    return;
}

$metrics = [
    'center_queued_processed' => $data['center_queued_processed'],
    'center_received_processed' => $data['center_received_processed'],
];
$app_data = [
    'global' => [],
    'sources' => [],
];

$center_rrd_def = RrdDefinition::make()
    ->addDataset('queued', 'DERIVE', 0)
    ->addDataset('received', 'DERIVE', 0);

$center_fields = [
    'queued' => $data['center_queued_processed'],
    'received' => $data['center_received_processed'],
];

$tags = [
    'name' => $name,
    'app_id' => $app->app_id,
    'rrd_name' => ['app', $name, $app->app_id, 'center'],
    'rrd_def' => $center_rrd_def,
];

app('Datastore')->put($device, 'app', $tags, $center_fields);

$gauge_rrd_def = RrdDefinition::make()
    ->addDataset('max', 'GAUGE', 0)
    ->addDataset('mean', 'GAUGE', 0)
    ->addDataset('median', 'GAUGE', 0)
    ->addDataset('min', 'GAUGE', 0)
    ->addDataset('mode', 'GAUGE', 0)
    ->addDataset('sum', 'GAUGE', 0);

$single_gauge_rrd_def = RrdDefinition::make()
    ->addDataset('data', 'GAUGE', 0);

$gauge = [
    'batch_size_avg',
    'batch_size_max',
    'memory_usage',
    'msg_size_avg',
    'connections',
    'discarded',
    'truncated_bytes',
    'truncated_count',
    'written',
];

$single_gauge = [
    'dropped',
    'processed',
    'queued',
];

$tags['rrd_def'] = $gauge_rrd_def;
foreach ($gauge as $stat) {
    if (! is_null($data['global'][$stat]['max'])) {
        $tags['rrd_name'] = ['app', $name, $app->app_id, 'global_-_' . $stat];
        $stats_fields = [
            'max' => $data['global'][$stat]['max'],
            'mean' => $data['global'][$stat]['mean'],
            'median' => $data['global'][$stat]['median'],
            'min' => $data['global'][$stat]['min'],
            'mode' => $data['global'][$stat]['mode'],
            'sum' => $data['global'][$stat]['sum'],
        ];
        app('Datastore')->put($device, 'app', $tags, $stats_fields);
        foreach ($stats_fields as $sub => $value) {
            $metrics['global_' . $stat . '_' . $sub] = $value;
        }
        $app_data['global'][$stat] = true;
    } else {
        $app_data['global'][$stat] = false;
    }
}

foreach ($single_gauge as $stat) {
    if (! is_null($data['global'][$stat]['max'])) {
        $tags['rrd_name'] = ['app', $name, $app->app_id, 'global_-_' . $stat];
        $stats_fields = [
            'max' => $data['global'][$stat]['max'],
            'mean' => $data['global'][$stat]['mean'],
            'median' => $data['global'][$stat]['median'],
            'min' => $data['global'][$stat]['min'],
            'mode' => $data['global'][$stat]['mode'],
            'sum' => $data['global'][$stat]['sum'],
        ];
        app('Datastore')->put($device, 'app', $tags, $stats_fields);
        foreach ($stats_fields as $sub => $value) {
            $metrics['global_' . $stat . '_' . $sub] = $value;
        }
        $app_data['global'][$stat] = true;
    } else {
        $app_data['global'][$stat] = false;
    }
}

foreach ($data['sources'] as $source_name => $source) {
    $app_data['sources'][$source_name] = [];

    $tags['rrd_def'] = $gauge_rrd_def;
    foreach ($gauge as $stat) {
        if (! is_null($source[$stat]['max'])) {
            $tags['rrd_name'] = ['app', $name, $app->app_id, 'source_-_' . $stat . '_-_' . $source_name];
            $stats_fields = [
                'max' => $source[$stat]['max'],
                'mean' => $source[$stat]['mean'],
                'median' => $source[$stat]['median'],
                'min' => $source[$stat]['min'],
                'mode' => $source[$stat]['mode'],
                'sum' => $source[$stat]['sum'],
            ];
            app('Datastore')->put($device, 'app', $tags, $stats_fields);
            $app_data['sources'][$source_name][$stat] = true;
        } else {
            $app_data['sources'][$source_name][$stat] = false;
        }
    }

    $tags['rrd_def'] = $single_gauge_rrd_def;
    foreach ($single_gauge as $stat) {
        if (! is_null($source[$stat])) {
            $tags['rrd_name'] = ['app', $name, $app->app_id, 'source_-_' . $stat . '_-_' . $source_name];
            $stats_fields = [
                'data' => $source[$stat],
            ];
            app('Datastore')->put($device, 'app', $tags, $stats_fields);
            $app_data['sources'][$source_name][$stat] = true;
        } else {
            $app_data['sources'][$source_name][$stat] = false;
        }
    }
}

$app->data = $app_data;
update_application($app, 'OK', $metrics);
