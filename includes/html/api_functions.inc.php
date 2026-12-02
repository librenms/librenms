<?php

/*
 * LibreNMS
 *
 * Copyright (c) 2014 Neil Lathwood <https://github.com/laf/ http://www.lathwood.co.uk/fa>
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 */

use App\Casts\CompressedJson;
use App\Data\Graphing\GraphParameters;
use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Graphs\GraphFactory;
use App\Http\Resources\Api\V0\DeviceResource as DeviceResource;
use App\Models\Alert;
use App\Models\AlertFault;
use App\Models\AlertLog;
use App\Models\AlertTemplate;
use App\Models\AlertTemplateMap;
use App\Models\AuthLog;
use App\Models\BgpPeer;
use App\Models\BgpPeerCbgp;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DevicePollingMethod;
use App\Models\DeviceRelatedModel;
use App\Models\Eventlog;
use App\Models\Ipv4Address;
use App\Models\Ipv4Mac;
use App\Models\Ipv4Network;
use App\Models\Ipv6Address;
use App\Models\Ipv6Network;
use App\Models\Link;
use App\Models\Location;
use App\Models\MplsSap;
use App\Models\MplsService;
use App\Models\OspfNbr;
use App\Models\OspfPort;
use App\Models\Ospfv3Nbr;
use App\Models\Ospfv3Port;
use App\Models\Poller;
use App\Models\PollerCluster;
use App\Models\PollerGroup;
use App\Models\Port;
use App\Models\PortGroup;
use App\Models\PortSecurity;
use App\Models\PortsFdb;
use App\Models\PortsNac;
use App\Models\Route;
use App\Models\Sensor;
use App\Models\Secret;
use App\Models\Service;
use App\Models\Syslog;
use App\Models\UserPref;
use App\Models\Vlan;
use App\Models\Vrf;
use App\Models\WirelessSensor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use LibreNMS\Alert\AlertData;
use LibreNMS\Alert\AlertRules;
use LibreNMS\Alert\AlertUtil;
use LibreNMS\Alerting\QueryBuilderParser;
use LibreNMS\Billing;
use LibreNMS\Enum\AlertState;
use LibreNMS\Enum\MaintenanceBehavior;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\PortAssociationMode;
use LibreNMS\Enum\SecretType;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\GraphException;
use LibreNMS\Exceptions\HostRenameException;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Exceptions\InvalidTableColumnException;
use LibreNMS\Exceptions\SecretDecryptionException;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Syslog\Entry;
use LibreNMS\Syslog\Processor;
use LibreNMS\Util\IP;
use LibreNMS\Util\IPv4;
use LibreNMS\Util\Mac;
use LibreNMS\Util\Number;
use LibreNMS\Util\Time;

function api_success($result, $result_name, $message = null, $code = 200, $count = null, $extra = null): JsonResponse
{
    if (isset($result) && ! isset($result_name)) {
        return api_error(500, 'Result name not specified');
    }

    $output = ['status' => 'ok'];

    if (isset($result)) {
        $output[$result_name] = $result;
    }
    if (isset($message) && $message != '') {
        $output['message'] = $message;
    }
    if (! isset($count) && is_array($result)) {
        $count = count($result);
    }
    if (isset($count)) {
        $output['count'] = $count;
    }
    if (isset($extra)) {
        $output = array_merge($output, $extra);
    }

    return response()->json($output, $code, [], JSON_PRETTY_PRINT);
} // end api_success()

function api_success_noresult($code, $message = null): JsonResponse
{
    return api_success(null, null, $message, $code);
} // end api_success_noresult

function api_error($statusCode, $message): JsonResponse
{
    return response()->json([
        'status' => 'error',
        'message' => $message,
    ], $statusCode, [], JSON_PRETTY_PRINT);
} // end api_error()

function api_not_found(): JsonResponse
{
    return api_error(404, "This API route doesn't exist.");
}

function api_get_graph(Request $request, array $additional = [])
{
    try {
        $vars = $request->only([
            'from',
            'to',
            'legend',
            'title',
            'absolute',
            'font',
            'bg',
            'bbg',
            'title',
            'graph_title',
            'graph_type',
            'nototal',
            'nodetails',
            'noagg',
            'inverse',
            'previous',
            'duration',
        ]);

        $graphVars = array_merge([
            'width' => $request->input('width', 1075),
            'height' => $request->input('height', 300),
        ], $additional, $vars);

        $image = app(GraphFactory::class)->graphFor(new GraphParameters($graphVars))->render();

        if ($request->input('output') === 'base64') {
            return api_success(['image' => $image->base64(), 'content-type' => $image->mediaType()], 'image');
        }

        return response($image->data, 200, ['Content-Type' => $image->mediaType()]);
    } catch (GraphException $e) {
        return api_error($e->httpStatus(), $e->getMessage());
    }
}

function check_bill_permission($bill_id, $callback)
{
    if (! bill_permitted($bill_id)) {
        return api_error(403, 'Insufficient permissions to access this bill');
    }

    return $callback($bill_id);
}

function check_device_permission($device_id, $callback = null)
{
    if (! device_permitted($device_id)) {
        return api_error(403, 'Insufficient permissions to access this device');
    }

    return is_callable($callback) ? $callback($device_id) : true;
}

function check_port_permission($port_id, $device_id, $callback)
{
    if (! device_permitted($device_id) && ! port_permitted($port_id, $device_id)) {
        return api_error(403, 'Insufficient permissions to access this port');
    }

    return $callback($port_id);
}

function get_graph_by_port_hostname(Request $request, $ifname = null, $type = 'port_bits')
{
    // This will return a graph for a given port by the ifName
    $hostname = $request->route('hostname');
    $device_id = DeviceCache::get($hostname)->device_id;
    $vars = [
        'port' => $ifname ?: $request->route('ifname'),
        'type' => $request->route('type', $type),
    ];

    $port_field = $request->input('ifDescr') ? 'ifDescr' : 'ifName'; // don't accept user input
    $vars['id'] = Port::where([
        'device_id' => $device_id,
        'deleted' => 0,
        $port_field => $vars['port'],
    ])->value('port_id');

    return check_port_permission($vars['id'], $device_id, fn () => api_get_graph($request, $vars));
}

function get_port_stats_by_port_hostname(Illuminate\Http\Request $request)
{
    $ifName = $request->route('ifname');

    // handle %2f in paths and pass to get_graph_by_port_hostname if needed
    if (Str::contains($ifName, '/')) {
        $parts = explode('/', $request->path());

        if (isset($parts[5])) {
            $ifName = urldecode($parts[5]);
            if (isset($parts[6])) {
                return get_graph_by_port_hostname($request, $ifName, $parts[6]);
            }
        }
    }

    // This will return port stats based on a devices hostname and ifName
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);
    $port = $device->ports()
        ->where('ifName', $ifName)
        ->isNotDeleted()
        ->first()?->toArray();

    return check_port_permission($port['port_id'], $device->device_id, function () use ($request, $port) {
        $in_rate = $port['ifInOctets_rate'] * 8;
        $out_rate = $port['ifOutOctets_rate'] * 8;
        $port['in_rate'] = Number::formatSi($in_rate, 2, 0, 'bps');
        $port['out_rate'] = Number::formatSi($out_rate, 2, 0, 'bps');
        $port['in_perc'] = Number::calculatePercent($in_rate, $port['ifSpeed']);
        $port['out_perc'] = Number::calculatePercent($out_rate, $port['ifSpeed']);
        $port['in_pps'] = Number::formatBi($port['ifInUcastPkts_rate'], 2, 0, '');
        $port['out_pps'] = Number::formatBi($port['ifOutUcastPkts_rate'], 2, 0, '');

        //only return requested columns
        if ($request->has('columns')) {
            $cols = explode(',', (string) $request->input('columns'));
            foreach (array_keys($port) as $c) {
                if (! in_array($c, $cols)) {
                    unset($port[$c]);
                }
            }
        }

        return api_success($port, 'port');
    });
}

function get_graph_generic_by_hostname(Request $request)
{
    // This will return a graph type given a device id.
    $hostname = $request->route('hostname');
    $sensor_id = $request->route('sensor_id');
    $vars = [];
    $vars['type'] = $request->route('type', 'device_uptime');
    if (isset($sensor_id)) {
        $vars['id'] = $sensor_id;
        if (Str::contains($vars['type'], '_wireless')) {
            $vars['type'] = str_replace('device_', '', $vars['type']);
        } else {
            // If this isn't a wireless graph we need to fix the name.
            $vars['type'] = str_replace('device_', 'sensor_', $vars['type']);
        }
    }

    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }
    $vars['device'] = $device->device_id;

    return check_device_permission($device->device_id, fn () => api_get_graph($request, $vars));
}

function get_graph_by_service(Request $request)
{
    $vars = [];
    $vars['id'] = $request->route('id');
    $vars['type'] = 'service_graph';
    $vars['ds'] = $request->route('datasource');

    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }
    $vars['device'] = $device->device_id;

    return check_device_permission($device->device_id, fn () => api_get_graph($request, $vars));
}

function list_locations()
{
    $locations = Location::hasAccess(Auth::user())->whereNotNull('location')->toBase()->get()->all();
    $total_locations = count($locations);
    if ($total_locations == 0) {
        return api_error(404, 'Locations do not exist');
    }

    return api_success($locations, 'locations');
}

function get_device(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, "Device $hostname does not exist");
    }

    if ($request->user()->cannot('view', $device)) {
        return api_error(403, 'Insufficient permissions to access this device');
    }

    return api_success([DeviceResource::make($device)->resolve()], 'devices');
}

function list_devices(Illuminate\Http\Request $request): JsonResponse
{
    $query = $request->input('query');
    $type = $request->input('type');

    $devicesQuery = Device::hasAccess($request->user())
        ->with(['location', 'parents', 'pollingMethods.secret', 'stats']);

    match ($type) {
        'device_id' => $devicesQuery->where('device_id', $query),
        'active' => $devicesQuery->isActive(),
        'ignored' => $devicesQuery->isIgnored(),
        'up' => $devicesQuery->isUp(),
        'down' => $devicesQuery->isDown(),
        'disabled' => $devicesQuery->isDisabled(),
        'location' => $devicesQuery->whereHas('location', fn (Builder $q) => $q->where('location', 'LIKE', "%$query%")),
        'hostname' => $devicesQuery->where('hostname', 'LIKE', "%$query%"),
        'display' => $devicesQuery->where('display', 'LIKE', "%$query%"),
        'os' => $devicesQuery->where('os', $query),
        'sysName' => $devicesQuery->where('sysName', $query),
        'location_id' => $devicesQuery->where('location_id', $query),
        'type' => $devicesQuery->where('type', $query),
        'mac' => $devicesQuery->whereHas('ports.macs', fn (Builder $q) => $q->where('mac_address', $query)),
        'ipv4' => $devicesQuery->whereHas('ports.ipv4', fn (Builder $q) => $q->where('ipv4_address', $query)),
        'ipv6' => $devicesQuery->whereHas('ports.ipv6', fn (Builder $q) => $q->where('ipv6_address', $query)->orWhere('ipv6_compressed', $query)),
        'serial', 'version', 'hardware', 'features' => $devicesQuery->where($type, 'LIKE', "%$query%"),
        default => null,
    };

    $order = $request->input('order');
    if (is_string($order) && preg_match('/^([a-z_]+)(?: (desc|asc))?$/i', $order, $matches)) {
        $devicesQuery->orderBy($matches[1], $matches[2] ?? 'ASC');
    } else {
        $devicesQuery->orderBy('hostname');
    }

    $devices = $devicesQuery->get();

    return api_success(DeviceResource::collection($devices)->resolve(), 'devices');
}

function add_device(Illuminate\Http\Request $request)
{
    if ($request->user()->cannot('create', Device::class)) {
        return api_error(403, 'Insufficient permissions to create a device');
    }

    // This will add a device using the data passed encoded with json
    $data = $request->json()->all();

    if (empty($data)) {
        return api_error(400, 'No information has been provided to add this new device');
    }
    if (empty($data['hostname'])) {
        return api_error(400, 'Missing the device hostname');
    }

    if (! \LibreNMS\Util\Validate::hostname($data['hostname']) && ! IP::isValid($data['hostname'])) {
        return api_error(400, 'Invalid hostname or IP: ' . $data['hostname']);
    }

    // port association mode used to be stored as an id
    if (isset($data['port_association_mode']) && is_numeric($data['port_association_mode'])) {
        $data['port_association_mode'] = \LibreNMS\Enum\PortAssociationMode::getName((int) $data['port_association_mode']) ?? $data['port_association_mode'];
    }

    $snmpRules = app(\LibreNMS\Polling\Method\PollingMethodRegistry::class)->get(\LibreNMS\Enum\PollingMethodType::Snmp)->definition()->rules();
    $v = Validator::make($data, Arr::only($snmpRules, ['port', 'transport', 'port_association_mode']));
    if ($v->fails()) {
        return api_error(422, $v->messages());
    }

    try {
        $locationId = null;
        if (! empty($data['location'])) {
            $locationId = \App\Models\Location::firstOrCreate(['location' => $data['location']])->id;
        } elseif (! empty($data['location_id'])) {
            $locationId = (int) $data['location_id'];
        }

        $creator = new \App\Actions\Device\LegacyDeviceCreator(
            hostname: (string) $data['hostname'],
            display_template: $data['display_template'] ?? null,
            poller_group: (int) ($data['poller_group'] ?? 0),
            overwrite_ip: $data['overwrite_ip'] ?? null,
            location_id: $locationId,
            override_sysLocation: ! empty($data['override_sysLocation']),
            sysName: $data['sysName'] ?? null,
            hardware: $data['hardware'] ?? null,
            os: $data['os'] ?? null,
            ping_only: ! empty($data['snmp_disable']) || ! empty($data['ping_only']),
            snmpver: $data['snmpver'] ?? $data['version'] ?? null,
            community: $data['community'] ?? null,
            port: isset($data['port']) ? (int) $data['port'] : null,
            transport: $data['transport'] ?? null,
            port_association_mode: $data['port_association_mode'] ?? null,
            authname: $data['authname'] ?? null,
            authpass: $data['authpass'] ?? null,
            authalgo: $data['authalgo'] ?? null,
            cryptopass: $data['cryptopass'] ?? null,
            cryptoalgo: $data['cryptoalgo'] ?? null,
            authlevel: $data['authlevel'] ?? null,
            force: ! empty($data['force_add']),
            ping_fallback: ! empty($data['ping_fallback']),
        );

        $device = $creator->getDevice();
        $creator->execute();
    } catch (\LibreNMS\Exceptions\HostExistsException|\LibreNMS\Exceptions\HostUnreachableException|\LibreNMS\Exceptions\SnmpVersionUnsupportedException|\LibreNMS\Exceptions\MissingSecretException $e) {
        return api_error(400, $e->getMessage());
    } catch (Exception $e) {
        report($e);

        return api_error(500, 'Failed to add device');
    }

    if (! $device->exists) {
        return api_error(400, 'Could not add device');
    }

    $message = "Device $device->hostname ($device->device_id) has been added successfully";

    return api_success([DeviceResource::make($device)->resolve()], 'devices', $message);
}

function del_device(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');

    if (empty($hostname)) {
        return api_error(400, 'No hostname has been provided to delete');
    }

    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    if ($request->user()->cannot('delete', $device)) {
        return api_error(403, 'Insufficient permissions to delete this device');
    }

    $deviceData = DeviceResource::make($device)->resolve();

    if (! $device->delete()) {
        return api_error(500, 'Device deletion failed');
    }

    return api_success([$deviceData], 'devices', "Removed device $device->hostname\n");
}

function maintenance_device(Illuminate\Http\Request $request)
{
    $data = $request->json()->all();

    if (empty($data)) {
        return api_error(400, 'No information has been provided to set this device into maintenance');
    }

    $hostname = $request->route('hostname');

    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    if ($request->user()->cannot('update', $device)) {
        return api_error(403, 'Insufficient permissions to update this device');
    }

    if (empty($data['duration'])) {
        return api_error(400, 'Duration not provided');
    }

    empty($data['notes']) ? $notes = '' : $notes = $data['notes'];
    $title = $data['title'] ?? $device->display;
    $behavior = MaintenanceBehavior::tryFrom((int) ($data['behavior'] ?? -1))
        ?? MaintenanceBehavior::fromConfig();

    $alert_schedule = new \App\Models\AlertSchedule([
        'title' => $title,
        'notes' => $notes,
        'behavior' => $behavior,
        'recurring' => 0,
    ]);

    $start = $data['start'] ?? \Carbon\Carbon::now()->format('Y-m-d H:i:00');
    $alert_schedule->start = $start;

    $duration = $data['duration'];

    if (Str::contains($duration, ':')) {
        [$duration_hour, $duration_min] = explode(':', (string) $duration);
        $alert_schedule->end = \Carbon\Carbon::createFromFormat('Y-m-d H:i:s', $start)
            ->addHours((float) $duration_hour)->addMinutes((float) $duration_min)
            ->format('Y-m-d H:i:00');
    }

    $alert_schedule->save();
    $alert_schedule->devices()->attach($device);

    if ($notes && UserPref::getPref(Auth::user(), 'add_schedule_note_to_device')) {
        $device->notes .= (empty($device->notes) ? '' : PHP_EOL) . date('Y-m-d H:i') . ' Alerts delayed: ' . $notes;
        $device->save();
    }

    if (isset($data['start'])) {
        return api_success_noresult(201, "Device {$device->hostname} ({$device->device_id}) will begin maintenance mode at $start" . ($duration ? " for {$duration}h" : ''));
    } else {
        return api_success_noresult(201, "Device {$device->hostname} ({$device->device_id}) moved into maintenance mode" . ($duration ? " for {$duration}h" : ''));
    }
}

function device_under_maintenance(Illuminate\Http\Request $request)
{
    // return whether or not a device is in an active maintenance window

    $hostname = $request->route('hostname');

    if (empty($hostname)) {
        return api_error(400, 'No hostname has been provided to get maintenance status');
    }

    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    return check_device_permission($device->device_id, fn () => api_success($device->isUnderMaintenance(), 'is_under_maintenance'));
}

function device_availability(Illuminate\Http\Request $request)
{
    // return availability per device

    $hostname = $request->route('hostname');

    if (empty($hostname)) {
        return api_error(400, 'No hostname has been provided to get availability');
    }

    $device = DeviceCache::get($hostname);

    return check_device_permission($device->device_id, function () use ($device) {
        $availabilities = $device->availability()
            ->select('duration', 'availability_perc')
            ->orderBy('duration', 'ASC');

        return api_success($availabilities->get(), 'availability');
    });
}

function device_outages(Illuminate\Http\Request $request)
{
    // return outages per device

    $hostname = $request->route('hostname');

    if (empty($hostname)) {
        return api_error(400, 'No hostname has been provided to get availability');
    }

    $device = DeviceCache::get($hostname);

    return check_device_permission($device->device_id, function () use ($device) {
        $outages = $device->outages()
            ->select(['going_down', 'up_again'])
            ->orderBy('going_down', 'DESC');

        return api_success($outages->get(), 'outages');
    });
}

function get_vlans(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');

    if (empty($hostname)) {
        return api_error(500, 'No hostname has been provided');
    }

    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    return check_device_permission($device->device_id, function () use ($device) {
        $vlans = $device->vlans()
            ->select(['vlan_vlan', 'vlan_domain', 'vlan_name', 'vlan_type', 'vlan_state'])
            ->toBase()->get()->all();

        return api_success($vlans, 'vlans');
    });
}

function show_endpoints(Illuminate\Http\Request $request, Router $router)
{
    $output = [];
    $base = str_replace('api/v0', '', $request->url());
    foreach ($router->getRoutes() as $route) {
        /** @var \Illuminate\Routing\Route $route */
        if (Str::startsWith($route->getPrefix(), 'api/v0') && $route->getName()) {
            $output[$route->getName()] = $base . $route->uri();
        }
    }

    ksort($output);

    return response()->json($output, 200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

function list_bgp(Illuminate\Http\Request $request)
{
    $hostname = $request->input('hostname');
    $asn = $request->input('asn');
    $remote_asn = $request->input('remote_asn');
    $local_address = $request->input('local_address');
    $remote_address = $request->input('remote_address');
    $bgp_descr = $request->input('bgp_descr');
    $bgp_state = $request->input('bgp_state');
    $bgp_adminstate = $request->input('bgp_adminstate');
    $bgp_family = $request->input('bgp_family');

    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    try {
        $local_address = empty($local_address) ? null : IP::parse($local_address)->uncompressed();
    } catch (InvalidIpException) {
        return api_error(400, 'Invalid local address');
    }
    try {
        $remote_address = empty($remote_address) ? null : IP::parse($remote_address)->uncompressed();
    } catch (InvalidIpException) {
        return api_error(400, 'Invalid remote address');
    }

    $bgp_sessions = BgpPeer::hasAccess($request->user())
        ->select('bgpPeers.*')
        ->leftJoin('devices', 'bgpPeers.device_id', 'devices.device_id')
        ->whereNotNull('bgpPeerState')
        ->where('bgpPeerState', '!=', '')
        ->when($device->exists, fn ($query) => $query->where('bgpPeers.device_id', $device->device_id))
        ->when(! empty($asn), fn ($query) => $query->where('devices.bgpLocalAs', preg_replace('/[^0-9]/', '', (string) $asn)))
        ->when(! empty($remote_asn), fn ($query) => $query->where('bgpPeers.bgpPeerRemoteAs', preg_replace('/[^0-9]/', '', (string) $remote_asn)))
        ->when($local_address, fn ($query) => $query->where('bgpPeers.bgpLocalAddr', $local_address))
        ->when($remote_address, fn ($query) => $query->where('bgpPeers.bgpPeerIdentifier', $remote_address))
        ->when(! empty($bgp_descr), fn ($query) => $query->where('bgpPeers.bgpPeerDescr', 'like', "%$bgp_descr%"))
        ->when(! empty($bgp_state), fn ($query) => $query->where('bgpPeers.bgpPeerState', $bgp_state))
        ->when(! empty($bgp_adminstate), fn ($query) => $query->where('bgpPeers.bgpPeerAdminStatus', $bgp_adminstate))
        ->when($bgp_family == 4, fn ($query) => $query->where('bgpPeers.bgpLocalAddr', 'like', '%.%'))
        ->when($bgp_family == 6, fn ($query) => $query->where('bgpPeers.bgpLocalAddr', 'like', '%:%'))
        ->toBase()->get()->all();

    return api_success($bgp_sessions, 'bgp_sessions');
}

function get_bgp(Illuminate\Http\Request $request)
{
    $bgpPeerId = $request->route('id');
    if (! is_numeric($bgpPeerId)) {
        return api_error(400, 'Invalid id has been provided');
    }

    $bgp_session = BgpPeer::whereKey($bgpPeerId)
        ->whereNotNull('bgpPeerState')
        ->where('bgpPeerState', '!=', '')
        ->first();
    if ($bgp_session === null) {
        return api_error(404, "BGP peer $bgpPeerId does not exist");
    }

    if ($request->user()->cannot('view', $bgp_session)) {
        return api_error(403, 'Insufficient permissions to access this BGP peer');
    }

    return api_success([$bgp_session], 'bgp_session');
}

function edit_bgp_descr(Illuminate\Http\Request $request)
{
    $bgp_descr = $request->json('bgp_descr');
    if (! $bgp_descr) {
        return api_error(500, 'Invalid JSON data');
    }

    //find existing bgp for update
    $bgpPeerId = $request->route('id');
    if (! is_numeric($bgpPeerId)) {
        return api_error(400, 'Invalid id has been provided');
    }

    $peer = BgpPeer::firstWhere('bgpPeer_id', $bgpPeerId);

    // update existing bgp
    if ($peer === null) {
        return api_error(404, 'BGP peer ' . $bgpPeerId . ' does not exist');
    }

    if ($request->user()->cannot('update', $peer)) {
        return api_error(403, 'Insufficient permissions to update this BGP peer');
    }

    $peer->bgpPeerDescr = $bgp_descr;

    if ($peer->save()) {
        return api_success_noresult(200, 'BGP description for peer ' . $peer->bgpPeerIdentifier . ' on device ' . $peer->device_id . ' updated to ' . $peer->bgpPeerDescr . '.');
    }

    return api_error(500, 'Failed to update existing bgp');
}

function list_cbgp(Illuminate\Http\Request $request)
{
    $hostname = $request->input('hostname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }
    if ($device->exists) {
        $permission = check_device_permission($device->device_id);
        if ($permission !== true) {
            return $permission; // permission error
        }
    }

    $bgp_counters = BgpPeerCbgp::query()
        ->when(Gate::denies('viewAll', BgpPeer::class), fn ($query) => $query->hasAccess($request->user()))
        ->whereNotNull('device_id')
        ->when($device->exists, fn ($query) => $query->where('device_id', $device->device_id))
        ->toBase()->get()->all();

    if (empty($bgp_counters)) {
        return api_error(404, 'BGP counters does not exist');
    }

    return api_success($bgp_counters, 'bgp_counters');
}

function list_ospf(Illuminate\Http\Request $request)
{
    $hostname = $request->input('hostname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    $ospf_neighbours = OspfNbr::query()
        ->when(Gate::denies('viewAll', Route::class), fn ($query) => $query->hasAccess($request->user()))
        ->whereNotNull('ospfNbrState')
        ->where('ospfNbrState', '!=', '')
        ->when($device->exists, fn ($query) => $query->where('device_id', $device->device_id))
        ->toBase()->get()->all();

    return api_success($ospf_neighbours, 'ospf_neighbours');
}

function list_ospf_ports(Illuminate\Http\Request $request)
{
    $ospf_ports = OspfPort::hasAccess(Auth::user())
              ->get();
    if ($ospf_ports->isEmpty()) {
        return api_error(404, 'Ospf ports do not exist');
    }

    return api_success($ospf_ports, 'ospf_ports', null, 200, $ospf_ports->count());
}

function list_ospfv3(Illuminate\Http\Request $request)
{
    $hostname = $request->input('hostname');
    $device_id = \App\Facades\DeviceCache::get($hostname)->device_id;

    $ospf_neighbours = Ospfv3Nbr::hasAccess(Auth::user())
        ->when($device_id, fn ($q) => $q->where('device_id', $device_id))
        ->whereNotNull('ospfv3NbrState')->where('ospfv3NbrState', '!=', '')
        ->get();

    if ($ospf_neighbours->isEmpty()) {
        return api_error(500, 'Error retrieving ospfv3_nbrs');
    }

    return api_success($ospf_neighbours, 'ospfv3_neighbours', count: $ospf_neighbours->count());
}

function list_ospfv3_ports(Illuminate\Http\Request $request)
{
    $hostname = $request->input('hostname');
    $device_id = \App\Facades\DeviceCache::get($hostname)->device_id;

    $ospf_ports = Ospfv3Port::hasAccess(Auth::user())
        ->when($device_id, fn ($q) => $q->where('device_id', $device_id))
        ->get();
    if ($ospf_ports->isEmpty()) {
        return api_error(404, 'Ospfv3 ports do not exist');
    }

    return api_success($ospf_ports, 'ospfv3_ports', count: $ospf_ports->count());
}

function get_graph_by_portgroup(Request $request)
{
    $id = $request->route('id');

    if (empty($id)) {
        $group = $request->route('group');
        $ports = get_ports_from_type(explode(',', $group));
        $if_list = implode(',', Arr::pluck($ports, 'port_id'));
    } else {
        $if_list = $id;
    }

    return api_get_graph($request, [
        'type' => 'multiport_bits',
        'id' => $if_list,
    ]);
}

function get_components(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');

    // Do some filtering if the user requests.
    $options = [];
    // Add the rest of the options with an equals query
    foreach ($request->all() as $k => $v) {
        $options['filter'][$k] = ['=', $v];
    }

    // We need to specify the label as this is a LIKE query
    if ($request->has('label')) {
        // set a label like filter
        $options['filter']['label'] = ['LIKE', $request->input('label')];
    }

    // use hostname as device_id if it's all digits
    $device_id = DeviceCache::get($hostname)->device_id;

    return check_device_permission($device_id, function ($device_id) use ($options) {
        $COMPONENT = new LibreNMS\Component();
        $components = $COMPONENT->getComponents($device_id, $options);

        return api_success($components[$device_id], 'components');
    });
}

function add_components(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $ctype = $request->route('type');

    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    if ($request->user()->cannot('view', $device)) {
        return api_error(403, 'Insufficient permissions to access this device');
    }

    $COMPONENT = new LibreNMS\Component();
    $component = $COMPONENT->createComponent($device->device_id, $ctype);

    return api_success($component, 'components');
}

function edit_components(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $data = json_decode($request->getContent(), true);
    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    if (! is_array($data)) {
        return api_error(400, 'Invalid JSON data');
    }

    $components = \App\Models\Component::where('device_id', $device->device_id)
        ->whereIntegerInRaw('id', array_keys($data))
        ->get();

    if ($components->contains(fn ($component) => $request->user()->cannot('update', $component))) {
        return api_error(403, 'Insufficient permissions to edit these components');
    }

    $COMPONENT = new LibreNMS\Component();

    if (! $COMPONENT->setComponentPrefs($device->device_id, $data)) {
        return api_error(500, 'Components could not be edited.');
    }

    return api_success_noresult(200);
}

function delete_components(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);
    $component = \App\Models\Component::where('device_id', $device->device_id)->find($request->route('component'));

    if ($component === null) {
        return api_error(404, 'Component not found on this device');
    }

    if ($request->user()->cannot('delete', $component)) {
        return api_error(403, 'Insufficient permissions to delete this component');
    }

    $COMPONENT = new LibreNMS\Component();
    if ($COMPONENT->deleteComponent($component->id)) {
        return api_success_noresult(200);
    } else {
        return api_error(500, 'Components could not be deleted.');
    }
}

function get_graphs(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');

    // use hostname as device_id if it's all digits
    $device_id = DeviceCache::get($hostname)->device_id;

    return check_device_permission($device_id, function ($device_id) {
        $graphs = [];
        $graphs[] = [
            'desc' => 'Poller Time',
            'name' => 'device_poller_perf',
        ];
        $graphs[] = [
            'desc' => 'Ping Response',
            'name' => 'device_icmp_perf',
        ];
        foreach (dbFetchRows('SELECT * FROM device_graphs WHERE device_id = ? ORDER BY graph', [$device_id]) as $graph) {
            $desc = LibrenmsConfig::get("graph_types.device.{$graph['graph']}.descr");
            $graphs[] = [
                'desc' => $desc,
                'name' => 'device_' . $graph['graph'],
            ];
        }

        return api_success($graphs, 'graphs');
    });
}

function trigger_device_discovery(Illuminate\Http\Request $request)
{
    // return details of a single device
    $hostname = $request->route('hostname');

    // use hostname as device_id if it's all digits
    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, "Device $hostname does not exist");
    }

    return check_device_permission($device->device_id, function () use ($device) {
        $device->last_discovered = null;
        $update = $device->save();
        $message = $update ? 'Device will be rediscovered' : 'Error rediscovering device';

        return api_success(['status' => $update, 'message' => $message], 'result');
    });
}

function list_available_health_graphs(Illuminate\Http\Request $request)
{
    $device = DeviceCache::get($request->route('hostname'));

    return check_device_permission($device->device_id, function () use ($request, $device) {
        $input_type = $request->route('type');
        $type = $input_type ? preg_replace('/^device_/', '', $input_type) : null;
        $sensor_id = $request->route('sensor_id');

        if ($type === null) {
            $graphs = $device->sensors()
                ->where('sensor_deleted', 0)
                ->distinct()
                ->pluck('sensor_class')
                ->map(fn ($sensor_class) => ['desc' => ucfirst((string) $sensor_class), 'name' => 'device_' . $sensor_class])
                ->all();

            $extraTypes = [
                'processors' => ['desc' => 'Processors', 'name' => 'device_processor'],
                'storage' => ['desc' => 'Storage', 'name' => 'device_storage'],
                'mempools' => ['desc' => 'Memory Pools', 'name' => 'device_mempool'],
            ];
            foreach ($extraTypes as $relation => $entry) {
                if ($device->{$relation}()->count() > 0) {
                    $graphs[] = $entry;
                }
            }

            return api_success($graphs, 'graphs');
        }

        [$query, $id_field, $descr_field] = match ($type) {
            'processor' => [$device->processors(), 'processor_id', 'processor_descr'],
            'storage' => [$device->storage(), 'storage_id', 'storage_descr'],
            'mempool' => [$device->mempools(), 'mempool_id', 'mempool_descr'],
            default => [$device->sensors()->where('sensor_class', $type)->where('sensor_deleted', 0), 'sensor_id', 'sensor_descr'],
        };

        $graphs = $sensor_id
            ? $query->where($id_field, $sensor_id)->get()->toArray()
            : $query->get()->map(fn ($graph) => ['sensor_id' => $graph->{$id_field}, 'desc' => $graph->{$descr_field}])->all();

        return api_success($graphs, 'graphs');
    });
}

function list_available_wireless_graphs(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $device_id = DeviceCache::get($hostname)->device_id;

    return check_device_permission($device_id, function ($device_id) use ($request) {
        $input_type = $request->route('type');
        if ($input_type) {
            [, , $type] = explode('_', $input_type);
        }
        $sensor_id = $request->route('sensor_id');
        $graphs = [];

        if (isset($type)) {
            if (isset($sensor_id)) {
                $graphs = dbFetchRows('SELECT * FROM `wireless_sensors` WHERE `sensor_id` = ?', [$sensor_id]);
            } else {
                foreach (dbFetchRows('SELECT `sensor_id`, `sensor_descr` FROM `wireless_sensors` WHERE `device_id` = ? AND `sensor_class` = ? AND `sensor_deleted` = 0', [$device_id, $type]) as $graph) {
                    $graphs[] = [
                        'sensor_id' => $graph['sensor_id'],
                        'desc' => $graph['sensor_descr'],
                    ];
                }
            }
        } else {
            foreach (dbFetchRows('SELECT `sensor_class` FROM `wireless_sensors` WHERE `device_id` = ? AND `sensor_deleted` = 0 GROUP BY `sensor_class`', [$device_id]) as $graph) {
                $graphs[] = [
                    'desc' => ucfirst((string) $graph['sensor_class']),
                    'name' => 'device_wireless_' . $graph['sensor_class'],
                ];
            }
        }

        return api_success($graphs, 'graphs');
    });
}

/**
 * @throws \LibreNMS\Exceptions\ApiException
 */
function get_device_ports(Illuminate\Http\Request $request): JsonResponse
{
    $device = DeviceCache::get($request->route('hostname'));
    $columns = validate_column_list($request->input('columns'), 'ports', ['ifName']);

    // Add with parameter support for eager loading relationships
    $with = $request->input('with');
    $allowed = ['vlans'];

    // Ensure port_id is included when eager loading relationships (required for foreign key matching)
    if (in_array($with, $allowed) && ! in_array('port_id', $columns)) {
        $columns[] = 'port_id';
    }

    $ports = $device->ports()->isNotDeleted()->hasAccess(Auth::user())
        ->when(in_array($with, $allowed), fn ($q) => $q->with($with))
        ->select($columns)->orderBy('ifIndex')->get();

    if ($ports->isEmpty()) {
        return api_error(404, 'No ports found');
    }

    // Hide the 'port' relationship from vlans to prevent bloated response
    // (the port is lazy-loaded by PortVlan's getUntaggedAttribute accessor)
    if ($with === 'vlans') {
        $ports->each(fn ($port) => $port->vlans->each->makeHidden('port'));
    }

    return api_success($ports, 'ports');
}

function get_device_wireless_sensors(Illuminate\Http\Request $request): JsonResponse
{
    $device = DeviceCache::get($request->route('hostname'));
    $class = $request->input('class');

    if ($class && ! in_array($class, \LibreNMS\Enum\WirelessSensorType::values(), true)) {
        return api_error(400, "Invalid wireless sensor class '$class'");
    }

    $columns = validate_column_list($request->input('columns'), 'wireless_sensors', [
        'sensor_id',
        'sensor_deleted',
        'sensor_class',
        'device_id',
        'sensor_index',
        'sensor_type',
        'sensor_descr',
        'sensor_divisor',
        'sensor_multiplier',
        'sensor_aggregator',
        'sensor_current',
        'sensor_prev',
        'sensor_limit',
        'sensor_limit_warn',
        'sensor_limit_low',
        'sensor_limit_low_warn',
        'sensor_alert',
        'sensor_custom',
        'entPhysicalIndex',
        'entPhysicalIndex_measured',
        'lastupdate',
        'sensor_oids',
        'access_point_id',
        'rrd_type',
    ]);

    $wireless_sensors = WirelessSensor::query()
        ->hasAccess(Auth::user())
        ->where('sensor_deleted', 0)
        ->where('device_id', $device->device_id)
        ->when($class, fn ($q) => $q->where('sensor_class', $class))
        ->select($columns)
        ->orderBy('sensor_class')
        ->orderBy('sensor_index')
        ->orderBy('sensor_descr')
        ->get();

    if ($wireless_sensors->isEmpty()) {
        $message = $class
            ? "No wireless sensors found for class '$class'"
            : 'No wireless sensors found';

        return api_error(404, $message);
    }

    return api_success($wireless_sensors, 'wireless_sensors', count: $wireless_sensors->count());
}

function get_device_ip_addresses(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    // use hostname as device_id if it's all digits
    $device_id = DeviceCache::get($hostname)->device_id;

    return check_device_permission($device_id, function ($device_id) {
        $ipv4 = dbFetchRows('SELECT `ipv4_addresses`.* FROM `ipv4_addresses` JOIN `ports` ON `ports`.`port_id`=`ipv4_addresses`.`port_id` WHERE `ports`.`device_id` = ? AND `deleted` = 0', [$device_id]);
        $ipv6 = dbFetchRows('SELECT `ipv6_addresses`.* FROM `ipv6_addresses` JOIN `ports` ON `ports`.`port_id`=`ipv6_addresses`.`port_id` WHERE `ports`.`device_id` = ? AND `deleted` = 0', [$device_id]);
        $ip_addresses_count = count(array_merge($ipv4, $ipv6));
        if ($ip_addresses_count == 0) {
            return api_error(404, "Device $device_id does not have any IP addresses");
        }

        return api_success(array_merge($ipv4, $ipv6), 'addresses');
    });
}

function get_port_ip_addresses(Illuminate\Http\Request $request)
{
    $port_id = $request->route('portid');

    return check_port_permission($port_id, null, function ($port_id) {
        $ipv4 = dbFetchRows('SELECT * FROM `ipv4_addresses` WHERE `port_id` = ?', [$port_id]);
        $ipv6 = dbFetchRows('SELECT * FROM `ipv6_addresses` WHERE `port_id` = ?', [$port_id]);
        $ip_addresses_count = count(array_merge($ipv4, $ipv6));
        if ($ip_addresses_count == 0) {
            return api_error(404, "Port $port_id does not have any IP addresses");
        }

        return api_success(array_merge($ipv4, $ipv6), 'addresses');
    });
}

function get_port_fdb(Illuminate\Http\Request $request)
{
    $port_id = $request->route('portid');

    return check_port_permission($port_id, null, function ($port_id) {
        $fdb = PortsFdb::where('port_id', $port_id)->get();

        if ($fdb->isEmpty()) {
            return api_error(404, "Port {$port_id} does not have any MAC addresses in fdb");
        }

        return api_success($fdb, 'macs');
    });
}

function get_network_ip_addresses(Illuminate\Http\Request $request)
{
    $network_id = $request->route('id');
    $ipv4 = Ipv4Address::hasAccess($request->user())->where('ipv4_network_id', $network_id)->get()->toArray();
    $ipv6 = Ipv6Address::hasAccess($request->user())->where('ipv6_network_id', $network_id)->get()->toArray();
    $ip_addresses_count = count(array_merge($ipv4, $ipv6));
    if ($ip_addresses_count == 0) {
        return api_error(404, "IP network $network_id does not exist or is empty");
    }

    return api_success(array_merge($ipv4, $ipv6), 'addresses');
}

function get_port_transceiver(Illuminate\Http\Request $request)
{
    $port_id = $request->route('portid');

    return check_port_permission($port_id, null, function ($port_id) {
        $transceivers = Port::find($port_id)->transceivers()->get();

        return api_success($transceivers, 'transceivers');
    });
}

function get_port_info(Illuminate\Http\Request $request)
{
    $port_id = $request->route('portid');

    return check_port_permission($port_id, null, function ($port_id) {
        $with = request()->input('with');
        $allowed = ['vlans', 'device', 'statistics'];
        $port = Port::where('port_id', $port_id)
                    ->when(in_array($with, $allowed), fn ($q) => $q->with($with))
                    ->get();

        return api_success($port, 'port');
    });
}

function update_port_description(Illuminate\Http\Request $request)
{
    $port_id = $request->route('portid');
    $port = Port::hasAccess(Auth::user())
        ->where([
            'port_id' => $port_id,
        ])->first();

    if (empty($port)) {
        return api_error(400, 'Invalid port ID.');
    }

    $device = DeviceCache::get($port->device_id);

    $data = json_decode($request->getContent(), true);
    $field = 'description';
    $description = $data[$field];

    if (empty($description)) {
        // from update-ifalias.inc.php:
        // "Set to repoll so we avoid using ifDescr on port poll"
        $description = 'repoll';
    }

    $port->ifAlias = $description;
    $port->save();

    if ($description == 'repoll') {
        // No description provided, clear description
        $device->forgetAttrib('ifName:' . $port->ifName);
        Eventlog::log("$port->ifName Port ifAlias cleared via API", $port->device_id, 'interface', Severity::Notice, $port->port_id);

        return api_success_noresult(200, 'Port description cleared.');
    } else {
        // Prevent poller from overwriting new description
        $device->setAttrib('ifName:' . $port->ifName, 1);
        Eventlog::log("$port->ifName Port ifAlias set via API: $description", $port->device_id, 'interface', Severity::Notice, $port->port_id);

        return api_success_noresult(200, 'Port description updated.');
    }
}

function get_port_description(Illuminate\Http\Request $request)
{
    $port_id = $request->route('portid');
    $port = Port::hasAccess(Auth::user())
        ->where([
            'port_id' => $port_id,
        ])->first();
    if (empty($port)) {
        return api_error(400, 'Invalid port ID.');
    } else {
        return api_success($port->ifAlias, 'port_description');
    }
}

/**
 * @throws \LibreNMS\Exceptions\ApiException
 */
function search_ports(Illuminate\Http\Request $request): JsonResponse
{
    $columns = validate_column_list($request->input('columns'), 'ports', ['device_id', 'port_id', 'ifIndex', 'ifName', 'ifAlias']);
    $field = $request->route('field');
    $search = $request->route('search');

    // if only field is set, swap values
    if (empty($search)) {
        [$field, $search] = [$search, $field];
    }
    $fields = validate_column_list($field, 'ports', ['ifAlias', 'ifDescr', 'ifName']);

    $ports = Port::hasAccess(Auth::user())
        ->isNotDeleted()
        ->where(function ($query) use ($fields, $search): void {
            foreach ($fields as $field) {
                $query->orWhere($field, 'like', "%$search%");
            }
        })
        ->select($columns)
        ->orderBy('ifName')
        ->get();

    if ($ports->isEmpty()) {
        return api_error(404, 'No ports found');
    }

    return api_success($ports, 'ports');
}

/**
 * @throws \LibreNMS\Exceptions\ApiException
 */
function get_all_ports(Illuminate\Http\Request $request): JsonResponse
{
    $columns = validate_column_list($request->input('columns'), 'ports', ['port_id', 'ifName']);

    $ports = Port::hasAccess(Auth::user())
        ->select($columns)
        ->isNotDeleted()
        ->get();

    return api_success($ports, 'ports');
}

function get_port_stack(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);

    return check_device_permission($device->device_id, fn () => api_success($device->portsStack, 'mappings'));
}

function get_port_security(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname') ?? null;
    $port_id = $request->route('portid') ?? null;

    if ($port_id) {
        return check_port_permission($port_id, null, function ($port_id) {
            $port = PortSecurity::where('port_id', $port_id)->get()->toArray();

            return api_success($port, 'port');
        });
    } elseif ($hostname) {
        $device = DeviceCache::get($hostname);

        return check_device_permission($device->device_id, function () use ($device) {
            $port = PortSecurity::where('device_id', $device->device_id)->get()->toArray();

            return api_success($port, 'port');
        });
    } else {
        $port = PortSecurity::hasAccess(Auth::user())->get();

        return api_success($port, 'port');
    }
}

function update_device_port_notes(Illuminate\Http\Request $request): JsonResponse
{
    $portid = $request->route('portid');

    $hostname = $request->route('hostname');
    // use hostname as device_id if it's all digits
    $device = \DeviceCache::get($hostname);

    $data = json_decode($request->getContent(), true);
    $field = 'notes';
    $content = $data[$field];
    if (empty($data)) {
        return api_error(400, 'Port field to patch has not been supplied.');
    }

    if ($device->setAttrib('port_id_notes:' . $portid, $content)) {
        return api_success_noresult(200, 'Port ' . $field . ' field has been updated');
    } else {
        return api_error(500, 'Port ' . $field . ' field failed to be updated');
    }
}

function list_alert_rules(Illuminate\Http\Request $request)
{
    $id = $request->route('id');

    $rules = \App\Http\Resources\AlertRule::collection(
        \App\Models\AlertRule::when($id, fn ($query) => $query->where('id', $id))
        ->with([
            'devices:device_id',
            'groups:id',
            'locations:id',
            'alertOperation.segments.transportSingles:alert_transports.transport_id,transport_type,transport_name',
            'alertOperation.segments.transportGroups:alert_transport_groups.transport_group_id,transport_group_name',
        ])->get()
    );

    return api_success($rules->toArray($request), 'rules');
}

function list_alert_templates(Illuminate\Http\Request $request)
{
    $id = $request->route('id');

    $templates = AlertTemplate::when($id, fn ($query) => $query->where('id', $id))
        ->with('alert_rules')->select(['id', 'name', 'template', 'title', 'title_rec'])->get();

    return api_success($templates->toArray($request), 'alert_templates');
}

function add_edit_alert_template(Illuminate\Http\Request $request)
{
    $vars = json_decode($request->getContent(), true);

    $rules = $vars['alert_rules'];
    // explode(',', $vars['alert_rules'] ?? '');
    $status = 'error';

    try {
        // create some test data to check the template
        $test_data = [
            'id' => 0,
            'rule' => 'test',
            'name' => 'Test Rule',
            'severity' => 'critical',
            'extra' => '',
            'disabled' => 0,
            'query' => '',
            'builder' => [],
            'proc' => '',
            'invert_map' => 0,
            'notes' => '',
        ];
        $test_device = new Device(['hostname' => 'test']);
        $test_device->device_id = 0;
        $test_data['alert'] = new AlertData(AlertData::testData($test_device));

        Blade::render($vars['template'], $test_data);
        Blade::render($vars['title'], $test_data);
        Blade::render($vars['title_rec'], $test_data);
    } catch (Exception $e) {
        $message = 'Template failed to be parsed, please check the syntax. ';
        $message .= $e->getMessage();

        return api_error(400, $message);
    }

    $template_newid = 0;
    $create = true;

    $name = strip_tags((string) $vars['name']);
    if (empty($name)) {
        return api_error(400, 'name variable must be set');
    }
    if (! isset($vars['template']) || empty($vars['template'])) {
        return api_error(400, 'template variable must be set');
    }
    if (isset($vars['template_id']) && is_numeric($vars['template_id'])) {
        // Update template
        $create = false;
        $template_id = $vars['template_id'];
        $template = AlertTemplate::find($template_id);

        $template->template = $vars['template'];
        $template->name = $vars['name'];
        $template->title = $vars['title'];
        $template->title_rec = $vars['title_rec'];
        $template->save();
        $status = 'ok';
    } else {
        // Create template
        if ($name != 'Default Alert Template') {
            $template = new AlertTemplate;
            $template->template = $vars['template'];
            $template->name = $vars['name'];
            $template->title = $vars['title'];
            $template->title_rec = $vars['title_rec'];

            $template->save();
            $template->fresh();
            $template_id = $template->id;
            if ($template_id != null) {
                $status = 'ok';
            } else {
                $message = 'Could not create alert template';
            }
        } else {
            $message = 'This template name is reserved!';
            $status = 'error';
        }
    }

    if ($status == 'ok') {
        $alertRulesOk = true;
        $alertTemplatemap = AlertTemplateMap::where('alert_templates_id', $template_id)->delete();
        foreach ($rules as $rule_id) {
            // Check if succesfull?
            $new_alert_template_mapping = new AlertTemplateMap;
            $new_alert_template_mapping->alert_rule_id = $rule_id;
            $new_alert_template_mapping->alert_templates_id = $template_id;
            $new_alert_template_mapping->save();
        }

        if ($alertRulesOk) {
            $status = 'ok';
            $message = 'Alert template has been ' . ($create ? 'created' : 'updated') . ' and attached rules have been updated.';
        } else {
            $status = 'warning';
            $message = 'Alert template has been ' . ($create ? 'created' : 'updated') . ' but some attached rules have not been updated.';
        }
    }

    $response = ['status' => $status, 'message' => htmlentities((string) $message), 'id' => $template_id ?? null];
    if ($status == 'error') {
        return api_error(400, $message);
    }
    if ($create) {
        return response()->json($response, 201, [], JSON_PRETTY_PRINT);
    }

    return response()->json($response, 200, [], JSON_PRETTY_PRINT);
}

/**
 * @throws \LibreNMS\Exceptions\ApiException
 */
function list_alerts(Illuminate\Http\Request $request): JsonResponse
{
    $id = $request->route('id');
    $severity = $request->input('severity');
    $alert_rule = $request->input('alert_rule');
    $sort_column = 'timestamp';
    $sort_order = 'desc';

    if ($request->has('order')) {
        [$order_column, $order_direction] = explode(' ', (string) $request->input('order'), 2);
        validate_column_list($order_column, 'alert_faults');
        if (in_array($order_direction, ['asc', 'desc'])) {
            $sort_column = $order_column;
            $sort_order = $order_direction;
        }
    }

    $alerts = AlertFault::query()
        ->select(['devices.hostname', 'alert_faults.*', 'alert_rules.severity', 'alert_rules.name', 'alert_rules.proc', 'alert_rules.notes'])
        ->join('devices', 'alert_faults.device_id', 'devices.device_id')
        ->join('alert_rules', 'alert_faults.rule_id', 'alert_rules.id')
        ->when(Gate::denies('viewAll', Alert::class), fn ($query) => $query->hasAccess($request->user()))
        ->whereIn('alert_faults.state', $request->has('state') ? explode(',', (string) $request->input('state')) : [AlertState::ACTIVE])
        ->when($id > 0, fn ($query) => $query->where('alert_faults.id', $id))
        ->when(in_array($severity, ['ok', 'warning', 'critical']), fn ($query) => $query->where('alert_rules.severity', $severity))
        ->when(is_numeric($alert_rule), fn ($query) => $query->where('alert_rules.id', $alert_rule))
        ->orderBy("alert_faults.$sort_column", $sort_order)
        ->toBase()->get()
        ->each(function ($alert): void {
            $alert->details = CompressedJson::decode($alert->details);
        })->all();

    return api_success($alerts, 'alerts');
}

function api_parse_transport_targets(array $transports): array
{
    $single = [];
    $group = [];

    foreach ($transports as $transport) {
        if (is_array($transport)) {
            $type = strtolower((string) ($transport['type'] ?? 'single'));
            $id = (int) ($transport['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if ($type === 'group') {
                $group[] = $id;
            } else {
                $single[] = $id;
            }
            continue;
        }

        if (is_numeric($transport)) {
            $single[] = (int) $transport;
            continue;
        }

        if (is_string($transport) && Str::startsWith($transport, 'g') && is_numeric(substr($transport, 1))) {
            $group[] = (int) substr($transport, 1);
        }
    }

    return [array_values(array_unique($single)), array_values(array_unique($group))];
}

function api_default_transport_targets(): array
{
    $single = \App\Models\AlertTransport::where('is_default', true)
        ->pluck('transport_id')
        ->map(static fn ($id) => (int) $id)
        ->all();

    return [$single, []];
}

/**
 * Legacy API: build one global {@see \App\Models\AlertOperation} from the operations array and assign to the rule.
 *
 * @param  array<int, array<string, mixed>>  $operations
 */
function api_assign_rule_alert_operation_from_legacy_api(int $ruleId, array $operations, string $ruleName, ?int $defaultStepSeconds = null, bool $notificationsSuppressed = false): void
{
    $rule = \App\Models\AlertRule::find($ruleId);
    if (! $rule) {
        return;
    }

    if ($operations === []) {
        $rule->alert_operation_id = null;
        $rule->save();

        return;
    }

    $name = mb_substr(trim($ruleName) !== '' ? $ruleName : 'Rule #' . $ruleId, 0, 200) . ' — API';

    $op = \App\Models\AlertOperation::create([
        'name' => $name,
        'default_operation_step_duration_seconds' => $defaultStepSeconds !== null ? max(0, $defaultStepSeconds) : null,
        'notifications_suppressed' => $notificationsSuppressed,
    ]);

    $anyTransports = false;
    foreach (array_values($operations) as $idx => $operation) {
        $phase = $operation['operation_phase'] ?? 'problem';
        if (! in_array($phase, ['problem', 'recovery', 'update'], true)) {
            $phase = 'problem';
        }

        $from = max(1, (int) ($operation['escalation_step_from'] ?? 1));
        $toRaw = $operation['escalation_step_to'] ?? null;
        $to = ($toRaw === '' || $toRaw === null) ? null : max($from, (int) $toRaw);
        $startIn = max(0, (int) ($operation['start_in_seconds'] ?? 0));
        $stepDuration = max(0, (int) ($operation['step_duration_seconds'] ?? 0));
        $seg = $op->segments()->create([
            'position' => (int) ($operation['position'] ?? $idx),
            'operation_phase' => $phase,
            'escalation_step_from' => $from,
            'escalation_step_to' => $to,
            'start_in_seconds' => $startIn,
            'step_duration_seconds' => $stepDuration,
        ]);

        [$single, $group] = api_parse_transport_targets((array) ($operation['transports'] ?? []));
        if (empty($single) && empty($group)) {
            $op->delete();
            throw new \InvalidArgumentException('Each operation must include at least one transport or transport group.');
        }
        $anyTransports = true;

        foreach ($single as $transportId) {
            \App\Models\AlertOperationTransportMap::create([
                'segment_id' => $seg->id,
                'transport_or_group_id' => $transportId,
                'target_type' => 'single',
            ]);
        }
        foreach ($group as $groupId) {
            \App\Models\AlertOperationTransportMap::create([
                'segment_id' => $seg->id,
                'transport_or_group_id' => $groupId,
                'target_type' => 'group',
            ]);
        }
    }

    if (! $anyTransports) {
        $op->delete();
        throw new \InvalidArgumentException('Each operation must include at least one transport or transport group.');
    }

    $rule->alert_operation_id = $op->id;
    $rule->save();
}

function add_edit_rule(Illuminate\Http\Request $request)
{
    $data = json_decode($request->getContent(), true);
    if (json_last_error() || ! is_array($data)) {
        return api_error(500, "We couldn't parse the provided json");
    }

    $rule_id = $data['rule_id'] ?? null;
    $tmp_devices = (array) ($data['devices'] ?? []);
    $groups = (array) ($data['groups'] ?? []);
    $locations = (array) ($data['locations'] ?? []);
    if (empty($tmp_devices) && ! isset($rule_id)) {
        return api_error(400, 'Missing the devices or global device (-1)');
    }

    $devices = [];
    foreach ($tmp_devices as $hostname) {
        if ($hostname == '-1') {
            continue;
        }
        $device = DeviceCache::get((string) $hostname);
        if (! $device->exists) {
            return api_error(400, "Device $hostname does not exist");
        }
        $devices[] = $device->device_id;
    }

    if (isset($data['builder'])) {
        // accept inline json or json as a string
        $builder = is_array($data['builder']) ? $data['builder'] : json_decode((string) $data['builder'], true);
    } else {
        $builder = $data['rule'] ?? null;
    }
    if (empty($builder)) {
        return api_error(400, 'Missing the alert builder rule');
    }

    $name = strip_tags((string) ($data['name'] ?? ''));
    if (empty($name)) {
        return api_error(400, 'Missing the alert rule name');
    }

    $severity = $data['severity'] ?? null;
    $sevs = ['ok', 'warning', 'critical'];
    if (! in_array($severity, $sevs, true)) {
        return api_error(400, 'Missing the severity');
    }

    $disabled = $data['disabled'] ?? 0;
    if ($disabled != '0' && $disabled != '1') {
        $disabled = 0;
    }

    $override_query = $data['override_query'] ?? false;
    $adv_query = $data['adv_query'] ?? null;
    $notes = strip_tags((string) ($data['notes'] ?? ''));

    $extra = [
        'options' => [
            'override_query' => $override_query,
        ],
    ];
    if (array_key_exists('invert', $data)) {
        $extra['invert'] = filter_var($data['invert'], FILTER_VALIDATE_BOOLEAN);
    }
    if (array_key_exists('recovery', $data)) {
        $extra['recovery'] = filter_var($data['recovery'], FILTER_VALIDATE_BOOLEAN);
    }
    if (array_key_exists('acknowledgement', $data)) {
        $extra['acknowledgement'] = filter_var($data['acknowledgement'], FILTER_VALIDATE_BOOLEAN);
    }

    if ($override_query === 'on' || $override_query === true) {
        $query = $adv_query;
    } else {
        $query = QueryBuilderParser::fromJson($builder)->toSql();
        if (empty($query)) {
            return api_error(500, "We couldn't parse your rule");
        }
    }

    if (! isset($rule_id)) {
        if (\App\Models\AlertRule::query()->where('name', $name)->exists()) {
            return api_error(500, 'Addition failed : Name has already been used');
        }
    } else {
        if (\App\Models\AlertRule::query()->where('name', $name)->where('id', '!=', $rule_id)->exists()) {
            return api_error(500, 'Update failed : Invalid rule id');
        }
    }

    // New operation-based API fields
    $operations = $data['operations'] ?? null;
    $operationNotificationsSuppressed = filter_var(
        $data['operation_notifications_suppressed'] ?? false,
        FILTER_VALIDATE_BOOLEAN
    );
    $defaultOperationStepDuration = array_key_exists('default_operation_step_duration', $data)
        ? Time::durationToSeconds((string) $data['default_operation_step_duration'])
        : null;

    // Backwards compatibility: legacy timing fields are converted into a single problem operation.
    $legacyProvided = array_key_exists('count', $data)
        || array_key_exists('delay', $data)
        || array_key_exists('interval', $data)
        || array_key_exists('mute', $data);
    if (! is_array($operations) && $legacyProvided && ! array_key_exists('alert_operation_id', $data)) {
        $legacyCount = isset($data['count']) ? (int) $data['count'] : -1;
        $legacyDelaySec = Time::durationToSeconds((string) ($data['delay'] ?? 0));
        $legacyIntervalSec = Time::durationToSeconds((string) ($data['interval'] ?? 0));
        $legacyMute = filter_var($data['mute'] ?? false, FILTER_VALIDATE_BOOLEAN);
        [$defaultSingles, $defaultGroups] = api_default_transport_targets();
        $legacyTransports = array_map(static fn ($id) => (string) $id, $defaultSingles);
        foreach ($defaultGroups as $gid) {
            $legacyTransports[] = 'g' . $gid;
        }
        if ($legacyCount === -1) {
            $legacyTo = null;
        } elseif ($legacyCount > 0) {
            $legacyTo = 1 + $legacyCount - 1;
        } else {
            $legacyTo = 1;
        }

        $operations = [[
            'operation_phase' => 'problem',
            'escalation_step_from' => 1,
            'escalation_step_to' => $legacyTo,
            'start_in_seconds' => $legacyDelaySec,
            'step_duration_seconds' => 0,
            'transports' => $legacyTransports,
        ]];

        $defaultOperationStepDuration ??= $legacyIntervalSec;
        if ($legacyMute) {
            // Legacy mute means "never notify", represented by no operations.
            $operations = [];
        }
    }

    $saveData = [
        'name' => $name,
        'builder' => $builder,
        'query' => $query,
        'severity' => $severity,
        'disabled' => $disabled,
        'extra' => $extra,
        'notes' => $notes,
    ];

    if (array_key_exists('alert_operation_id', $data)) {
        $v = $data['alert_operation_id'];
        $saveData['alert_operation_id'] = ($v === null || $v === '') ? null : (int) $v;
    }

    if (array_key_exists('invert_map', $data)) {
        $saveData['invert_map'] = filter_var($data['invert_map'], FILTER_VALIDATE_BOOLEAN);
    }

    if (array_key_exists('proc', $data)) {
        $saveData['proc'] = strip_tags((string) $data['proc']);
    }

    if (array_key_exists('notify_per_entity', $data)) {
        $saveData['notify_per_entity'] = filter_var($data['notify_per_entity'], FILTER_VALIDATE_BOOLEAN);
    }

    if (array_key_exists('max_entities', $data)) {
        $maxEntities = $data['max_entities'];
        $saveData['max_entities'] = ($maxEntities === null || $maxEntities === '') ? null : max(1, (int) $maxEntities);
    }

    if (is_numeric($rule_id)) {
        $alertRule = \App\Models\AlertRule::find($rule_id);
        if (! $alertRule) {
            return api_error(500, 'Failed to update existing alert rule');
        }

        $alertRule->fill($saveData);
        if (! $alertRule->save()) {
            return api_error(500, 'Failed to update existing alert rule');
        }
    } else {
        $alertRule = \App\Models\AlertRule::create($saveData);
        if (! $alertRule?->id) {
            return api_error(500, 'Failed to create new alert rule');
        }
        $rule_id = $alertRule->id;
    }

    $alertRule->devices()->sync($devices);
    $alertRule->groups()->sync($groups);
    $alertRule->locations()->sync($locations);

    if (array_key_exists('default_operation_step_duration', $data) && $alertRule->alert_operation_id) {
        $opSec = $defaultOperationStepDuration !== null ? max(0, (int) $defaultOperationStepDuration) : null;
        \App\Models\AlertOperation::query()->whereKey($alertRule->alert_operation_id)->update([
            'default_operation_step_duration_seconds' => $opSec,
        ]);
    }

    if (! array_key_exists('alert_operation_id', $data) && is_array($operations)) {
        try {
            api_assign_rule_alert_operation_from_legacy_api((int) $rule_id, $operations, $name, $defaultOperationStepDuration, $operationNotificationsSuppressed);
        } catch (\InvalidArgumentException $e) {
            return api_error(400, $e->getMessage());
        } catch (\Throwable) {
            return api_error(500, 'Failed to save alert rule operations');
        }
    }

    return api_success_noresult(200);
}

function delete_rule(Illuminate\Http\Request $request)
{
    $rule_id = $request->route('id');
    if (is_numeric($rule_id)) {
        $rule = \App\Models\AlertRule::find($rule_id);
        if ($rule && $rule->delete()) {
            return api_success_noresult(200, 'Alert rule has been removed');
        } else {
            return api_success_noresult(200, 'No alert rule by that ID');
        }
    }

    return api_error(400, 'Invalid rule id has been provided');
}

/**
 * @return \Illuminate\Support\Collection<int, AlertFault>
 */
function api_alert_fault_action_targets(int $fault_id, int $device_id, int $rule_id): \Illuminate\Support\Collection
{
    $rule = \App\Models\AlertRule::query()->find($rule_id);
    if ($rule !== null && AlertUtil::shouldNotifyPerEntity(
        $rule,
        AlertUtil::openEntityCountForRuleDevice($rule_id, $device_id)
    )) {
        return AlertFault::query()->whereKey($fault_id)->get();
    }

    return AlertFault::query()
        ->where('device_id', $device_id)
        ->where('rule_id', $rule_id)
        ->where('open', 1)
        ->get();
}

function ack_alert(Illuminate\Http\Request $request)
{
    $fault_id = $request->route('id');
    $data = json_decode($request->getContent(), true);

    if (! is_numeric($fault_id)) {
        return api_error(400, 'Invalid fault has been provided');
    }

    $fault = AlertFault::query()->find($fault_id);
    if ($fault === null) {
        return api_success_noresult(200, 'No Alert by that ID');
    }

    if ($request->user()->cannot('update', \App\Models\Alert::firstOrNew(['rule_id' => $fault->rule_id, 'device_id' => $fault->device_id]))) {
        return api_error(403, 'Insufficient permissions to update this alert');
    }

    $targets = api_alert_fault_action_targets((int) $fault->id, (int) $fault->device_id, (int) $fault->rule_id);

    $updated = false;
    foreach ($targets as $target) {
        $note = $target->note;
        $info = $target->info ?: [];
        if (! empty($note)) {
            $note .= PHP_EOL;
        }
        $note .= date(LibrenmsConfig::get('dateformat.long')) . ' - Ack (' . Auth::user()->username . ") {$data['note']}";
        $info['until_clear'] = $data['until_clear'];

        $target->state = AlertState::ACKNOWLEDGED;
        $target->note = $note;
        $target->info = $info;
        $updated = $target->save() || $updated;
    }

    if ($updated) {
        $rule = \App\Models\AlertRule::query()->find($fault->rule_id);
        if ($rule !== null) {
            new AlertRules($fault->device_id)->syncAlertState($rule);
        }

        return api_success_noresult(200, 'Alert has been acknowledged');
    } else {
        return api_success_noresult(200, 'No Alert by that ID');
    }
}

function unmute_alert(Illuminate\Http\Request $request)
{
    $fault_id = $request->route('id');
    $data = json_decode($request->getContent(), true);

    if (! is_numeric($fault_id)) {
        return api_error(400, 'Invalid fault has been provided');
    }

    $fault = AlertFault::query()->find($fault_id);
    if ($fault === null) {
        return api_success_noresult(200, 'No alert by that ID');
    }

    if ($request->user()->cannot('update', \App\Models\Alert::firstOrNew(['rule_id' => $fault->rule_id, 'device_id' => $fault->device_id]))) {
        return api_error(403, 'Insufficient permissions to update this alert');
    }

    $targets = api_alert_fault_action_targets((int) $fault->id, (int) $fault->device_id, (int) $fault->rule_id);

    $updated = false;
    foreach ($targets as $target) {
        $note = $target->note;
        if (! empty($note)) {
            $note .= PHP_EOL;
        }
        $note .= date(LibrenmsConfig::get('dateformat.long')) . ' - Ack (' . Auth::user()->username . ") {$data['note']}";

        $target->state = AlertState::ACTIVE;
        $target->note = $note;
        $updated = $target->save() || $updated;
    }

    if ($updated) {
        $rule = \App\Models\AlertRule::query()->find($fault->rule_id);
        if ($rule !== null) {
            new AlertRules($fault->device_id)->syncAlertState($rule);
        }

        return api_success_noresult(200, 'Alert has been unmuted');
    } else {
        return api_success_noresult(200, 'No alert by that ID');
    }
}

function get_inventory(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    // use hostname as device_id if it's all digits
    $device = DeviceCache::get($hostname);

    return check_device_permission($device->device_id, function () use ($request, $device) {
        $sql = '';
        $params = [];
        if ($request->input('entPhysicalClass')) {
            $sql .= ' AND entPhysicalClass=?';
            $params[] = $request->input('entPhysicalClass');
        }

        if ($request->input('entPhysicalContainedIn')) {
            $sql .= ' AND entPhysicalContainedIn=?';
            $params[] = $request->input('entPhysicalContainedIn');
        } else {
            $sql .= ' AND entPhysicalContainedIn="0"';
        }

        if (! $device->exists) {
            return api_error(400, 'Invalid device provided');
        }
        $sql .= ' AND `device_id`=?';
        $params[] = $device->device_id;
        $inventory = dbFetchRows("SELECT * FROM `entPhysical` WHERE 1 $sql", $params);

        return api_success($inventory, 'inventory');
    });
}

function get_inventory_for_device(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    // use hostname as device_id if it's all digits
    $device_id = DeviceCache::get($hostname)->device_id;

    return check_device_permission($device_id, function ($device_id) {
        $params = [];
        $sql = 'SELECT * FROM `entPhysical` WHERE device_id = ?';
        $params[] = $device_id;
        $inventory = dbFetchRows($sql, $params);

        return api_success($inventory, 'inventory');
    });
}

function search_oxidized(Illuminate\Http\Request $request)
{
    $search_in_conf_textbox = $request->route('searchstring');
    $result = new \App\ApiClients\Oxidized()->searchConfigs($search_in_conf_textbox);

    if (! $result) {
        return api_error(404, 'Received no data from Oxidized');
    } else {
        return api_success($result, 'nodes');
    }
}

function get_oxidized_config(Illuminate\Http\Request $request)
{
    $hostname = $request->route('device_name');
    $device = DeviceCache::get($hostname);
    if (! $device || Gate::denies('configBackupView', $device)) {
        return api_error(403, 'Insufficient permissions');
    }

    $node_info = json_decode(new \App\ApiClients\Oxidized()->getContent('/node/show/' . $hostname . '?format=json'), true);
    $result = json_decode(new \App\ApiClients\Oxidized()->getContent('/node/fetch/' . $node_info['full_name'] . '?format=json'), true);
    if (! $result) {
        return api_error(404, 'Received no data from Oxidized');
    } else {
        return api_success($result, 'config');
    }
}

function list_oxidized(Illuminate\Http\Request $request)
{
    $return = [];
    $devices = Device::query()
        ->with(['attribs', 'location'])
        ->where('disabled', 0)
        ->hasAccess($request->user())
        ->when($request->route('hostname'), fn ($query, $hostname) => $query->where('hostname', $hostname))
        ->whereNotIn('type', LibrenmsConfig::get('oxidized.ignore_types', []))
        ->whereNotIn('os', LibrenmsConfig::get('oxidized.ignore_os', []))
        ->whereAttributeDisabled('override_Oxidized_disable')
        ->select(['devices.device_id', 'hostname', 'sysName', 'sysDescr', 'sysObjectID', 'hardware', 'os', 'ip', 'location_id', 'purpose', 'notes', 'poller_group'])
        ->get();

    /** @var Device $device */
    foreach ($devices as $device) {
        $output = [
            'hostname' => $device->hostname,
            'os' => $device->os,
            'ip' => $device->ip,
        ];
        $custom_ssh_port = $device->getAttrib('override_device_ssh_port');
        if (! empty($custom_ssh_port)) {
            $output['ssh_port'] = $custom_ssh_port;
        }
        $custom_telnet_port = $device->getAttrib('override_device_telnet_port');
        if (! empty($custom_telnet_port)) {
            $output['telnet_port'] = $custom_telnet_port;
        }
        // Pre-populate the group with the default
        if (LibrenmsConfig::get('oxidized.group_support') === true && ! empty(LibrenmsConfig::get('oxidized.default_group'))) {
            $output['group'] = LibrenmsConfig::get('oxidized.default_group');
        }

        foreach (LibrenmsConfig::get('oxidized.maps') as $maps_column => $maps) {
            // Based on Oxidized group support we can apply groups by setting group_support to true
            if ($maps_column == 'group' && LibrenmsConfig::get('oxidized.group_support', true) !== true) {
                continue;
            }

            foreach ($maps as $field_type => $fields) {
                if ($field_type == 'sysname') {
                    $value = $device->sysName; // fix typo in previous code forcing users to use sysname instead of sysName
                } elseif ($field_type == 'location') {
                    $value = $device->location?->location;
                } else {
                    $value = $device->$field_type;
                }

                foreach ($fields as $field) {
                    if (isset($field['regex']) && preg_match($field['regex'] . 'i', (string) $value)) {
                        $output[$maps_column] = $field['value'] ?? $field[$maps_column];  // compatibility with old format
                        break;
                    } elseif (isset($field['match']) && $field['match'] == $value) {
                        $output[$maps_column] = $field['value'] ?? $field[$maps_column]; // compatibility with old format
                        break;
                    }
                }
            }
        }
        //Exclude groups from being sent to Oxidized
        if (isset($output['group']) && in_array($output['group'], LibrenmsConfig::get('oxidized.ignore_groups'))) {
            continue;
        }

        $return[] = $output;
    }

    return response()->json($return, 200, [], JSON_PRETTY_PRINT);
}

function list_bills(Illuminate\Http\Request $request)
{
    $bills = [];
    $bill_id = $request->route('bill_id');
    $bill_ref = $request->input('ref');
    $bill_custid = $request->input('custid');
    $period = $request->input('period');
    $param = [];
    $sql = '';

    if (! empty($bill_custid)) {
        $sql .= '`bill_custid` = ?';
        $param[] = $bill_custid;
    } elseif (! empty($bill_ref)) {
        $sql .= '`bill_ref` = ?';
        $param[] = $bill_ref;
    } elseif (is_numeric($bill_id)) {
        $sql .= '`bill_id` = ?';
        $param[] = $bill_id;
    } else {
        $sql = '1';
    }
    if (Gate::denies('viewAll', \App\Models\Bill::class)) {
        $sql .= ' AND `bill_id` IN (SELECT `bill_id` FROM `bill_perms` WHERE `user_id` = ?)';
        $param[] = Auth::id();
    }

    if ($period === 'previous') {
        $select = 'SELECT bills.bill_autoadded, bills.bill_cdr, bills.bill_custid, bills.bill_day, bills.bill_name,
            bills.bill_notes, bills.bill_quota, bills.bill_ref, bill_history.*, bill_history.traf_total as total_data,
            bill_history.traf_in as total_data_in, bill_history.traf_out as total_data_out, bill_history.updated as bill_last_calc
        ';
        $query = 'FROM `bills`
            INNER JOIN (SELECT bill_id, MAX(bill_hist_id) AS bill_hist_id FROM bill_history
                        WHERE bill_dateto < NOW() AND bill_dateto > subdate(NOW(), 40)
                        GROUP BY bill_id) qLastBills ON bills.bill_id = qLastBills.bill_id
            INNER JOIN bill_history ON qLastBills.bill_hist_id = bill_history.bill_hist_id
        ';
    } else {
        $select = "SELECT bills.*,
            IF(bills.bill_type = 'cdr', bill_cdr, bill_quota) AS bill_allowed
        ";
        $query = "FROM `bills`\n";
    }

    foreach (dbFetchRows("$select $query WHERE $sql ORDER BY `bill_name`", $param) as $bill) {
        $rate_data = $bill;
        $allowed = '';
        $used = '';
        $percent = '';
        $overuse = '';

        if (strtolower((string) $bill['bill_type']) == 'cdr') {
            $allowed = Number::formatSi($bill['bill_cdr'], 2, 0, '') . 'bps';
            $used = Number::formatSi($rate_data['rate_95th'], 2, 0, '') . 'bps';
            if ($bill['bill_cdr'] > 0) {
                $percent = Number::calculatePercent($rate_data['rate_95th'], $bill['bill_cdr']);
            } else {
                $percent = '-';
            }
            $overuse = $rate_data['rate_95th'] - $bill['bill_cdr'];
            $overuse = (($overuse <= 0) ? '-' : Number::formatSi($overuse, 2, 0, ''));
        } elseif (strtolower((string) $bill['bill_type']) == 'quota') {
            $allowed = Billing::formatBytes($bill['bill_quota']);
            $used = Billing::formatBytes($rate_data['total_data']);
            if ($bill['bill_quota'] > 0) {
                $percent = Number::calculatePercent($rate_data['total_data'], $bill['bill_quota']);
            } else {
                $percent = '-';
            }
            $overuse = $rate_data['total_data'] - $bill['bill_quota'];
            $overuse = (($overuse <= 0) ? '-' : Billing::formatBytes($overuse));
        }
        $bill['allowed'] = $allowed;
        $bill['used'] = $used;
        $bill['percent'] = $percent;
        $bill['overuse'] = $overuse;

        $bill['ports'] = dbFetchRows('SELECT `D`.`device_id`,`P`.`port_id`,`P`.`ifName` FROM `bill_ports` AS `B`, `ports` AS `P`, `devices` AS `D` WHERE `B`.`bill_id` = ? AND `P`.`port_id` = `B`.`port_id` AND `D`.`device_id` = `P`.`device_id`', [$bill['bill_id']]);

        $bills[] = $bill;
    }

    return api_success($bills, 'bills');
}

function get_bill_graph(Illuminate\Http\Request $request)
{
    $bill_id = $request->route('bill_id');
    $graph_type = $request->route('graph_type');
    if ($graph_type == 'monthly') {
        $graph_type = 'historicmonthly';
    }

    $vars = [
        'type' => "bill_$graph_type",
        'id' => $bill_id,
    ];

    return check_bill_permission($bill_id, fn () => api_get_graph($request, $vars));
}

function get_bill_graphdata(Illuminate\Http\Request $request)
{
    $bill_id = $request->route('bill_id');

    return check_bill_permission($bill_id, function ($bill_id) use ($request) {
        $graph_type = $request->route('graph_type');
        if ($graph_type == 'bits') {
            $from = $request->input('from', time() - 60 * 60 * 24);
            $to = $request->input('to', time());
            $reducefactor = $request->input('reducefactor');

            $graph_data = Billing::getBitsGraphData($bill_id, $from, $to, $reducefactor);
        } elseif ($graph_type == 'monthly') {
            $graph_data = Billing::getHistoricTransferGraphData($bill_id);
        }

        if (! isset($graph_data)) {
            return api_error(400, "Unsupported graph type $graph_type");
        } else {
            return api_success($graph_data, 'graph_data');
        }
    });
}

function get_bill_history(Illuminate\Http\Request $request)
{
    $bill_id = $request->route('bill_id');

    return check_bill_permission($bill_id, function ($bill_id) {
        $result = dbFetchRows('SELECT * FROM `bill_history` WHERE `bill_id` = ? ORDER BY `bill_datefrom` DESC LIMIT 24', [$bill_id]);

        return api_success($result, 'bill_history');
    });
}

function get_bill_history_graph(Illuminate\Http\Request $request)
{
    $bill_id = $request->route('bill_id');
    $bill_hist_id = $request->route('bill_hist_id');
    $graph_type = $request->route('graph_type');

    $vars = [
        'type' => "bill_$graph_type",
        'id' => $bill_id,
        'bill_hist_id' => $bill_hist_id,
    ];

    switch ($graph_type) {
        case 'bits':
            $vars['type'] = 'bill_historicbits';
            $vars['reducefactor'] = $request->input('reducefactor');
            break;

        case 'day':
        case 'hour':
            $vars['imgtype'] = $graph_type;
            $vars['type'] = 'bill_historictransfer';
            break;

        default:
            return api_error(400, "Unknown Graph Type $graph_type");
    }

    return check_bill_permission($bill_id, fn () => api_get_graph($request, $vars));
}

function get_bill_history_graphdata(Illuminate\Http\Request $request)
{
    $bill_id = $request->route('bill_id');

    return check_bill_permission($bill_id, function ($bill_id) use ($request) {
        $bill_hist_id = $request->route('bill_hist_id');
        $graph_type = $request->route('graph_type');

        switch ($graph_type) {
            case 'bits':
                $reducefactor = $request->input('reducefactor');

                $graph_data = Billing::getHistoryBitsGraphData($bill_id, $bill_hist_id, $reducefactor);
                break;
            case 'day':
            case 'hour':
                $graph_data = Billing::getBandwidthGraphData($bill_id, $bill_hist_id, null, null, $graph_type);
                break;
        }

        return ! isset($graph_data) ?
               api_error(400, "Unsupported graph type $graph_type") :
               api_success($graph_data, 'graph_data');
    });
}

function delete_bill(Illuminate\Http\Request $request)
{
    $bill_id = $request->route('bill_id');

    if ($bill_id < 1) {
        return api_error(400, 'Could not remove bill with id ' . $bill_id . '. Invalid id');
    }

    $bill = \App\Models\Bill::find($bill_id);
    if ($bill === null) {
        return api_error(400, 'Could not remove bill with id ' . $bill_id);
    }

    if ($request->user()->cannot('delete', $bill)) {
        return api_error(403, 'Insufficient permissions to delete this bill');
    }

    $res = \App\Models\Bill::where('bill_id', $bill_id)->delete();
    if ($res == 1) {
        \App\Models\BillPort::where('bill_id', $bill_id)->delete();
        \App\Models\BillData::where('bill_id', $bill_id)->delete();
        \App\Models\BillHistory::where('bill_id', $bill_id)->delete();
        \App\Models\BillPerm::where('bill_id', $bill_id)->delete();

        return api_success_noresult(200, 'Bill has been removed');
    }

    return api_error(400, 'Could not remove bill with id ' . $bill_id);
}

function check_bill_key_value($bill_key, $bill_value)
{
    $bill_types = ['quota', 'cdr'];

    switch ($bill_key) {
        case 'bill_type':
            if (! in_array($bill_value, $bill_types)) {
                return api_error(400, "Invalid value for $bill_key: $bill_value. Allowed: quota,cdr");
            }
            break;
        case 'bill_cdr':
            if (! is_numeric($bill_value)) {
                return api_error(400, "Invalid value for $bill_key. Must be numeric.");
            }
            break;
        case 'bill_day':
            if ($bill_value < 1 || $bill_value > 31) {
                return api_error(400, "Invalid value for $bill_key. range: 1-31");
            }
            break;
        case 'bill_quota':
            if (! is_numeric($bill_value)) {
                return api_error(400, "Invalid value for $bill_key. Must be numeric");
            }
            break;
        default:
    }

    return true;
}

function create_edit_bill(Illuminate\Http\Request $request)
{
    $data = json_decode($request->getContent(), true);
    if (! $data) {
        return api_error(500, 'Invalid JSON data');
    }
    //check ports
    $ports_add = null;
    if (array_key_exists('ports', $data)) {
        $ports_add = [];
        $ports = $data['ports'];
        foreach ($ports as $port_id) {
            $port = Port::find($port_id);
            if ($port === null) {
                return api_error(500, 'Port ' . $port_id . ' does not exists');
            }
            if ($request->user()->cannot('view', $port)) {
                return api_error(403, 'Insufficient permissions to access port ' . $port_id);
            }
            $ports_add[] = $port_id;
        }
    }

    $bill = [];
    //find existing bill for update
    $bill_id = (int) ($data['bill_id'] ?? 0);
    $bills = dbFetchRows("SELECT * FROM `bills` WHERE `bill_id` = $bill_id LIMIT 1");

    // update existing bill
    if (is_array($bills) && count($bills) == 1) {
        if ($request->user()->cannot('update', \App\Models\Bill::find($bill_id))) {
            return api_error(403, 'Insufficient permissions to update this bill');
        }

        $bill = $bills[0];

        foreach ($data as $bill_key => $bill_value) {
            $res = check_bill_key_value($bill_key, $bill_value);
            if ($res === true) {
                $bill[$bill_key] = $bill_value;
            } else {
                return $res;
            }
        }
        $update_data = [
            'bill_name' => $bill['bill_name'],
            'bill_type' => $bill['bill_type'],
            'bill_cdr' => $bill['bill_cdr'],
            'bill_day' => $bill['bill_day'],
            'bill_quota' => $bill['bill_quota'],
            'bill_custid' => $bill['bill_custid'],
            'bill_ref' => $bill['bill_ref'],
            'bill_notes' => $bill['bill_notes'],
            'dir_95th' => $bill['dir_95th'],
        ];
        $update = dbUpdate($update_data, 'bills', 'bill_id=?', [$bill_id]);
        if ($update === false || $update < 0) {
            return api_error(500, 'Failed to update existing bill');
        }
    } else {
        // create new bill
        if (array_key_exists('bill_id', $data)) {
            return api_error(500, 'Argument bill_id is not allowed on bill create (auto assigned)');
        }

        $bill_keys = [
            'bill_name',
            'bill_type',
            'bill_cdr',
            'bill_day',
            'bill_quota',
            'bill_custid',
            'bill_ref',
            'bill_notes',
            'dir_95th',
        ];

        if ($data['bill_type'] == 'quota') {
            $data['bill_cdr'] = 0;
        }
        if ($data['bill_type'] == 'cdr') {
            $data['bill_quota'] = 0;
        }

        $missing_keys = '';
        $missing = array_diff_key(array_flip($bill_keys), $data);
        if (count($missing) > 0) {
            foreach ($missing as $missing_key => $dummy) {
                $missing_keys .= " $missing_key";
            }

            return api_error(500, 'Missing parameters: ' . $missing_keys);
        }

        foreach ($bill_keys as $bill_key) {
            $res = check_bill_key_value($bill_key, $data[$bill_key]);
            if ($res === true) {
                $bill[$bill_key] = $data[$bill_key];
            } else {
                return $res;
            }
        }

        $bill_id = dbInsert(
            [
                'bill_name' => $bill['bill_name'],
                'bill_type' => $bill['bill_type'],
                'bill_cdr' => $bill['bill_cdr'],
                'bill_day' => $bill['bill_day'],
                'bill_quota' => $bill['bill_quota'],
                'bill_custid' => $bill['bill_custid'],
                'bill_ref' => $bill['bill_ref'],
                'bill_notes' => $bill['bill_notes'],
                'dir_95th' => $bill['dir_95th'],
            ],
            'bills'
        );

        if ($bill_id === null) {
            return api_error(500, 'Failed to create new bill');
        }
    }

    // set previously checked ports
    if (is_array($ports_add)) {
        \App\Models\BillPort::where('bill_id', $bill_id)->delete();
        if (count($ports_add) > 0) {
            foreach ($ports_add as $port_id) {
                dbInsert(['bill_id' => $bill_id, 'port_id' => $port_id, 'bill_port_autoadded' => 0], 'bill_ports');
            }
        }
    }

    return api_success($bill_id, 'bill_id');
}

function update_device(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    if ($request->user()->cannot('update', $device)) {
        return api_error(403, 'Insufficient permissions to update this device');
    }

    $data = json_decode($request->getContent(), true);
    $bad_fields = ['device_id', 'hostname'];
    if (empty($data['field'])) {
        return api_error(400, 'Device field to patch has not been supplied');
    }

    if (is_string($data['field']) && in_array($data['field'], $bad_fields, true)) {
        return api_error(500, 'Device field is not allowed to be updated');
    }

    if (is_array($data['field']) && is_array($data['data'] ?? null)) {
        foreach ($data['field'] as $tmp_field) {
            if (in_array($tmp_field, $bad_fields, true)) {
                return api_error(500, 'Device field is not allowed to be updated');
            }
        }
        if (count($data['field']) === count($data['data'])) {
            $update = [];
            for ($x = 0; $x < count($data['field']); $x++) {
                $field = $data['field'][$x];
                $update[$field] = $data['data'][$x];
            }
            if (update_device_fields($device, $update)) {
                return api_success_noresult(200, 'Device fields have been updated');
            }

            return api_error(500, 'Device fields failed to be updated');
        }

        return api_error(500, 'Device fields failed to be updated as the number of fields (' . count($data['field']) . ') does not match the supplied data (' . count($data['data']) . ')');
    }

    if (! is_string($data['field'])) {
        return api_error(400, 'Device field must be a string or an array of fields with matching data');
    }

    if (update_device_fields($device, [$data['field'] => $data['data'] ?? null])) {
        return api_success_noresult(200, 'Device ' . $data['field'] . ' field has been updated');
    }

    return api_error(500, 'Device ' . $data['field'] . ' field failed to be updated');
}

function update_device_fields(\App\Models\Device $device, array $update): bool
{
    return \Illuminate\Support\Facades\DB::transaction(function () use ($device, $update): bool {
        $snmpFields = [
            'snmpver', 'community', 'authlevel', 'authname', 'authpass', 'authalgo', 'cryptopass', 'cryptoalgo',
            'port', 'transport', 'timeout', 'retries', 'port_association_mode', 'snmp_disable',
        ];
        $snmp = Arr::only($update, $snmpFields);
        $update = Arr::except($update, $snmpFields);

        if ($snmp) {
            update_device_snmp($device, $snmp);
        }

        if (array_key_exists('location', $update)) {
            $update['location_id'] = Location::firstOrCreate(['location' => $update['location']])->id;
            unset($update['location']);
        }

        if (array_key_exists('snmp_disable', $snmp)) {
            app(\App\Actions\Device\SetDeviceAvailability::class)->execute($device, false);
        }

        if (! $device->fill($update)->save()) {
            throw new \RuntimeException('Failed to update device');
        }

        return true;
    });
}

/**
 * Update SNMP settings independently, validating complete credentials after merging v3 updates.
 *
 * @param  array<string, mixed>  $input
 */
function update_device_snmp(Device $device, array $input): void
{
    // Find existing polling method with the same time, locking in case we update it
    $pollingMethod = $device->pollingMethods()->where('method_type', PollingMethodType::Snmp->value)->lockForUpdate()->first();
    // Find existing secret, locking in case we update it
    $oldSecret = $pollingMethod?->secret_id === null ? null : Secret::whereKey($pollingMethod->secret_id)->lockForUpdate()->firstOrFail();
    // Determine whether existing secret is a default option that cannot be deleted
    $oldSecretIsDefault = $oldSecret !== null
        && in_array((int) $oldSecret->id, array_map(intval(...), (array) LibrenmsConfig::get('snmp.default_credentials', [])), true);

    // Validate the request fields that affect SNMP method state before processing credentials.
    Validator::make($input, [
        'snmpver' => ['sometimes', 'required', 'in:v1,v2c,v3'],
        'snmp_disable' => ['sometimes', 'required', 'boolean'],
    ])->validate();

    // Disabling SNMP on a device with no SNMP method requires no method to be created.
    if ($pollingMethod === null && count($input) === 1 && ! empty($input['snmp_disable'])) {
        return;
    }

    $v3Fields = ['authlevel', 'authname', 'authpass', 'authalgo', 'cryptopass', 'cryptoalgo'];
    $inputVersion = $input['snmpver'] ?? null;
    // Determine the secret type from the input or existing secret.
    $secretType = get_device_snmp_secret_type($inputVersion, $oldSecret, Arr::only($input, ['community', ...$v3Fields]));
    if (! in_array($secretType, [SecretType::SnmpCommunity, SecretType::SnmpV3], true)) {
        throw \Illuminate\Validation\ValidationException::withMessages(['snmpver' => 'Select an SNMP version and provide its credentials.']);
    }
    $newCredentials = Arr::only($input, $secretType === SecretType::SnmpV3 ? $v3Fields : ['community']);

    // Resolve credentials to an existing secret or create/update one as permitted.
    $secret = update_device_snmp_secret($device, $secretType, $newCredentials, $inputVersion, $oldSecret, $oldSecretIsDefault, $pollingMethod);

    // Fail if no SNMP method exists and no credentials are provided (we already return above if SNMP is disabled).
    if ($pollingMethod === null && $secret === null) {
        throw \Illuminate\Validation\ValidationException::withMessages(['snmpver' => 'Provide SNMP credentials to configure this device.']);
    }
    // Fail if SNMP is enabled, and we have not managed to find existing attached credentials or create new ones.
    if (array_key_exists('snmp_disable', $input) && ! (bool) $input['snmp_disable'] && $secret === null) {
        throw \Illuminate\Validation\ValidationException::withMessages(['snmp_disable' => 'Provide SNMP credentials to enable SNMP.']);
    }

    // Update the polling method with only its settings and secret.
    $settings = Arr::only($input, ['port', 'transport', 'timeout', 'retries', 'port_association_mode']);
    $enabled = array_key_exists('snmp_disable', $input) ? ! (bool) $input['snmp_disable'] : null;
    update_device_snmp_polling_method($device, $settings, $enabled, $inputVersion, $secret, $pollingMethod);

    // Delete the old secret if it is unused and not a default.
    // We must do this after the polling method is saved, otherwise the polling method will be locked for update.
    if ($oldSecret !== null
        && $secret !== null
        && $oldSecret->id !== $secret->id
        && ! $oldSecretIsDefault
        && ! DevicePollingMethod::where('secret_id', $oldSecret->id)->lockForUpdate()->exists()
    ) {
        if (request()->user()->can('delete', $oldSecret)) {
            if (! $oldSecret->delete()) {
                throw new \RuntimeException('Failed to delete unused SNMP credentials');
            }
        } else {
            Log::warning('Unable to delete unused SNMP secret: insufficient permissions', ['secret_id' => $oldSecret->id]);
        }
    }

    // Clear the relation to force a fresh query on the next access
    $device->unsetRelation('pollingMethods');
}

/**
 * Determine the secret type from the requested SNMP version, existing secret, or credentials.
 *
 * @param  array<string, mixed>  $credentials
 */
function get_device_snmp_secret_type(?string $version, ?Secret $oldSecret, array $credentials): SecretType
{
    // An explicitly requested version takes precedence over existing credentials.
    if ($version !== null) {
        return $version === 'v3' ? SecretType::SnmpV3 : SecretType::SnmpCommunity;
    }

    // Otherwise keep the current secret type to support partial credential updates.
    if ($oldSecret !== null) {
        return $oldSecret->secret_type;
    }

    // For a new method, prefer community if provided, else snmpv3
    return array_key_exists('community', $credentials) ? SecretType::SnmpCommunity : SecretType::SnmpV3;
}

/**
 * Find a matching secret or save the validated SNMP credentials.
 *
 * @param  array<string, mixed>  $credentials
 */
function update_device_snmp_secret(
    Device $device,
    SecretType $type,
    array $credentials,
    ?string $version,
    ?Secret $oldSecret,
    bool $oldSecretIsDefault,
    ?DevicePollingMethod $method,
): ?Secret {
    $secret = $oldSecret;
    // Keep the existing secret when this update does not change its type or credentials.
    if (! $credentials && ($version === null || $oldSecret?->secret_type === $type)) {
        return $secret;
    }

    // Partial v3 updates must include the existing fields before validating the complete credentials.
    if ($type === SecretType::SnmpV3 && $oldSecret?->secret_type === SecretType::SnmpV3) {
        try {
            $credentials = array_replace($oldSecret->data, Arr::except($credentials, ['community']));
        } catch (SecretDecryptionException) {
            Log::warning('Unable to decrypt existing SNMP secret while updating credentials', ['secret_id' => $oldSecret->id]);
        }
    }

    $validated = Validator::make($credentials, $type->definition()->rules())->validate();
    $data = $type->data($validated);
    // Reuse an accessible secret with identical credentials rather than creating a duplicate.
    $secret = Secret::hasAccess(request()->user())->where('secret_type', $type)->get()
        ->first(function (Secret $candidate) use ($type, $data, $oldSecret) {
            try {
                if ($oldSecret !== null && $candidate->id === $oldSecret->id) {
                    $candidate = $oldSecret;
                }

                return $type->data($candidate->data) == $data;
            } catch (SecretDecryptionException) {
                Log::warning('Unable to decrypt SNMP secret while matching credentials', ['secret_id' => $candidate->id]);

                return false;
            }
        });

    if ($secret !== null) {
        return $secret;
    }

    // Update the old secret only when it is private, non-default, and editable; otherwise create one.
    if ($oldSecret !== null
        && $oldSecret->secret_type === $type
        && ! $oldSecretIsDefault
        && ! DevicePollingMethod::where('secret_id', $oldSecret->id)
            ->where('id', '!=', $method->getKey())
            ->lockForUpdate()->exists()
        && request()->user()->can('update', $oldSecret)
    ) {
        $secret = $oldSecret;
    } else {
        if (request()->user()->cannot('create', Secret::class)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Insufficient permissions to create credentials');
        }
        $secret = new Secret([
            'description' => Secret::defaultDescription(PollingMethodType::Snmp, $device->hostname),
            'secret_type' => $type,
        ]);
    }

    $secret->data = $data->toArray();
    if (! $secret->save()) {
        throw new \RuntimeException($secret->exists ? 'Failed to update SNMP credentials' : 'Failed to save SNMP credentials');
    }

    return $secret;
}

/**
 * Apply the polling settings and save the SNMP polling method.
 *
 * @param  array<string, mixed>  $settings
 */
function update_device_snmp_polling_method(
    Device $device,
    array $settings,
    ?bool $enabled,
    ?string $version,
    ?Secret $secret,
    ?DevicePollingMethod $method,
): void {
    $snmp = new SnmpPollingMethod;
    // Accept the legacy numeric port association mode and normalize it to its name.
    if (isset($settings['port_association_mode']) && is_numeric($settings['port_association_mode'])) {
        $settings['port_association_mode'] = PortAssociationMode::getName((int) $settings['port_association_mode']) ?? $settings['port_association_mode'];
    }
    Validator::make($settings, Arr::only($snmp->definition()->rules(), array_keys($settings)))->validate();
    $overrides = $snmp->definition()->filterOverrides($settings);

    // Create new methods disabled; only change the state when the request explicitly includes it.
    $method ??= new DevicePollingMethod([
        'method_type' => PollingMethodType::Snmp,
        'enabled' => false,
        'affects_availability' => $snmp->defaultAffectsAvailability(),
    ]);
    // Replace only submitted settings, preserving all other existing overrides.
    $method->settings = array_replace(Arr::except($method->settings ?? [], array_keys($settings)), $overrides);
    if ($version !== null) {
        $method->settings = array_replace($method->settings, ['version' => $version === 'v3' ? 'v2c' : $version]);
    }
    if ($enabled !== null) {
        $method->enabled = $enabled;
    }
    if ($secret !== null) {
        $method->secret()->associate($secret);
    }
    if (! $device->pollingMethods()->save($method)) {
        throw new \RuntimeException('Failed to save SNMP polling method');
    }
}

function rename_device(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);
    $new_hostname = $request->route('new_hostname');

    if (empty($new_hostname)) {
        return api_error(500, 'Missing new hostname');
    } elseif (! $device->exists) {
        return api_error(404, 'Existing device not found');
    } elseif ($request->user()->cannot('update', $device)) {
        return api_error(403, 'Insufficient permissions to update this device');
    } elseif (! \LibreNMS\Util\Validate::hostname($new_hostname) && ! IP::isValid($new_hostname)) {
        return api_error(400, 'Invalid hostname or IP: ' . $new_hostname);
    } else {
        try {
            $device->hostname = $new_hostname;
            $device->save();
        } catch (HostRenameException $e) {
            return api_error(500, $e->getMessage());
        } catch (\Throwable) {
            return api_error(500, 'Device failed to be renamed');
        }

        return api_success_noresult(200, 'Device has been renamed');
    }
}

function add_port_group(Illuminate\Http\Request $request)
{
    $data = json_decode($request->getContent(), true);
    if (json_last_error() || ! is_array($data)) {
        return api_error(400, "We couldn't parse the provided json. " . json_last_error_msg());
    }

    $rules = [
        'name' => 'required|string|unique:port_groups',
    ];

    $v = Validator::make($data, $rules);
    if ($v->fails()) {
        return api_error(422, $v->messages());
    }

    $portGroup = new PortGroup(['name' => $data['name'], 'desc' => $data['desc']]);
    $portGroup->save();

    return api_success($portGroup->id, 'id', 'Port group ' . $portGroup->name . ' created', 201);
}

function get_port_groups(Illuminate\Http\Request $request)
{
    $groups = PortGroup::hasAccess(Auth::user())->orderBy('name')->get();

    if ($groups->isEmpty()) {
        return api_error(404, 'No port groups found');
    }

    return api_success($groups->makeHidden('pivot')->toArray(), 'groups', 'Found ' . $groups->count() . ' port groups');
}

function get_ports_by_group(Illuminate\Http\Request $request)
{
    $name = $request->route('name');
    if (! $name) {
        return api_error(400, 'No port group name provided');
    }

    $port_group = ctype_digit($name) ? PortGroup::find($name) : PortGroup::where('name', $name)->first();

    if (empty($port_group)) {
        return api_error(404, 'Port group not found');
    }

    if ($request->user()->cannot('view', $port_group)) {
        return api_error(403, 'Insufficient permissions to access this port group');
    }

    $ports = $port_group->ports()->hasAccess($request->user())->get($request->input('full') ? ['*'] : ['ports.port_id']);

    if ($ports->isEmpty()) {
        return api_error(404, 'No ports found in group ' . $name);
    }

    return api_success($ports->makeHidden('pivot')->toArray(), 'ports');
}

function assign_port_group(Illuminate\Http\Request $request)
{
    $port_group_id = $request->route('port_group_id');
    $data = json_decode($request->getContent(), true);
    $port_id_list = $data['port_ids'];

    if (json_last_error() || ! is_array($data)) {
        return api_error(400, "We couldn't parse the provided json. " . json_last_error_msg());
    }

    if (! isset($port_id_list)) {
        return api_error(400, "Missing data field 'port_ids' " . json_last_error_msg());
    }

    $port_group = PortGroup::find($port_group_id);
    if (! isset($port_group)) {
        return api_error(404, 'Port Group ID ' . $port_group_id . ' not found');
    }

    $port_group->ports()->attach($port_id_list);

    return api_success(200, 'Port Ids ' . implode(', ', $port_id_list) . ' have been added to Port Group Id ' . $port_group_id);
}

function remove_port_group(Illuminate\Http\Request $request)
{
    $port_group_id = $request->route('port_group_id');
    $data = json_decode($request->getContent(), true);
    $port_id_list = $data['port_ids'];

    if (json_last_error() || ! is_array($data)) {
        return api_error(400, "We couldn't parse the provided json. " . json_last_error_msg());
    }

    if (! isset($port_id_list)) {
        return api_error(400, "Missing data field 'port_ids' " . json_last_error_msg());
    }

    $port_group = PortGroup::find($port_group_id);
    if (! isset($port_group)) {
        return api_error(404, 'Port Group ID ' . $port_group_id . ' not found');
    }

    $port_group->ports()->detach($port_id_list);

    return api_success(200, 'Port Ids ' . implode(', ', $port_id_list) . ' have been removed from Port Group Id ' . $port_group_id);
}

function add_device_group(Illuminate\Http\Request $request)
{
    $data = json_decode($request->getContent(), true);
    if (json_last_error() || ! is_array($data)) {
        return api_error(400, "We couldn't parse the provided json. " . json_last_error_msg());
    }

    $rules = [
        'name' => 'required|string|unique:device_groups',
        'type' => 'required|in:dynamic,static',
        'devices' => 'array|present_if:type,static',
        'devices.*' => 'integer',
        'rules' => 'json|required_if:type,dynamic',
    ];

    $v = Validator::make($data, $rules);
    if ($v->fails()) {
        return api_error(422, $v->messages());
    }

    if (! empty($data['rules'])) {
        // Only use the rules if they are able to be parsed by the QueryBuilder
        $query = QueryBuilderParser::fromJson($data['rules'])->toSql();
        if (empty($query)) {
            return api_error(500, "We couldn't parse your rule");
        }
    }

    $deviceGroup = new DeviceGroup(['name' => $data['name'], 'type' => $data['type'], 'desc' => $data['desc']]);
    if ($data['type'] == 'dynamic') {
        $deviceGroup->rules = json_decode((string) $data['rules']);
    }
    $deviceGroup->save();

    if ($data['type'] == 'static') {
        $deviceGroup->devices()->sync($data['devices']);
    }

    return api_success($deviceGroup->id, 'id', 'Device group ' . $deviceGroup->name . ' created', 201);
}

function update_device_group(Illuminate\Http\Request $request)
{
    $data = json_decode($request->getContent(), true);
    if (json_last_error() || ! is_array($data)) {
        return api_error(400, "We couldn't parse the provided json. " . json_last_error_msg());
    }

    $name = $request->route('name');
    if (! $name) {
        return api_error(400, 'No device group name provided');
    }

    $deviceGroup = ctype_digit($name) ? DeviceGroup::find($name) : DeviceGroup::where('name', $name)->first();

    if (! $deviceGroup) {
        return api_error(404, "Device group $name not found");
    }

    $rules = [
        'name' => 'sometimes|string|unique:device_groups',
        'desc' => 'sometimes|string',
        'type' => 'sometimes|in:dynamic,static',
        'devices' => 'array|present_if:type,static',
        'devices.*' => 'integer',
        'rules' => 'json|required_if:type,dynamic',
    ];

    $v = Validator::make($data, $rules);
    if ($v->fails()) {
        return api_error(422, $v->messages());
    }

    if (! empty($data['rules'])) {
        // Only use the rules if they are able to be parsed by the QueryBuilder
        $query = QueryBuilderParser::fromJson($data['rules'])->toSql();
        if (empty($query)) {
            return api_error(500, "We couldn't parse your rule");
        }
    }

    $validatedData = $v->safe()->only(['name', 'desc', 'type']);
    $deviceGroup->fill($validatedData);

    if ($deviceGroup->type == 'static' && array_key_exists('devices', $data)) {
        $deviceGroup->devices()->sync($data['devices']);
    }

    if ($deviceGroup->type == 'dynamic' && ! empty($data['rules'])) {
        $deviceGroup->rules = json_decode((string) $data['rules']);
    }

    try {
        $deviceGroup->save();
    } catch (\Illuminate\Database\QueryException) {
        return api_error(500, 'Failed to save changes device group');
    }

    return api_success_noresult(200, "Device group $name updated");
}

function delete_device_group(Illuminate\Http\Request $request)
{
    $name = $request->route('name');
    if (! $name) {
        return api_error(400, 'No device group name provided');
    }

    $deviceGroup = ctype_digit($name) ? DeviceGroup::find($name) : DeviceGroup::where('name', $name)->first();

    if (! $deviceGroup) {
        return api_error(404, "Device group $name not found");
    }

    $deleted = $deviceGroup->delete();

    if (! $deleted) {
        return api_error(500, "Device group $name could not be removed");
    }

    return api_success_noresult(200, "Device group $name deleted");
}

function update_device_group_add_devices(Illuminate\Http\Request $request)
{
    $data = json_decode($request->getContent(), true);
    if (json_last_error() || ! is_array($data)) {
        return api_error(400, "We couldn't parse the provided json. " . json_last_error_msg());
    }

    $name = $request->route('name');
    if (! $name) {
        return api_error(400, 'No device group name provided');
    }

    $deviceGroup = ctype_digit($name) ? DeviceGroup::find($name) : DeviceGroup::where('name', $name)->first();

    if (! $deviceGroup) {
        return api_error(404, "Device group $name not found");
    }

    if ('static' != $deviceGroup->type) {
        return api_error(422, 'Only static device group can have devices added');
    }

    $rules = [
        'devices' => 'array',
        'devices.*' => 'integer',
    ];

    $v = Validator::make($data, $rules);
    if ($v->fails()) {
        return api_error(422, $v->messages());
    }

    $deviceGroup->devices()->syncWithoutDetaching($data['devices']);

    return api_success_noresult(200, 'Devices added');
}

function update_device_group_remove_devices(Illuminate\Http\Request $request)
{
    $data = json_decode($request->getContent(), true);
    if (json_last_error() || ! is_array($data)) {
        return api_error(400, "We couldn't parse the provided json. " . json_last_error_msg());
    }

    $name = $request->route('name');
    if (! $name) {
        return api_error(400, 'No device group name provided');
    }

    $deviceGroup = ctype_digit($name) ? DeviceGroup::find($name) : DeviceGroup::where('name', $name)->first();

    if (! $deviceGroup) {
        return api_error(404, "Device group $name not found");
    }

    if ('static' != $deviceGroup->type) {
        return api_error(422, 'Only static device group can have devices added');
    }

    $rules = [
        'devices' => 'array',
        'devices.*' => 'integer',
    ];

    $v = Validator::make($data, $rules);
    if ($v->fails()) {
        return api_error(422, $v->messages());
    }

    $deviceGroup->devices()->detach($data['devices']);

    return api_success_noresult(200, 'Devices removed');
}

function get_device_groups(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');

    if ($hostname) {
        $device = DeviceCache::get($hostname);
        if (! $device->exists) {
            return api_error(404, 'Device not found');
        }
        $query = $device->groups();
    } else {
        $query = DeviceGroup::query();
    }

    $groups = $query->hasAccess(Auth::user())->orderBy('name')->get();

    if ($groups->isEmpty()) {
        return api_error(404, 'No device groups found');
    }

    return api_success($groups->makeHidden('pivot')->toArray(), 'groups', 'Found ' . $groups->count() . ' device groups');
}

function maintenance_devicegroup(Illuminate\Http\Request $request)
{
    $data = $request->json()->all();

    if (empty($data)) {
        return api_error(400, 'No information has been provided to set this device into maintenance');
    }

    $name = $request->route('name');
    if (! $name) {
        return api_error(400, 'No device group name provided');
    }

    $device_group = ctype_digit($name) ? DeviceGroup::find($name) : DeviceGroup::where('name', $name)->first();

    if (! $device_group) {
        return api_error(404, "Device group $name not found");
    }

    if (empty($data['duration'])) {
        return api_error(400, 'Duration not provided');
    }

    $notes = $data['notes'] ?? '';
    $title = $data['title'] ?? $device_group->name;
    $behavior = MaintenanceBehavior::tryFrom((int) ($data['behavior'] ?? -1))
        ?? MaintenanceBehavior::fromConfig();

    $alert_schedule = new \App\Models\AlertSchedule([
        'title' => $title,
        'notes' => $notes,
        'behavior' => $behavior,
        'recurring' => 0,
    ]);

    $start = $data['start'] ?? \Carbon\Carbon::now()->format('Y-m-d H:i:00');
    $alert_schedule->start = $start;

    $duration = $data['duration'];

    if (Str::contains($duration, ':')) {
        [$duration_hour, $duration_min] = explode(':', (string) $duration);
        $alert_schedule->end = \Carbon\Carbon::createFromFormat('Y-m-d H:i:s', $start)
            ->addHours((float) $duration_hour)->addMinutes((float) $duration_min)
            ->format('Y-m-d H:i:00');
    }

    $alert_schedule->save();
    $alert_schedule->deviceGroups()->attach($device_group);

    if (isset($data['start'])) {
        return api_success_noresult(201, "Device group {$device_group->name} ({$device_group->id}) will begin maintenance mode at $start" . ($duration ? " for {$duration}h" : ''));
    } else {
        return api_success_noresult(201, "Device group {$device_group->name} ({$device_group->id}) moved into maintenance mode" . ($duration ? " for {$duration}h" : ''));
    }
}

function get_devices_by_group(Illuminate\Http\Request $request)
{
    $name = $request->route('name');
    if (! $name) {
        return api_error(400, 'No device group name provided');
    }

    $device_group = ctype_digit($name) ? DeviceGroup::find($name) : DeviceGroup::where('name', $name)->first();

    if (empty($device_group)) {
        return api_error(404, 'Device group not found');
    }

    if ($request->user()->cannot('view', $device_group)) {
        return api_error(403, 'Insufficient permissions to access this device group');
    }

    $devices = $device_group->devices()
        ->hasAccess($request->user())
        ->when($request->input('full'), fn ($query) => $query->with(['pollingMethods.secret']))
        ->get($request->input('full') ? ['devices.*'] : ['devices.device_id']);

    if ($devices->isEmpty()) {
        return api_error(404, 'No devices found in group ' . $name);
    }

    if ($request->input('full')) {
        return api_success(DeviceResource::collection($devices)->resolve(), 'devices');
    }

    return api_success($devices->makeHidden('pivot')->toArray(), 'devices');
}

function list_vrf(Illuminate\Http\Request $request)
{
    $hostname = $request->input('hostname');
    $vrfname = $request->input('vrfname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }
    if ($device->exists) {
        $permission = check_device_permission($device->device_id);
        if ($permission !== true) {
            return $permission;
        }
    }

    $vrfs = Vrf::hasAccess($request->user())
        ->whereNotNull('vrf_name')
        ->when($device->exists, fn ($query) => $query->where('device_id', $device->device_id))
        ->when(! empty($vrfname), fn ($query) => $query->where('vrf_name', $vrfname))
        ->toBase()->get()->all();

    if (empty($vrfs)) {
        return api_error(404, 'VRFs do not exist');
    }

    return api_success($vrfs, 'vrfs');
}

function get_vrf(Illuminate\Http\Request $request)
{
    $vrfId = $request->route('id');
    if (! is_numeric($vrfId)) {
        return api_error(400, 'Invalid id has been provided');
    }

    $vrf = Vrf::find($vrfId);
    if ($vrf === null) {
        return api_error(404, "VRF $vrfId does not exist");
    }

    if ($request->user()->cannot('view', $vrf)) {
        return api_error(403, 'Insufficient permissions to access this VRF');
    }

    return api_success([$vrf], 'vrf');
}

function list_mpls_services(Illuminate\Http\Request $request)
{
    $hostname = $request->input('hostname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    $mpls_services = MplsService::hasAccess(Auth::user())->when($device->exists, fn ($query) => $query->where('device_id', $device->device_id))->get();

    if ($mpls_services->isEmpty()) {
        return api_error(404, 'MPLS Services do not exist');
    }

    return api_success($mpls_services, 'mpls_services', null, 200, $mpls_services->count());
}

function list_mpls_saps(Illuminate\Http\Request $request)
{
    $hostname = $request->input('hostname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    $mpls_saps = MplsSap::hasAccess(Auth::user())->when($device->exists, fn ($query) => $query->where('device_id', $device->device_id))->get();

    if ($mpls_saps->isEmpty()) {
        return api_error(404, 'SAPs do not exist');
    }

    return api_success($mpls_saps, 'saps', null, 200, $mpls_saps->count());
}

function list_ipsec(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);
    if (! $device->exists) {
        return api_error(400, 'No valid hostname or device ID provided');
    }

    return check_device_permission($device->device_id, function ($device_id) {
        $ipsec = dbFetchRows('SELECT `D`.`hostname`, `I`.* FROM `ipsec_tunnels` AS `I`, `devices` AS `D` WHERE `I`.`device_id`=? AND `D`.`device_id` = `I`.`device_id`', [$device_id]);

        return api_success($ipsec, 'ipsec');
    });
}

function list_vlans(Illuminate\Http\Request $request)
{
    $hostname = $request->input('hostname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }
    if ($device->exists) {
        $permission = check_device_permission($device->device_id);
        if ($permission !== true) {
            return $permission;
        }
    }

    $vlans = Vlan::hasAccess($request->user())
        ->whereNotNull('vlan_vlan')
        ->when($device->exists, fn ($query) => $query->where('device_id', $device->device_id))
        ->toBase()->get()->all();

    if (empty($vlans)) {
        return api_error(404, 'VLANs do not exist');
    }

    return api_success($vlans, 'vlans');
}

function list_links(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }
    if ($device->exists) {
        $permission = check_device_permission($device->device_id);
        if ($permission !== true) {
            return $permission;
        }
    }

    $links = Link::hasAccess($request->user())
        ->when($device->exists, fn ($query) => $query->where('local_device_id', $device->device_id))
        ->toBase()->get()->all();

    if (empty($links)) {
        return api_error(404, 'Links do not exist');
    }

    return api_success($links, 'links');
}

function get_link(Illuminate\Http\Request $request)
{
    $linkId = $request->route('id');
    if (! is_numeric($linkId)) {
        return api_error(400, 'Invalid id has been provided');
    }

    $link = Link::find($linkId);
    if ($link === null) {
        return api_error(404, "Link $linkId does not exist");
    }

    if ($request->user()->cannot('view', $link)) {
        return api_error(403, 'Insufficient permissions to access this link');
    }

    return api_success([$link], 'link');
}

function get_fdb(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');

    if (empty($hostname)) {
        return api_error(500, 'No hostname has been provided');
    }

    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    return check_device_permission($device->device_id, fn () => api_success($device->portsFdb, 'ports_fdb'));
}

function get_nac(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');

    if (empty($hostname)) {
        return api_error(500, 'No hostname has been provided');
    }

    $device = \App\Facades\DeviceCache::get($hostname);
    if (! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    return check_device_permission($device, function () use ($device) {
        $nac = $device->portsNac;

        return api_success($nac, 'ports_nac');
    });
}

function get_transceivers(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');

    if (empty($hostname)) {
        return api_error(500, 'No hostname has been provided');
    }

    $device = DeviceCache::get($hostname);

    if (! $device) {
        return api_error(404, "Device $hostname not found");
    }

    return api_success($device->transceivers()->hasAccess($request->user())->get(), 'transceivers');
}

function list_fdb(Illuminate\Http\Request $request)
{
    $mac = $request->route('mac');

    $fdb = PortsFdb::hasAccess(Auth::user())
           ->when(! empty($mac), fn (Builder $query) => $query->where('mac_address', $mac))
           ->get();

    if ($fdb->isEmpty()) {
        return api_error(404, 'Fdb entry does not exist');
    }

    return api_success($fdb, 'ports_fdb');
}

function list_fdb_detail(Illuminate\Http\Request $request)
{
    $macAddress = Mac::parse($request->route('mac'));

    if (! $macAddress->isValid()) {
        return api_error(422, 'Invalid MAC address');
    }

    $extras = ['mac' => $macAddress->readable(),  'mac_oui' => $macAddress->vendor()];

    $fdb = PortsFdb::hasAccess(Auth::user())
        ->leftJoin('ports', 'ports_fdb.port_id', 'ports.port_id')
        ->leftJoin('devices', 'ports_fdb.device_id', 'devices.device_id')
        ->where('mac_address', $macAddress->hex())
        ->orderBy('ports_fdb.updated_at', 'desc')
        ->select('devices.hostname', 'devices.sysName', 'ports.ifName', 'ports.ifAlias', 'ports.ifDescr', 'ports_fdb.updated_at')
        ->limit(1000)->get();

    if ($fdb->isEmpty()) {
        return api_error(404, 'Fdb entry does not exist');
    }

    foreach ($fdb as $i => $fdb_entry) {
        if ($fdb_entry['updated_at']) {
            $fdb[$i]['last_seen'] = $fdb_entry['updated_at']->diffForHumans();
            $fdb[$i]['updated_at'] = $fdb_entry['updated_at']->toDateTimeString();
        }
    }

    return api_success($fdb, 'ports_fdb', null, 200, count($fdb), $extras);
}

function list_nac(Illuminate\Http\Request $request)
{
    $mac = $request->route('mac');

    $nac = PortsNac::hasAccess(Auth::user())
           ->when(! empty($mac), fn (Builder $query) => $query->where('mac_address', $mac))
           ->get();

    if ($nac->isEmpty()) {
        return api_error(404, ' Nac entry does not exist');
    }

    return api_success($nac, 'ports_nac');
}

function list_sensors()
{
    $sensors = Sensor::hasAccess(Auth::user())->get();
    $total_sensors = $sensors->count();
    if ($total_sensors == 0) {
        return api_error(404, 'Sensors do not exist');
    }

    return api_success($sensors, 'sensors');
}

function list_ip_addresses(Illuminate\Http\Request $request)
{
    $address_family = $request->route('address_family');

    if ($address_family === 'ipv4') {
        $ipv4_addresses = Ipv4Address::hasAccess($request->user())->get();
        if ($ipv4_addresses->isEmpty()) {
            return api_error(404, 'IPv4 Addresses do not exist');
        }

        return api_success($ipv4_addresses, 'ip_addresses', null, 200, $ipv4_addresses->count());
    }

    if ($address_family === 'ipv6') {
        $ipv6_addresses = Ipv6Address::hasAccess($request->user())->get();
        if ($ipv6_addresses->isEmpty()) {
            return api_error(404, 'IPv6 Addresses do not exist');
        }

        return api_success($ipv6_addresses, 'ip_addresses', null, 200, $ipv6_addresses->count());
    }

    if (empty($address_family)) {
        $ipv4_addresses = Ipv4Address::hasAccess($request->user())->get()->toArray();
        $ipv6_addresses = Ipv6Address::hasAccess($request->user())->get()->toArray();
        $ip_addresses_count = count(array_merge($ipv4_addresses, $ipv6_addresses));
        if ($ip_addresses_count == 0) {
            return api_error(404, 'IP addresses do not exist');
        }

        return api_success(array_merge($ipv4_addresses, $ipv6_addresses), 'ip_addresses', null, 200, $ip_addresses_count);
    }
}

function list_ip_networks(Illuminate\Http\Request $request)
{
    $address_family = $request->route('address_family');

    if ($address_family === 'ipv4') {
        $ipv4_networks = Ipv4Network::hasAccess($request->user())->get();
        if ($ipv4_networks->isEmpty()) {
            return api_error(404, 'IPv4 Networks do not exist');
        }

        return api_success($ipv4_networks, 'ip_networks', null, 200, $ipv4_networks->count());
    }
    if ($address_family === 'ipv6') {
        $ipv6_networks = Ipv6Network::hasAccess($request->user())->get();
        if ($ipv6_networks->isEmpty()) {
            return api_error(404, 'IPv6 Networks do not exist');
        }

        return api_success($ipv6_networks, 'ip_networks', null, 200, $ipv6_networks->count());
    }
    if (empty($address_family)) {
        $ipv4_networks = Ipv4Network::hasAccess($request->user())->get()->toArray();
        $ipv6_networks = Ipv6Network::hasAccess($request->user())->get()->toArray();
        $ip_networks_count = count(array_merge($ipv4_networks, $ipv6_networks));
        if ($ip_networks_count == 0) {
            return api_error(404, 'IP networks do not exist');
        }

        return api_success(array_merge($ipv4_networks, $ipv6_networks), 'ip_networks', null, 200, $ip_networks_count);
    }
}

function list_arp(Illuminate\Http\Request $request)
{
    $query = $request->route('query');
    $cidr = $request->route('cidr');
    $hostname = $request->input('device');

    if (empty($query)) {
        return api_error(400, 'No valid IP/MAC provided');
    }

    if ($query === 'all') {
        $device = $request->has('device') ? DeviceCache::get($hostname) : null;
        if ($device && ! $device->exists) {
            return api_success([], 'arp');
        }

        $arp = Ipv4Mac::hasAccess($request->user())
            ->when($device, fn ($query) => $query->where('device_id', $device->device_id))
            ->get();
    } elseif ($cidr) {
        try {
            $ip = new IPv4("$query/$cidr");
            $arp = Ipv4Mac::hasAccess($request->user())->whereRaw('(inet_aton(`ipv4_address`) & ?) = ?', [ip2long($ip->getNetmask()), ip2long($ip->getNetworkAddress())])->get();
        } catch (InvalidIpException) {
            return api_error(400, 'Invalid Network Address');
        }
    } elseif (filter_var($query, FILTER_VALIDATE_MAC)) {
        $mac = Mac::parse($query)->hex();
        $arp = Ipv4Mac::hasAccess($request->user())->where('mac_address', $mac)->get();
    } else {
        $arp = Ipv4Mac::hasAccess($request->user())->where('ipv4_address', $query)->get();
    }

    return api_success($arp, 'arp');
}

function list_services(Illuminate\Http\Request $request)
{
    if ($request->has('state') && ! is_numeric($request->input('state'))) {
        return api_error(400, 'No valid service state provided, valid option is 0=Ok, 1=Warning, 2=Critical');
    }

    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    $services = Service::hasAccess($request->user())
        ->when($request->has('state'), fn ($query) => $query->where('service_status', $request->input('state'))
            ->where('service_disabled', 0)
            ->where('service_ignore', 0))
        ->when($request->has('type'), fn ($query) => $query->where('service_type', 'like', $request->input('type')))
        ->when($device->exists, fn ($query) => $query->where('device_id', $device->device_id))
        ->orderBy('service_ip')
        ->toBase()->get()->all();

    return api_success([$services], 'services'); // double array for backwards compat :(
}

function add_eventlog(Illuminate\Http\Request $request)
{
    // return details of a single device
    $hostname = $request->route('hostname');

    // use hostname as device_id if it's all digits
    $device = DeviceCache::get($hostname);

    if (! $device->exists) {
        return api_error(404, $hostname . ' device does not exist');
    }

    return check_device_permission($device->device_id, function () use ($device, $hostname, $request) {
        $data = json_decode($request->getContent(), true);
        if (array_key_exists('text', $data)) {
            Eventlog::log($data['text'], $device->device_id, $data['type'] ?? 'API', Severity::from($data['severity'] ?? 2), $data['reference'] ?? null);

            return api_success_noresult(200, 'Eventlog received for ' . $hostname);
        }

        return api_error(400, 'No Eventlog text provided.');
    });
}

function list_logs(Illuminate\Http\Request $request, Router $router)
{
    $type = $router->current()->getName();
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);
    if (! empty($hostname) && ! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }

    [$query, $timestamp, $id_field] = match ($type) {
        'list_syslog' => [Syslog::query()->select(['devices.hostname', 'devices.sysName', 'syslog.*']), 'timestamp', 'seq'],
        'list_alertlog' => [AlertLog::query()->select(['devices.hostname', 'devices.sysName', 'alert_log.*']), 'time_logged', 'id'],
        'list_authlog' => [AuthLog::query(), 'datetime', 'id'],
        default => [Eventlog::query()->select(['devices.hostname', 'devices.sysName', 'eventlog.device_id as host', 'eventlog.*']), 'datetime', 'event_id'], // inject host for backward compat
    };

    $model = $query->getModel();
    if ($model instanceof DeviceRelatedModel) {
        $query->leftJoin('devices', $model->qualifyColumn('device_id'), 'devices.device_id')
            ->hasAccess($request->user())
            ->when($device->exists, fn ($query) => $query->where($model->qualifyColumn('device_id'), $device->device_id));
    }

    $from = $request->input('from');
    $to = $request->input('to');
    $query->when($from, fn ($query) => $query->where($model->qualifyColumn(is_numeric($from) ? $id_field : $timestamp), '>=', $from))
        ->when($to, fn ($query) => $query->where($model->qualifyColumn(is_numeric($to) ? $id_field : $timestamp), '<=', $to));

    $count = $query->count();
    $logs = $query->orderBy($model->qualifyColumn($timestamp), $request->input('sortorder') === 'DESC' ? 'desc' : 'asc')
        ->offset((int) $request->input('start', 0))
        ->limit((int) $request->input('limit', 50))
        ->toBase()->get()
        ->when($type === 'list_alertlog', fn ($logs) => $logs->each(function ($log): void {
            $log->details = CompressedJson::decode($log->details);
        }))->all();

    return api_success($logs, 'logs', null, 200, null, ['total' => $count]);
}

/**
 * @throws \LibreNMS\Exceptions\ApiException
 */
function validate_column_list(?string $columns, string $table, array $default = []): array
{
    if ($columns == '') { // no user input, return default
        return $default;
    }

    static $schema;
    $schema ??= new \LibreNMS\DB\Schema();

    $column_names = is_array($columns) ? $columns : explode(',', $columns);
    $valid_columns = $schema->getColumns($table);
    $invalid_columns = array_diff(array_map(trim(...), $column_names), $valid_columns);

    if (count($invalid_columns) > 0) {
        throw new InvalidTableColumnException($invalid_columns);
    }

    return $column_names;
}

function missing_fields($required_fields, $data)
{
    foreach ($required_fields as $required) {
        if (empty($data[$required])) {
            return true;
        }
    }

    return false;
}

function add_service_for_host(Illuminate\Http\Request $request)
{
    $hostname = $request->route('hostname');
    $device = DeviceCache::get($hostname);
    if (! $device->exists) {
        return api_error(404, "Device $hostname not found");
    }
    if ($request->user()->cannot('view', $device)) {
        return api_error(403, 'Insufficient permissions to access this device');
    }
    $device_id = $device->device_id;
    $data = json_decode($request->getContent(), true);
    if (missing_fields(['type'], $data)) {
        return api_error(400, 'Required fields missing (hostname and type needed)');
    }
    $available = \LibreNMS\Services::list();
    if (! in_array($data['type'], $available)) {
        return api_error(400, 'The service ' . $data['type'] . " does not exist.\n Available service types: " . implode(', ', $available));
    }
    $service_type = $data['type'];
    $service_ip = $data['ip'];
    $service_desc = $data['desc'] ?: '';
    $service_param = $data['param'] ?: '';
    $service_ignore = $data['ignore'] ? true : false; // Default false
    $service_disable = $data['disable'] ? true : false; // Default false
    $service_name = $data['name'] ?? '';
    $service_id = \LibreNMS\Services::addService($device_id, $service_type, $service_desc, $service_ip, $service_param, (int) $service_ignore, (int) $service_disable, 0, $service_name);
    if ($service_id != false) {
        return api_success_noresult(201, "Service $service_type has been added to device $hostname (#$service_id)");
    }

    return api_error(500, 'Failed to add the service');
}

function add_parents_to_host(Illuminate\Http\Request $request)
{
    $data = json_decode($request->getContent(), true);
    $device_id = $request->route('id');
    $device = DeviceCache::get($device_id);

    if (! $device->exists) {
        return api_error(400, 'Check your parent and device IDs');
    }

    $parent_ids = [];
    foreach (explode(',', (string) $data['parent_ids']) as $hostname) {
        $hostname = trim($hostname);
        $parent = DeviceCache::get($hostname);
        if (! $parent->exists) {
            return api_error(400, 'Parent device IDs/Hostname does not exist: ' . $hostname);
        }
        $parent_ids[] = $parent->device_id;
    }

    if (validateDeviceIds($parent_ids) && (! in_array($device->device_id, $parent_ids))) {
        if ($request->user()->cannot('update', $device)) {
            return api_error(403, 'Insufficient permissions to update this device');
        }

        $device->parents()->sync($parent_ids);

        return api_success_noresult(201, 'Device dependencies have been saved');
    }

    return api_error(400, 'Check your parent and device IDs');
}

function del_parents_from_host(Illuminate\Http\Request $request)
{
    $device_id = $request->route('id');
    $device = DeviceCache::get($device_id);
    if (! $device->exists) {
        return api_error(400, 'Check your device ID!');
    }
    $data = json_decode($request->getContent(), true);
    if ($request->user()->cannot('update', $device)) {
        return api_error(403, 'Insufficient permissions to update this device');
    }

    if (! empty($data['parent_ids'])) {
        foreach (explode(',', (string) $data['parent_ids']) as $hostname) {
            $hostname = trim($hostname);
            $parent = DeviceCache::get($hostname);
            if (! $parent->exists) {
                return api_error(400, 'Parent device IDs/Hostname does not exist: ' . $hostname);
            }
            $parent_ids[] = $parent->device_id;
        }

        //remove parents included in the request if they are valid device ids
        $result = validateDeviceIds($parent_ids) ? $device->parents()->detach($parent_ids) : false;
    }
    if (is_null($result)) {
        //$result doesn't exist so $data['parent_ids'] is empty
        $result = $device->parents()->detach($device->parents()->allRelatedIds()); // remove all parents, with ids so depths are updated
    }
    if ($result) {
        return api_success_noresult(201, 'All device dependencies have been removed');
    }

    return api_error(400, 'Device dependency cannot be deleted check device and parents ids');
}

function validateDeviceIds($ids)
{
    foreach ($ids as $id) {
        $invalidId = ! is_numeric($id) || $id < 1 || is_null(Device::find($id));
        if ($invalidId) {
            return false;
        }
    }

    return true;
}

function add_location(Illuminate\Http\Request $request)
{
    $data = json_decode($request->getContent(), true);
    if (missing_fields(['location', 'lat', 'lng'], $data)) {
        return api_error(400, 'Required fields missing (location, lat and lng needed)');
    }
    // Set the location
    $location = new \App\Models\Location($data);
    $location->fixed_coordinates = $data['fixed_coordinates'] ?? $location->coordinatesValid();

    if ($location->save()) {
        return api_success_noresult(201, "Location added with id #$location->id");
    }

    return api_error(500, 'Failed to add the location');
}

function edit_location(Illuminate\Http\Request $request)
{
    $location_input = $request->route('location_id_or_name');
    if (empty($location_input)) {
        return api_error(400, 'No location has been provided to edit');
    }

    $location = Location::query()
        ->when(ctype_digit($location_input), fn ($q) => $q->where('id', $location_input), fn ($q) => $q->where('location', $location_input))
        ->hasAccess($request->user())
        ->first();

    if ($location === null) {
        return api_error(400, 'Failed to update location');
    }

    $location->fill($request->all());

    if ($location->save()) {
        return api_success_noresult(201, 'Location updated successfully');
    }

    return api_error(500, 'Failed to update location');
}

function get_location(Illuminate\Http\Request $request)
{
    $location_input = $request->route('location_id_or_name');
    if (empty($location_input)) {
        return api_error(400, 'No location has been provided to get');
    }
    $location = Location::query()
        ->when(ctype_digit($location_input), fn ($q) => $q->where('id', $location_input), fn ($q) => $q->where('location', $location_input))
        ->hasAccess($request->user())
        ->first();

    if ($location === null) {
        return api_error(404, 'Location does not exist');
    }

    return api_success($location, 'get_location');
}

function del_location(Illuminate\Http\Request $request)
{
    $location_input = $request->route('location');
    if (empty($location_input)) {
        return api_error(400, 'No location has been provided to delete');
    }

    $location = Location::query()
        ->when(ctype_digit($location_input), fn ($q) => $q->where('id', $location_input), fn ($q) => $q->where('location', $location_input))
        ->hasAccess($request->user())
        ->first();

    if ($location === null) {
        return api_error(400, "Failed to delete $location (Does not exists)");
    }

    Device::where('location_id', $location->id)->update(['location_id' => null]);

    if ($location->delete()) {
        return api_success_noresult(201, "Location $location has been deleted successfully");
    }

    return api_error(500, "Failed to delete the location $location");
}

function maintenance_location(Illuminate\Http\Request $request)
{
    $data = $request->json()->all();

    if (empty($data)) {
        return api_error(400, 'No information has been provided to set this location into maintenance');
    }

    $location_input = $request->route('location');
    if (! $location_input) {
        return api_error(400, 'No location was provided');
    }

    if (empty($data['duration'])) {
        return api_error(400, 'Duration not provided');
    }

    $location = Location::query()
        ->when(ctype_digit($location_input), fn ($q) => $q->where('id', $location_input), fn ($q) => $q->where('location', $location_input))
        ->hasAccess($request->user())
        ->first();

    if ($location === null) {
        return api_error(404, "Location $location_input does not exist");
    }

    $notes = $data['notes'] ?? '';
    $title = $data['title'] ?? $location->location;
    $behavior = MaintenanceBehavior::tryFrom((int) ($data['behavior'] ?? -1))
        ?? MaintenanceBehavior::fromConfig();

    $alert_schedule = new \App\Models\AlertSchedule([
        'title' => $title,
        'notes' => $notes,
        'behavior' => $behavior,
        'recurring' => 0,
    ]);

    $start = $data['start'] ?? \Carbon\Carbon::now()->format('Y-m-d H:i:00');
    $alert_schedule->start = $start;

    $duration = $data['duration'];

    if (Str::contains($duration, ':')) {
        [$duration_hour, $duration_min] = explode(':', (string) $duration);
        $alert_schedule->end = \Carbon\Carbon::createFromFormat('Y-m-d H:i:s', $start)
            ->addHours((float) $duration_hour)->addMinutes((float) $duration_min)
            ->format('Y-m-d H:i:00');
    }

    $alert_schedule->save();
    $alert_schedule->locations()->attach($location);

    if (isset($data['start'])) {
        return api_success_noresult(201, "Location {$location->location} ({$location->id}) will begin maintenance mode at $start" . ($duration ? " for {$duration}h" : ''));
    } else {
        return api_success_noresult(201, "Location {$location->location} ({$location->id}) moved into maintenance mode" . ($duration ? " for {$duration}h" : ''));
    }
}

function get_poller_group(Illuminate\Http\Request $request)
{
    $poller_group = $request->route('poller_group_id_or_name');
    if (empty($poller_group)) {
        return api_success(PollerGroup::get(), 'get_poller_group');
    }

    $data = ctype_digit($poller_group) ? PollerGroup::find($poller_group) : PollerGroup::where('group_name', $poller_group)->first();
    if (empty($data)) {
        return api_error(404, 'Poller Group does not exist');
    }

    return api_success($data, 'get_poller_group');
}

function del_service_from_host(Illuminate\Http\Request $request)
{
    $service_id = $request->route('id');
    if (empty($service_id)) {
        return api_error(400, 'No service_id has been provided to delete');
    }
    $service = \App\Models\Service::find($service_id);
    if ($service !== null && $request->user()->cannot('delete', $service)) {
        return api_error(403, 'Insufficient permissions to delete this service');
    }
    $result = Service::query()->where('service_id', $service_id)->delete();
    if ($result == 1) {
        return api_success_noresult(201, 'Service has been deleted successfully');
    }

    return api_error(500, 'Failed to delete the service');
}

function search_by_mac(Illuminate\Http\Request $request)
{
    $macAddress = Mac::parse((string) $request->route('search'))->hex();

    $rules = [
        'macAddress' => 'required|string|regex:/^[0-9a-fA-F]{12}$/',
    ];

    $validate = Validator::make(['macAddress' => $macAddress], $rules);
    if ($validate->fails()) {
        return api_error(422, $validate->messages());
    }

    $ports = Port::hasAccess(Auth::user())
        ->whereHas('fdbEntries', function ($fdbDownlink) use ($macAddress): void {
            $fdbDownlink->where('mac_address', $macAddress);
        })
        ->withCount('fdbEntries')
        ->orderBy('fdb_entries_count')
        ->get();

    if ($ports->count() == 0) {
        return api_error(404, 'mac not found');
    }

    if ($request->has('filter') && $request->input('filter') === 'first') {
        return  api_success($ports->first(), 'ports');
    }

    return api_success($ports, 'ports');
}
function edit_service_for_host(Illuminate\Http\Request $request)
{
    $service_id = $request->route('id');
    $data = json_decode($request->getContent(), true);
    $service = \App\Models\Service::find($service_id);
    if ($service !== null && $request->user()->cannot('update', $service)) {
        return api_error(403, 'Insufficient permissions to update this service');
    }
    if (isset($data['device_id']) && $request->user()->cannot('view', DeviceCache::get($data['device_id']))) {
        return api_error(403, 'Insufficient permissions to access the target device');
    }
    if (Service::query()->where('service_id', $service_id)->update($data) == 1) {
        return api_success_noresult(201, 'Service updated successfully');
    }

    return api_error(500, "Failed to update the service with id $service_id");
}

/**
 * recieve syslog messages via json https://github.com/librenms/librenms/pull/14424
 */
function post_syslogsink(Illuminate\Http\Request $request)
{
    $json = $request->json()->all();

    if (is_null($json)) {
        return api_success_noresult(400, 'Not valid json');
    }

    $logs = array_is_list($json) ? $json : [$json];
    $processor = new Processor();

    foreach ($logs as $entry) {
        $entryObject = $processor->parse(new Entry(
            host: $entry['host'] ?? '',
            facility: $entry['facility'] ?? '',
            priority: $entry['priority'] ?? '',
            level: $entry['level'] ?? '',
            tag: $entry['tag'] ?? '',
            timestamp: $entry['timestamp'] ?? '',
            msg: $entry['msg'] ?? '',
            program: $entry['program'] ?? '',
            device_id: $entry['device_id'] ?? null,
        ));
        $processor->storeEntry($entryObject);
    }

    return api_success_noresult(200, 'Syslog received: ' . count($logs));
}

/**
 * Display Librenms Instance Info
 */
function server_info()
{
    $version = \LibreNMS\Util\Version::get();

    $versions = [
        'local_ver' => $version->name(),
        'local_sha' => $version->git->commitHash(),
        'local_date' => $version->date(),
        'local_branch' => $version->git->branch(),
        'db_schema' => $version->database(),
        'php_ver' => phpversion(),
        'python_ver' => $version->python(),
        'database_ver' => $version->databaseServer(),
        'rrdtool_ver' => $version->rrdtool(),
        'netsnmp_ver' => $version->netSnmp(),
    ];

    return api_success([
        $versions,
    ], 'system');
}

/**
 * List all pollers
 */
function list_pollers()
{
    $pollers = PollerCluster::with('stats')->get();

    if ($pollers->isEmpty()) {
        $pollers = Poller::get();
    }

    return api_success($pollers, 'pollers');
}

/**
 * List poller log - devices with polling information
 */
function list_poller_log(Illuminate\Http\Request $request)
{
    $user = Auth::user();

    $query = Device::hasAccess($user)
        ->isActive();

    // Filter for unpolled devices if requested
    if ($request->input('unpolled')) {
        $overdue = (int) (LibrenmsConfig::get('rrd.step', 300) * 1.2);
        $query->whereRaw('`devices`.`last_polled` <= DATE_ADD(NOW(), INTERVAL - ? SECOND)', [$overdue]);
    }

    $devices = $query
        ->leftJoin('poller_groups', 'devices.poller_group', '=', 'poller_groups.id')
        ->select([
            'devices.device_id',
            'devices.hostname',
            'devices.sysName',
            'devices.display',
            'devices.last_polled',
            'devices.last_polled_timetaken',
            'poller_groups.group_name',
            'devices.poller_group',
        ])
        ->orderBy('devices.last_polled_timetaken', 'desc')
        ->get();

    $result = [];
    foreach ($devices as $device) {
        $group_name = $device->group_name ?: 'General';

        $result[] = [
            'hostname' => $device->hostname,
            'display_name' => $device->display,
            'last_polled' => $device->last_polled,
            'last_polled_timetaken' => round($device->last_polled_timetaken, 2),
            'poller_group' => $group_name,
            'poller_group_id' => $device->poller_group,
        ];
    }

    return api_success($result, 'log');
}
