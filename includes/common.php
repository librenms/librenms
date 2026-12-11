<?php

/*
 * LibreNMS - Common Functions
 *
 * Original Observium version by: Adam Armstrong, Tom Laermans
 * Copyright (c) 2009-2012 Adam Armstrong.
 *
 * Additions for LibreNMS by: Neil Lathwood, Paul Gear, Tim DuFrane
 * Copyright (c) 2014-2015 Neil Lathwood <http://www.lathwood.co.uk>
 * Copyright (c) 2014-2015 Gear Consulting Pty Ltd <http://libertysys.com.au/>
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 */

use App\Facades\LibrenmsConfig;
use LibreNMS\Util\IP;
use LibreNMS\Util\Laravel;

function get_sensor_rrd_name($device, $sensor): array
{
    // For IPMI, sensors tend to change order, and there is no index, so we prefer to use the description as key here.
    if (LibrenmsConfig::getOsSetting($device['os'], 'sensor_descr') || $sensor['poller_type'] == 'ipmi') {
        return ['sensor', $sensor['sensor_class'], $sensor['sensor_type'], $sensor['sensor_descr']];
    }

    return ['sensor', $sensor['sensor_class'], $sensor['sensor_type'], $sensor['sensor_index']];
}

function get_port_rrdfile_path($hostname, $port_id, $suffix = '')
{
    return Rrd::name($hostname, Rrd::portName($port_id, $suffix));
}

/**
 * @deprecated Use DeviceCache::get() and the Device model instead
 */
function device_by_id_cache($device_id)
{
    return DeviceCache::get((int) $device_id)->toArray();
}

/**
 * Output using console color if possible
 *
 * @param  string  $string  the string to print with console color
 * @param  bool  $enabled  if set to false, this function does nothing
 */
function c_echo($string, $enabled = true): void
{
    if (! $enabled) {
        return;
    }

    if (Laravel::isCli()) {
        if (Illuminate\Support\Facades\Facade::getFacadeApplication() !== null) {
            Illuminate\Support\Facades\Log::info($string, ['color' => true, 'nlb' => true]);
        } else {
            // limited functionality for validate.php
            $search = [
                '/%n/',
                '/%g/',
                '/%R/',
                '/%Y/',
                '/%B/',
                '/%((%)|.)/', // anything left over replace with empty string
            ];
            $replace = [
                "\e[0m",
                "\e[32m",
                "\e[1;31m",
                "\e[1;33m",
                "\e[1;34m",
                '',
            ];
            echo preg_replace($search, $replace, $string);
        }
    } else {
        echo preg_replace('/%((%)|.)/', '', $string);
    }
}

/**
 * Convert a MySQL binary v4 (4-byte) or v6 (16-byte) IP address to a printable string.
 *
 * @param  string  $ip  A binary string containing an IP address, as returned from MySQL's INET6_ATON function
 * @return string Empty if not valid.
 */
// Fuction is from https://php.net/manual/en/function.inet-ntop.php
function inet6_ntop($ip): string|false
{
    $l = strlen($ip);
    if ($l === 4 or $l === 16) {
        return inet_ntop(pack('A' . $l, $ip));
    }

    return '';
}

/**
 * If hostname is an ip, use return sysName
 *
 * @param  array  $device  (uses hostname and sysName fields)
 */
function format_hostname($device): string
{
    $hostname = $device['hostname'] ?? 'invalid hostname';
    $hostname_is_ip = IP::isValid($hostname);
    $sysName = empty($device['sysName']) ? $hostname : $device['sysName'];

    return App\View\SimpleTemplate::parse(empty($device['display']) ? LibrenmsConfig::get('device_display_default', '{{ $hostname }}') : $device['display'], [
        'hostname' => $hostname,
        'sysName' => $sysName,
        'sysName_fallback' => $hostname_is_ip ? $sysName : $hostname,
        'ip' => empty($device['overwrite_ip']) ? ($hostname_is_ip ? $device['hostname'] : $device['ip'] ?? '') : $device['overwrite_ip'],
    ]);
}

/**
 * Query all ports of the given device (by ID) and build port array and
 * port association maps for ifIndex, ifName, ifDescr. Query port stats
 * if told to do so, too.
 *
 * @param  int  $device_id  ID of device to query ports for
 * @param  bool  $with_statistics  Query port statistics, too. (optional, default false)
 * @return array<string, mixed[]>
 */
function get_ports_mapped($device_id, $with_statistics = false): array
{
    $ports = [];
    $maps = [
        'ifIndex' => [],
        'ifName' => [],
        'ifDescr' => [],
        'ifAlias' => [],
        'ifAliasFallback' => [],
    ];

    if ($with_statistics) {
        /* ... including any related ports_statistics if requested */
        $query = 'SELECT *, `ports_statistics`.`port_id` AS `ports_statistics_port_id`, `ports`.`port_id` AS `port_id` FROM `ports` LEFT OUTER JOIN `ports_statistics` ON `ports`.`port_id` = `ports_statistics`.`port_id` WHERE `ports`.`device_id` = ? ORDER BY ports.port_id';
    } else {
        /* Query all information available for ports for this device ... */
        $query = 'SELECT * FROM `ports` WHERE `device_id` = ? ORDER BY port_id';
    }

    // Query known ports in order of discovery to make sure the latest
    // discoverd/polled port is in the mapping tables.
    foreach (dbFetchRows($query, [$device_id]) as $port) {
        // Store port information by ports port_id from DB
        $ports[$port['port_id']] = $port;

        // Build maps from ifIndex, ifName, ifDescr, ifAlias to port_id
        $maps['ifIndex'][$port['ifIndex']] = $port['port_id'];
        $maps['ifName'][$port['ifName']] = $port['port_id'];
        $maps['ifDescr'][$port['ifDescr']] = $port['port_id'];
        // A port without an alias of its own stores its ifDescr as ifAlias (see port_fill_missing_and_trim()).
        // Keep those in a separate map so they cannot collide with another port's real alias.
        // Keys are trimmed like the lookup key in get_port_id() (values set through the API are stored as given).
        $alias = trim((string) $port['ifAlias']);
        $descr = trim((string) $port['ifDescr']);
        if ($alias === '' || $alias === $descr) {
            $maps['ifAliasFallback'][$descr] = $port['port_id'];
        } else {
            $maps['ifAlias'][$alias] = $port['port_id'];
        }
    }

    return [
        'ports' => $ports,
        'maps' => $maps,
    ];
}

/**
 * Calculate port_id of given port using given devices port information and port association mode
 *
 * @param  array  $ports_mapped  Port information of device queried by get_ports_mapped()
 * @param  array  $port  Port information as fetched from DB
 * @param  string  $port_association_mode  Port association mode to use for mapping
 * @return int port_id (or Null)
 */
function get_port_id($ports_mapped, $port, $port_association_mode)
{
    // Get port_id according to port_association_mode used for this device
    if (! in_array($port_association_mode, ['ifIndex', 'ifName', 'ifDescr', 'ifAlias'])) {
        return null;
    }

    /*
     * Information an all ports is available through $ports_mapped['ports']
     * This might come in handy sometime in the future to add you nifty new
     * port mapping schema:
     *
     * $ports = $ports_mapped['ports'];
    */
    $maps = $ports_mapped['maps'];

    if ($port_association_mode == 'ifAlias') {
        // Same fallbacks as port_fill_missing_and_trim(), which runs after this lookup:
        // ifDescr defaults to ifName, ifAlias defaults to ifDescr.
        $descr = trim((string) ($port['ifDescr'] ?? ''));
        if ($descr === '') {
            $descr = trim((string) ($port['ifName'] ?? ''));
        }
        $alias = trim((string) ($port['ifAlias'] ?? ''));

        if ($alias === '') {
            return $maps['ifAliasFallback'][$descr] ?? null;
        }

        if ($alias !== $descr) {
            return $maps['ifAlias'][$alias] ?? null;
        }

        // The alias equals ifDescr: it may be a stored fallback restored by an OS hook or a device that copies
        // ifDescr into ifAlias. The port stored under that ifDescr wins; otherwise an explicit alias with the
        // same value (e.g. the port's ifDescr was renamed to its alias).
        return $maps['ifAliasFallback'][$descr] ?? $maps['ifAlias'][$alias] ?? null;
    }

    // get the port association key
    $key = null;
    if (isset($port[$port_association_mode])) {
        $key = $port[$port_association_mode];
    } elseif ($port_association_mode === 'ifName' && isset($port['ifDescr'])) {
        $key = $port['ifDescr']; // port does not have ifName, try ifDescr otherwise ports will break
    }

    return $maps[$port_association_mode][$key] ?? null;
}

/**
 * Converts fahrenheit to celsius (with 2 decimal places)
 * if $scale is not fahrenheit, it assumes celsius and  returns the value
 *
 * @param  float  $value
 * @param  string  $scale  fahrenheit or celsius
 * @return string (containing a float)
 */
function fahrenheit_to_celsius($value, $scale = 'fahrenheit'): string
{
    if ($scale === 'fahrenheit') {
        $value = ($value - 32) / 1.8;
    }

    return sprintf('%.02f', $value);
}

/**
 * Converts celsius to fahrenheit (with 2 decimal places)
 * if $scale is not celsius, it assumes celsius and  returns the value
 *
 * @param  float  $value
 * @param  string  $scale  fahrenheit or celsius
 * @return string (containing a float)
 */
function celsius_to_fahrenheit($value, $scale = 'celsius'): string
{
    if ($scale === 'celsius') {
        $value = ($value * 1.8) + 32;
    }

    return sprintf('%.02f', $value);
}

/**
 * Converts kelvin to fahrenheit (with 2 decimal places)
 * if $scale is not celsius, it assumes celsius and  returns the value
 *
 * @param  float  $value
 * @param  string  $scale  fahrenheit or celsius
 * @return string (containing a float)
 */
function kelvin_to_celsius($value, $scale = 'celsius'): string
{
    if ($scale === 'celsius') {
        $value -= 273.15;
    }

    return sprintf('%.02f', $value);
}

/**
 * Converts string to float
 */
function string_to_float($value): string
{
    return sprintf('%.02f', $value);
}

/**
 * Converts uW to dBm
 * $value must be positive
 */
function uw_to_dbm($value): int|float|null
{
    if ($value < 0) {
        return null;
    }

    if ($value == 0) {
        return -60;
    }

    return 10 * log10($value / 1000);
}

/**
 * Converts mW to dBm
 * $value must be positive
 */
function mw_to_dbm($value): int|float|null
{
    if ($value < 0) {
        return null;
    }

    if ($value == 0) {
        return -60;
    }

    return 10 * log10($value);
}

/**
 * @return mixed
 */
function set_null(mixed $value, mixed $default = null, ?int $min = null)
{
    if (! is_numeric($value)) {
        return $default;
    }
    if (is_nan($value)) {
        return $default;
    }
    if (is_infinite($value)) {
        return $default;
    }
    if (isset($min) && $value < $min) {
        return $default;
    }

    return $value;
}
/*
 * @param $value
 * @param int $default
 * @return int
 */
function set_numeric($value, $default = 0)
{
    if (! is_numeric($value) ||
        is_nan($value) ||
        is_infinite($value)
    ) {
        $value = $default;
    }

    return $value;
}

/**
 * Converts ieee754 32-bit floating point decimal represenation to decimal
 */
function ieee754_to_decimal($value): int|float
{
    $hex = dechex($value);
    $binary = str_pad(base_convert($hex, 16, 2), 32, '0', STR_PAD_LEFT);
    $sign = (int) $binary[0];
    $exponent = bindec(substr($binary, 1, 8)) - 127;
    $mantissa = substr($binary, 9);
    $mantissa_value = 1;
    for ($i = 0; $i < strlen($mantissa); $i++) {
        if ($mantissa[$i] == '1') {
            $mantissa_value += 2 ** -($i + 1);
        }
    }

    return (-1) ** $sign * $mantissa_value * 2 ** $exponent;
}

/**
 * Index an array by a column
 *
 * @param  array  $array
 * @param  string|int  $column
 */
function array_by_column($array, $column): array
{
    return array_combine(array_column($array, $column), $array);
}
