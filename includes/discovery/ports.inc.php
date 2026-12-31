<?php

// Build SNMP Cache Array
use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\PortGroup;
use Illuminate\Support\Facades\Schema;
use LibreNMS\OS\InfineraGroove;
use LibreNMS\Ports\PortFilter;
use LibreNMS\Util\ProgressList;

$descrSnmpFlags = '-OQUs';
$typeSnmpFlags = '-OQUs';
$operStatusSnmpFlags = '-OQUs';
if ($device['os'] == 'bintec-beip-plus') {
    $descrSnmpFlags = ['-OQUs', '-Cc'];
    $typeSnmpFlags = ['-OQUs', '-Cc'];
    $operStatusSnmpFlags = ['-OQUs', '-Cc'];
}

$port_stats = [];
$port_stats = snmpwalk_cache_oid($device, 'ifDescr', $port_stats, 'IF-MIB', null, $descrSnmpFlags);
$port_stats = snmpwalk_cache_oid($device, 'ifName', $port_stats, 'IF-MIB');
$port_stats = snmpwalk_cache_oid($device, 'ifAlias', $port_stats, 'IF-MIB');
$port_stats = snmpwalk_cache_oid($device, 'ifType', $port_stats, 'IF-MIB', null, $typeSnmpFlags);
$port_stats = snmpwalk_cache_oid($device, 'ifOperStatus', $port_stats, 'IF-MIB', null, $operStatusSnmpFlags);

// Add ports from other snmp context
if ($device['os'] == 'nokia-isam') {
    require base_path('includes/discovery/ports/nokia-isam.inc.php');
}

//Get Bison ports
if ($device['os'] == 'bison') {
    require base_path('includes/discovery/ports/bison.inc.php');
}

// Get adva-fsp150cp
if ($device['os'] == 'adva-fsp150cp') {
    require base_path('includes/discovery/ports/adva-fsp150cp.inc.php');
}

// Get Trellix NSP ports
if ($device['os'] == 'mlos-nsp') {
    require base_path('includes/discovery/ports/mlos-nsp.inc.php');
}

//Get UFiber OLT ports
if ($device['os'] == 'edgeosolt') {
    require base_path('includes/discovery/ports/edgeosolt.inc.php');
}

//Get loop-telecom line card interfaces
if ($device['os'] == 'loop-telecom') {
    require base_path('includes/discovery/ports/loop-telecom.inc.php');
}

//Change Zynos ports from swp to 1/1
if ($device['os'] == 'zynos') {
    require base_path('includes/discovery/ports/zynos.inc.php');
}

// Get correct eth0 port status for AirFiber 5XHD devices
if ($device['os'] == 'airos-af-ltu') {
    require base_path('includes/discovery/ports/airos-af-ltu.inc.php');
}

//Teleste Luminato ifOperStatus
if ($device['os'] == 'luminato') {
    require base_path('includes/discovery/ports/luminato.inc.php');
}

//Moxa Etherdevice portName mapping
if ($device['os'] == 'moxa-etherdevice') {
    require base_path('includes/discovery/ports/moxa-etherdevice.inc.php');
}

//Remove extra ports on Zhone slms devices
if ($device['os'] == 'slms') {
    require base_path('includes/discovery/ports/slms.inc.php');
}

//Cambium cnMatrix port description mapping
if ($device['os'] == 'cnmatrix') {
    require base_path('includes/discovery/ports/cnmatrix.inc.php');
}

//Get Tachyon ports
if ($device['os'] == 'tachyon') {
    require base_path('includes/discovery/ports/tachyon.inc.php');
}

// Nokia 1830 PSS/PSD - ensure ifDescr is set from ifName
if ($device['os'] == 'nokia-1830') {
    require base_path('includes/discovery/ports/nokia-1830.inc.php');
}

// Nokia Wavence - normalize literal NULL values from ifName/ifAlias
if ($device['os'] == 'wavence') {
    require base_path('includes/discovery/ports/wavence.inc.php');
}

// Get Infinera Groove client ports, it has no IF-MIB
if ($os instanceof InfineraGroove) {
    $port_stats = $os->addClientPorts($port_stats);
}

// Get Sonus SBC ports
if ($device['os'] == 'sonus-sbc') {
    require base_path('includes/discovery/ports/sonus-sbc.inc.php');
    
// End Building SNMP Cache Array
d_echo($port_stats);

// By default libreNMS uses the ifIndex to associate ports on devices with ports discoverd/polled
// before and stored in the database. On Linux boxes this is a problem as ifIndexes may be
// unstable between reboots or (re)configuration of tunnel interfaces (think: GRE/OpenVPN/Tinc/...)
// The port association configuration allows to choose between association via ifIndex, ifName,
// or maybe other means in the future. The default port association mode still is ifIndex for
// compatibility reasons.
$port_association_mode = DeviceCache::get($device['device_id'] ?? null)->polling()->snmp()->portAssociationMode;

// Build array of ports in the database and an ifIndex/ifName -> port_id map
$ports_mapped = get_ports_mapped($device['device_id']);
$ports_db = $ports_mapped['ports'] ?? [];

// Fill ifAlias for fibrechannel ports
if ($device['os'] == 'fabos') {
    require base_path('includes/discovery/ports/brocade.inc.php');
}

//Shorten Ekinops Interfaces
if ($device['os'] == 'ekinops') {
    require base_path('includes/discovery/ports/ekinops.inc.php');
}

$default_port_group = LibrenmsConfig::get('ports.default_group');
// only store known columns, misbehaving agents may return unrelated oids
$port_columns = array_flip(Schema::getColumnListing('ports'));

// New interface detection
$progress = ProgressList::start('Ports');
$port_filter = new PortFilter($device['os'] ?? null);
foreach ($port_stats as $ifIndex => $snmp_data) {
    $snmp_data['ifIndex'] = $ifIndex; // Store ifIndex in port entry
    // Get port_id according to port_association_mode used for this device
    $port_id = get_port_id($ports_mapped, $snmp_data, $port_association_mode);

    if ($port_filter->accepts($snmp_data)) {
        port_fill_missing_and_trim($snmp_data, $device);
        $unknown_columns = array_diff_key($snmp_data, $port_columns);
        if ($unknown_columns !== []) {
            d_echo('Ignoring unknown port columns for ifIndex ' . $ifIndex . ': ' . implode(', ', array_keys($unknown_columns)));
            $snmp_data = array_intersect_key($snmp_data, $port_columns);
        }

        if ($device['os'] == 'vmware-vcsa' && preg_match('/Device ([a-z0-9]+) at .*/', (string) $snmp_data['ifDescr'], $matches)) {
            $snmp_data['ifName'] = $matches[1];
        }

        // Port newly discovered?
        if ($port_id === null || ! isset($ports_db[$port_id]) || ! is_array($ports_db[$port_id])) {
            $snmp_data['device_id'] = $device['device_id'];
            $port_id = dbInsert($snmp_data, 'ports');

            //default Port Group for new Ports defined?
            if (! empty($default_port_group)) {
                $port_group = PortGroup::find($default_port_group);
                if (isset($port_group)) {
                    $port_group->ports()->attach([$port_id]);
                }
            }

            $ports[$port_id] = dbFetchRow('SELECT * FROM `ports` WHERE `device_id` = ? AND `port_id` = ?', [$device['device_id'], $port_id]);
            d_echo('Adding: ' . $snmp_data['ifName'] . '(' . $ifIndex . ')(' . $port_id . ')');
            $progress->mark('+');
        } elseif ($ports_db[$port_id]['deleted'] == 1) {
            // Port re-discovered after previous deletion?
            $snmp_data['deleted'] = 0;
            dbUpdate($snmp_data, 'ports', '`port_id` = ?', [$port_id]);
            $ports_db[$port_id]['deleted'] = 0;
            $progress->mark('U');
        } else { // port is existing, let's update it with some data we have collected here
            dbUpdate($snmp_data, 'ports', '`port_id` = ?', [$port_id]);
            $progress->mark('.');
        }
    } else {
        // Port vanished (mark as deleted)
        if ($port_id !== null && is_array($ports_db[$port_id] ?? null) && empty($ports_db[$port_id]['deleted'])) {
            dbUpdate(['deleted' => 1], 'ports', '`port_id` = ?', [$port_id]);
            $ports_db[$port_id]['deleted'] = 1;
            $progress->mark('-');
        }
    }//end if
}//end foreach
$progress->end();

unset(
    $ports_mapped,
    $port
);

// Clear Variables Here
unset($port_stats);
unset($ports_db);
