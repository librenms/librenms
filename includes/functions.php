<?php

/**
 * LibreNMS
 *
 *   This file is part of LibreNMS.
 *
 * @copyright  (C) 2006 - 2012 Adam Armstrong
 */

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\StateTranslation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\Ports\PortFilter;

/**
 * Check if port is valid to poll.
 * Settings: ports.exclude.*, ports.include.*
 *
 * @param  array<string, mixed>  $port
 * @param  array<string, mixed>  $device
 */
function is_port_valid($port, $device): bool
{
    return new PortFilter($device['os'] ?? null)->accepts($port);
}

/**
 * Try to fill in data for ifDescr, ifName, and ifAlias if devices do not provide them.
 * Will not fill ifAlias if the user has overridden it
 * Also trims the data
 *
 * @param  array  $port
 * @param  array  $device
 */
function port_fill_missing_and_trim(&$port, $device): void
{
    $port['ifDescr'] = isset($port['ifDescr']) ? trim($port['ifDescr']) : null;
    $port['ifAlias'] = isset($port['ifAlias']) ? trim($port['ifAlias']) : null;
    $port['ifName'] = isset($port['ifName']) ? trim($port['ifName']) : null;

    // When devices do not provide data, populate with other data if available
    if (! isset($port['ifDescr']) || $port['ifDescr'] == '') {
        $port['ifDescr'] = $port['ifName'];
        Log::debug(' Using ifName as ifDescr');
    }
    if (! isset($port['ifName']) || $port['ifName'] == '') {
        $port['ifName'] = $port['ifDescr'];
        Log::debug(' Using ifDescr as ifName');
    }
    $attrib = DeviceCache::get($device['device_id'] ?? null)->getAttrib('ifName:' . $port['ifName']);
    if (! empty($attrib)) {
        // ifAlias overridden by user, don't update it
        unset($port['ifAlias']);
        Log::debug(' ifAlias overriden by user');
    } elseif (! isset($port['ifAlias']) || $port['ifAlias'] == '') {
        $port['ifAlias'] = $port['ifDescr'];
        Log::debug(' Using ifDescr as ifAlias');
    }
}

/**
 * Create a new state index.  Update translations if $states is given.
 *
 * For for backward compatibility:
 *   Returns null if $states is empty, $state_name already exists, and contains state translations
 *
 * @param  string  $state_name  the unique name for this state translation
 * @param  array  $states  array of states, each must contain keys: descr, graph, value, generic
 */
function create_state_index($state_name, $states = []): void
{
    app('sensor-discovery')->withStateTranslations($state_name, array_map(fn (array $state): StateTranslation => new StateTranslation([
        'state_descr' => $state['descr'],
        'state_value' => $state['value'],
        'state_generic_value' => $state['generic'],
    ]), $states));
}

/**
 * The number of OIDs to request at once from the device's SNMP polling method settings.
 *
 * @param  array  $device
 */
function get_device_oid_limit($device): int
{
    return DeviceCache::get($device['device_id'] ?? null)->polling()->snmp()->maxOid;
}

/**
 * If Distributed, create a lock, then purge the mysql table
 *
 * @param  string  $table
 * @param  string  $sql
 * @return int exit code
 */
function lock_and_purge($table, $sql): int
{
    $purge_name = $table . '_purge';
    $lock = Cache::lock($purge_name, 86000);
    if ($lock->get()) {
        $purge_days = LibrenmsConfig::get($purge_name);

        $name = str_replace('_', ' ', ucfirst($table));
        if (is_numeric($purge_days)) {
            if (DB::table($table)->whereRaw($sql, [$purge_days])->delete()) {
                echo "$name cleared for entries over $purge_days days\n";
            }
        }
        $lock->release();

        return 0;
    }

    return -1;
}

/**
 * If Distributed, create a lock, then purge the mysql table according to the sql query
 *
 * @param  string  $table
 * @param  string  $sql
 * @param  string  $msg
 * @return int exit code
 */
function lock_and_purge_query($table, $sql, $msg): int
{
    $purge_name = $table . '_purge';

    $purge_duration = LibrenmsConfig::get($purge_name);
    if (! is_numeric($purge_duration) || $purge_duration <= 0) {
        return -2;
    }
    $lock = Cache::lock($purge_name, 86000);
    if ($lock->get()) {
        if (DB::statement($sql, [$purge_duration])) {
            printf($msg, $purge_duration);
        }
        $lock->release();

        return 0;
    }

    return -1;
}

/**
 * Read a value from a file or environment variable.
 *
 * @param string $filePath The path to the file containing the value.
 * @param string $envName The name of the environment variable.
 * @param string $defaultValue The default value to use if neither the file nor the environment variable is set.
 */
function read_from_file_or_env(string $filePath, string $envName, string $defaultValue = ''): string
{
    if (strlen($filePath) > 0) {
        // If file was requested, it must exist and be readable, do not fall back to env.
        if (! file_exists($filePath)) {
            Log::warning("File $filePath does not exist.");
            return '';
        }
        if (! is_readable($filePath)) {
            Log::warning("File $filePath is not readable.");
            return '';
        }

        return (string) file_get_contents($filePath);
    }

    return (string) env($envName, $defaultValue);
}
