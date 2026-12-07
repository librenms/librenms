<?php

use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Eventlog;
use App\Models\Service;
use LibreNMS\Alert\AlertRules;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\RrdException;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\Clean;
use LibreNMS\Util\IP;

function poll_service($service)
{
    $update = [];
    $old_status = $service['service_status'];
    $service['service_type'] = Clean::fileName($service['service_type']);
    $service['service_ip'] = IP::isValid($service['service_ip']) ? $service['service_ip'] : Clean::fileName($service['service_ip']);
    $service['hostname'] = IP::isValid($service['hostname']) ? $service['hostname'] : Clean::fileName($service['hostname']);
    $service['overwrite_ip'] = IP::isValid($service['overwrite_ip']) ? $service['overwrite_ip'] : Clean::fileName($service['overwrite_ip']);
    $check_cmd = '';
    $check_parser = null;

    // if we have a script for this check, use it.
    $check_script = \LibreNMS\Services::customCheckPath($service['service_type']);
    if (is_file($check_script)) {
        include $check_script;
    }

    // If we do not have a cmd from the check script, build one.
    if ($check_cmd == '') {
        $check_cmd = LibrenmsConfig::get('nagios_plugins') . '/check_' . $service['service_type'] . ' -H ' . ($service['service_ip'] ?: $service['hostname']);
        $check_cmd .= ' ' . $service['service_param'];
    }

    $service_id = $service['service_id'];
    // Some debugging
    d_echo("\nNagios Service - $service_id\n");
    // the check_service function runs $check_cmd through escapeshellcmd, so
    [$new_status, $msg, $perf] = check_service($check_cmd, $check_parser ?? null);
    d_echo("Response: $msg\n");

    // If we have performance data we will store it.
    if (count($perf) > 0) {
        // Yes, We have perf data.
        $rrd_name = ['services', $service_id];

        // Keep the DS in the DB in step with the performance data, graphs take the DS names from it
        $DS = [];
        foreach ($perf as $k => $v) {
            $DS[$k] = ['uom' => $v['uom'], 'full_name' => $v['full_name']];
        }
        d_echo('Service DS: ' . json_encode($DS, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $service_ds = json_encode($DS);
        if ($service['service_ds'] !== $service_ds && service_rrd_matches_ds((string) $service['hostname'], (string) $service['service_ds'], $rrd_name, array_keys($DS))) {
            $update['service_ds'] = $service_ds;
        }

        // rrd definition
        $rrd_def = new RrdDefinition();
        foreach ($perf as $k => $v) {
            if (($v['uom'] == 'c') && ! preg_match('/[Uu]ptime/', (string) $k)) {
                // This is a counter, create the DS as such
                $rrd_def->addDataset($k, 'COUNTER', 0);
            } else {
                // Not a counter, must be a gauge
                $rrd_def->addDataset($k, 'GAUGE', 0);
            }
        }

        // Update data
        $fields = [];
        foreach ($perf as $k => $v) {
            $fields[$k] = $v['value'];
        }

        $tags = ['service_id' => $service_id, 'rrd_name' => $rrd_name, 'rrd_def' => $rrd_def];
        //TODO not sure if we have $device at this point, if we do replace faked $device
        app('Datastore')->put($service, 'services', $tags, $fields);
    }

    if ($old_status != $new_status) {
        // Status has changed, update.
        $update['service_changed'] = time();
        $update['service_status'] = $new_status;
        $update['service_message'] = $msg;

        // TODO: Put the 3 lines below in a function getStatus(int) ?
        $status_text = [0 => 'OK', 1 => 'Warning', 3 => 'Unknown'];
        $old_status_text = $status_text[$old_status] ?? 'Critical';
        $new_status_text = $status_text[$new_status] ?? 'Critical';

        Eventlog::log(
            "Service {$service['service_name']} ({$service['service_type']})' changed status from $old_status_text to $new_status_text - {$service['service_desc']} - $msg",
            $service['device_id'],
            'service',
            Severity::Warning,
            $service['service_id']
        );

        // Run alert rules due to status changed
        $rules = new AlertRules($service['device_id']);
        $rules->run();
    }

    if ($service['service_message'] != $msg) {
        // Message has changed, update.
        $update['service_message'] = $msg;
    }

    if (count($update) > 0) {
        Service::query()->where('service_id', $service['service_id'])->update($update);
    }

    return true;
}

/**
 * The graphs read the data source names from service_ds, they must match the rrd file.
 * The rrd file keeps the names it was created with and values are written to it by position,
 * so when a check renames its performance data, rename the data sources in the file too.
 * Returns false while the file still has other data sources, service_ds is then kept and the rename retried.
 *
 * @param  array<int, string|int>  $rrd_name
 * @param  array<int, string|int>  $new_names
 */
function service_rrd_matches_ds(string $hostname, string $stored, array $rrd_name, array $new_names): bool
{
    $old_names = array_keys(json_decode($stored, true) ?? json_decode(htmlspecialchars_decode($stored), true) ?? []);
    if ($old_names === []) {
        return true;
    }

    if (! Rrd::isEnabled()) {
        return false; // the next poll with rrd renames the data sources in the file
    }

    $rrd = Rrd::name($hostname, $rrd_name);
    try {
        if (! Rrd::checkRrdExists($rrd)) {
            return true; // created with the new names
        }
    } catch (RrdException $e) {
        d_echo('Could not check the rrd file of the service: ' . $e->getMessage() . "\n");

        return false;
    }

    if (count($old_names) !== count($new_names)) {
        d_echo("The rrd file $rrd has other data sources than the performance data, delete it to recreate it\n");

        return false;
    }

    $old_names = array_map(strval(...), $old_names);
    $new_names = array_map(strval(...), $new_names);
    if ($old_names === $new_names) {
        return true;
    }

    foreach ($new_names as $position => $new_name) {
        $old_position = array_search($new_name, $old_names, true);
        if ($old_position !== false && $old_position !== $position) {
            // from the names alone, a file with moved names can't be told from one that was already renamed
            d_echo("The data sources of the rrd file $rrd moved, delete it to recreate it\n");

            return false;
        }
    }

    if (Rrd::renameDataSources($rrd, array_combine($old_names, $new_names))) {
        return true;
    }

    // a previous poll may have renamed the file but not saved service_ds, then the file has the new names
    return Rrd::renameDataSources($rrd, array_combine($new_names, $new_names));
}

function check_service($command, ?callable $parser = null)
{
    // Make our command safe.
    $parts = preg_split('~(?:\'[^\']*\'|"[^"]*")(*SKIP)(*F)|\h+~', trim((string) $command));
    $safe_command = implode(' ', array_map(function ($part) {
        $trimmed = preg_replace('/^(\'(.*)\'|"(.*)")$/', '$2$3', $part);

        return escapeshellarg($trimmed);
    }, $parts));

    d_echo("Request:  $safe_command\n");

    // Run the command and return its response.
    exec('LC_NUMERIC="C" ' . $safe_command, $response_array, $status);

    // exec returns an array, lets implode it back to a string.
    $response_string = implode("\n", $response_array);

    // Split out the response and the performance data.
    [$response, $perf] = explode('|', $response_string, 2) + ['', ''];

    $metrics = \LibreNMS\Services::parsePerfdata($perf);

    if ($parser) {
        $metrics = $parser($response_string, $metrics);
    } elseif (empty($metrics)) {
        $metrics = \LibreNMS\Services::parseStats($response_string);
    }

    return [$status, $response, $metrics];
}
