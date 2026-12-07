<?php

use App\Models\IpsecTunnel;
use Illuminate\Support\Facades\Log;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\IP;

if ($device['os_group'] == 'cisco') {
    // FIXME - seems to be broken. IPs appear with leading zeroes.
    $ipsec_array = snmpwalk_cache_oid($device, 'cipSecTunnelEntry', [], 'CISCO-IPSEC-FLOW-MONITOR-MIB');
    if (! empty($ipsec_array)) {
        $ike_array = snmpwalk_cache_oid($device, 'cikeTunnelEntry', [], 'CISCO-IPSEC-FLOW-MONITOR-MIB');
    }

    $tunnels_db = dbFetchRows('SELECT * FROM `ipsec_tunnels` WHERE `device_id` = ?', [$device['device_id']]);
    foreach ($tunnels_db as $tunnel) {
        if (empty($tunnel['peer_addr']) && empty($tunnel['local_addr'])) {
            \App\Models\IpsecTunnel::where('tunnel_id', $tunnel['tunnel_id'])->delete();
        }

        $tunnels[$tunnel['peer_addr']] = $tunnel;
    }

    $valid_tunnels = [];

    foreach ($ipsec_array as $index => $tunnel) {
        if (isset($tunnel['cipSecTunIkeTunnelIndex']) && isset($ike_array[$tunnel['cipSecTunIkeTunnelIndex']]) && is_array($ike_array[$tunnel['cipSecTunIkeTunnelIndex']])) {
            $tunnel_full = array_merge($tunnel, $ike_array[$tunnel['cipSecTunIkeTunnelIndex']]);
        } else {
            $tunnel_full = $tunnel;
            $tunnel_full['cikeTunLocalValue'] = (string) IP::fromHexString($tunnel_full['cipSecTunLocalAddr'], true) ?? '';
            $tunnel_full['cikeTunLocalName'] = (string) IP::fromHexString($tunnel_full['cipSecTunLocalAddr'], true) ?? '';
        }

        d_echo($tunnel_full);

        echo "Tunnel $index (" . $tunnel_full['cipSecTunIkeTunnelIndex'] . ")\n";

        $address = $tunnel_full['cikeTunRemoteValue'] ?? (string) IP::fromHexString($tunnel_full['cipSecTunRemoteAddr'], true);

        echo 'Address ' . $address . "\n";

        if ($tunnel_full['cipSecTunIkeTunnelAlive'] == 'false') {
            echo "IKE is not valid anymore, and was replaced on the router by a newer one.\n";
        }

        $oids = [
            'cipSecTunInOctets',
            'cipSecTunInDecompOctets',
            'cipSecTunInPkts',
            'cipSecTunInDropPkts',
            'cipSecTunInReplayDropPkts',
            'cipSecTunInAuths',
            'cipSecTunInAuthFails',
            'cipSecTunInDecrypts',
            'cipSecTunInDecryptFails',
            'cipSecTunOutOctets',
            'cipSecTunOutUncompOctets',
            'cipSecTunOutPkts',
            'cipSecTunOutDropPkts',
            'cipSecTunOutAuths',
            'cipSecTunOutAuthFails',
            'cipSecTunOutEncrypts',
            'cipSecTunOutEncryptFails',
        ];

        $db_oids = [
            'cipSecTunStatus' => 'tunnel_status',
            'cikeTunLocalName' => 'tunnel_name',
            'cikeTunLocalValue' => 'local_addr',
        ];

        if (! isset($tunnels[$address]) && ! empty($address)) {
            $tunnel_id = dbInsert([
                'device_id' => $device['device_id'],
                'peer_addr' => $address,
                'local_addr' => $tunnel_full['cikeTunLocalValue'],
                'tunnel_name' => $tunnel_full['cikeTunLocalName'],
            ], 'ipsec_tunnels');
            $valid_tunnels[] = $tunnel_id;
        } else {
            foreach ($db_oids as $db_oid => $db_value) {
                $db_update[$db_value] = $tunnel_full[$db_oid] ?? '';
            }

            if (! empty($tunnels[$address]['tunnel_id'])) {
                $updated = dbUpdate(
                    $db_update,
                    'ipsec_tunnels',
                    '`tunnel_id` = ?',
                    [$tunnels[$address]['tunnel_id']]
                );
                $valid_tunnels[] = $tunnels[$address]['tunnel_id'];
            }
        }

        if (is_numeric($tunnel_full['cipSecTunHcInOctets']) &&
            is_numeric($tunnel_full['cipSecTunHcInDecompOctets']) &&
            is_numeric($tunnel_full['cipSecTunHcOutOctets']) &&
            is_numeric($tunnel_full['cipSecTunHcOutUncompOctets'])
        ) {
            echo 'HC ';

            $tunnel_full['cipSecTunInOctets'] = $tunnel_full['cipSecTunHcInOctets'];
            $tunnel_full['cipSecTunInDecompOctets'] = $tunnel_full['cipSecTunHcInDecompOctets'];
            $tunnel_full['cipSecTunOutOctets'] = $tunnel_full['cipSecTunHcOutOctets'];
            $tunnel_full['cipSecTunOutUncompOctets'] = $tunnel_full['cipSecTunHcOutUncompOctets'];
        }

        $rrd_name = ['ipsectunnel', $address];
        $rrd_def = new RrdDefinition();
        $rrd_def->disableNameChecking();
        foreach ($oids as $oid) {
            $oid_ds = str_replace('cipSec', '', $oid);
            $rrd_def->addDataset($oid_ds, 'COUNTER', null, 1000000000);
        }

        $fields = [];

        foreach ($oids as $oid) {
            if (is_numeric($tunnel_full[$oid])) {
                $value = $tunnel_full[$oid];
            } else {
                $value = '0';
            }
            $fields[$oid] = $value;
        }

        if (isset($address)) {
            $tags = ['address' => $address, 'rrd_name' => $rrd_name, 'rrd_def' => $rrd_def];
            app('Datastore')->put($device, 'ipsectunnel', $tags, $fields);

            // $os->enableGraph('ipsec_tunnels');
        }
    }//end foreach

    if (! empty($valid_tunnels)) {
        d_echo($valid_tunnels);
        \App\Models\IpsecTunnel::whereNotIn('tunnel_id', $valid_tunnels)
            ->where('device_id', $device['device_id'])
            ->delete();
    }

    unset($rrd_name, $rrd_def, $fields, $oids, $data, $data, $oid, $tunnel);
}

if ($device['os_group'] == 'firebrick') {
    $ipsec_array = snmpwalk_cache_oid($device, 'fbIPsecConnectionEntry', [], 'FIREBRICK-IPSEC-MIB');

    $tunnels = [];

    $tunnels_db = dbFetchRows('SELECT * FROM `ipsec_tunnels` WHERE `device_id` = ?', [$device['device_id']]);
    foreach ($tunnels_db as $tunnel) {
        if (empty($tunnel['peer_addr']) && empty($tunnel['local_addr'])) {
            \App\Models\IpsecTunnel::where('tunnel_id', $tunnel['tunnel_id'])->delete();
        }

        $tunnels[$tunnel['tunnel_name']] = $tunnel;
    }

    $tunnel_states = [
        0 => 'badconfig',
        1 => 'disabled',
        2 => 'waiting',
        3 => 'ondemand',
        4 => 'lingering',
        5 => 'reconnect-wait',
        6 => 'down',
        7 => 'initiating-eap',
        8 => 'initiating-auth',
        9 => 'initial',
        10 => 'closing',
        11 => 'childless',
        12 => 'active',
    ];
    $valid_tunnels = [];
    $db_oids = [
        'fbIPsecConnectionState' => 'tunnel_status',
        'fbIPsecConnectionName' => 'tunnel_name',
    ];

    foreach ($ipsec_array as $tunnel) {
        if (
            (! isset($tunnels[$tunnel['fbIPsecConnectionName']]) || ! is_array($tunnels[$tunnel['fbIPsecConnectionName']]))
            && ! empty($tunnel['fbIPsecConnectionName'])
        ) {
            $tunnel_id = dbInsert([
                'device_id' => $device['device_id'],
                'peer_addr' => $tunnel['fbIPsecConnectionPeerAddress'],
                'local_addr' => $device['hostname'],
                'tunnel_name' => $tunnel['fbIPsecConnectionName'],
                'tunnel_status' => $tunnel_states[$tunnel['fbIPsecConnectionState']],
            ], 'ipsec_tunnels');
            $valid_tunnels[] = $tunnel_id;
        } else {
            foreach ($db_oids as $db_oid => $db_value) {
                if ($db_value == 'tunnel_status') {
                    $db_update[$db_value] = $tunnel_states[$tunnel[$db_oid]];
                } else {
                    $db_update[$db_value] = $tunnel[$db_oid];
                }
            }

            if (! empty($tunnels[$tunnel['fbIPsecConnectionName']]['tunnel_id'])) {
                $updated = dbUpdate(
                    $db_update,
                    'ipsec_tunnels',
                    '`tunnel_id` = ?',
                    [$tunnels[$tunnel['fbIPsecConnectionName']]['tunnel_id']]
                );
                $valid_tunnels[] = $tunnels[$tunnel['fbIPsecConnectionName']]['tunnel_id'];
            }
        }
    }

    if (! empty($valid_tunnels)) {
        d_echo($valid_tunnels);
        \App\Models\IpsecTunnel::where('device_id', $device['device_id'])
            ->whereNotIn('tunnel_id', $valid_tunnels)
            ->delete();
    }
}

if ($device['os'] == 'junos') {
    $mib = 'JUNIPER-IPSEC-FLOW-MON-MIB';
    $tunnel_response = SnmpQuery::numericIndex()->walk($mib . '::jnxIpSecTunnelMonTable');

    if ($tunnel_response->hasConnectionError()) {
        // the device did not answer, we do not know anything: leave the database untouched
        Log::warning('IPsec: tunnel table walk failed, skipping Junos IPsec polling for ' . $device['hostname']);
    } else {
        // parse "<addrType>.<len>.<octet>...<len times>.<jnxIpSecTunMonIndex>"
        $parse_tunnel_index = static function (string $row_index): ?array {
            $parts = explode('.', $row_index);
            $addr_type = (int) array_shift($parts);
            $len = (int) array_shift($parts);
            if (($addr_type !== 1 || $len !== 4) && ($addr_type !== 2 || $len !== 16)) {
                return null;
            }
            if (count($parts) !== $len + 1) {
                return null;
            }

            $octets = array_map(intval(...), array_slice($parts, 0, $len));
            $binary = pack('C*', ...$octets);
            $peer = inet_ntop($binary);
            if ($peer === false) {
                return null;
            }

            return [$peer, (int) $parts[$len]];
        };

        $tunnel_rows = [];
        foreach ($tunnel_response->valuesByIndex() as $row_index => $row) {
            $parsed = $parse_tunnel_index((string) $row_index);
            if ($parsed === null) {
                continue;
            }
            [$peer_addr, $tunnel_index] = $parsed;
            $tunnel_rows[$peer_addr . '_' . $tunnel_index] = [$peer_addr, $tunnel_index, $row, (string) $row_index];
        }

        // SA state is only needed (and only walked) when there are tunnels. $sa_known = false means unknown
        $sa_active = [];
        $sa_present = [];
        $sa_known = false;
        if ($tunnel_rows === []) {
            $sa_known = true;
        } else {
            $sa_state_key = $mib . '::jnxIpSecSaMonState';
            $sa_response = SnmpQuery::numericIndex()->walk($sa_state_key);
            if ($sa_response->hasConnectionError()) {
                Log::warning('IPsec: SA table walk failed, keeping tunnel status for ' . $device['hostname']);
            } else {
                $sa_known = true;
                foreach ($sa_response->valuesByIndex() as $sa_index => $sa_row) {
                    // SA index is the tunnel row index plus ".<saIndex>"
                    $tunnel_row_index = preg_replace('/\.\d+$/', '', (string) $sa_index);
                    $sa_present[$tunnel_row_index] = true;
                    if ((int) ($sa_row[$sa_state_key] ?? 0) === 1) {
                        $sa_active[$tunnel_row_index] = true;
                    }
                }
            }
        }

        $tunnels = [];
        foreach (IpsecTunnel::where('device_id', $device['device_id'])->get() as $tunnel) {
            if (empty($tunnel->peer_addr) && empty($tunnel->local_addr)) {
                $tunnel->delete();
                continue;
            }

            $tunnels[$tunnel->peer_addr . '_' . $tunnel->tunnel_index] = $tunnel;
        }

        $rrd_def = new RrdDefinition();
        $rrd_def->disableNameChecking();
        $rrd_def->addDataset('TunInOctets', 'COUNTER', null, 1000000000000);
        $rrd_def->addDataset('TunOutOctets', 'COUNTER', null, 1000000000000);
        $rrd_def->addDataset('TunInPkts', 'COUNTER', null, 1000000000);
        $rrd_def->addDataset('TunOutPkts', 'COUNTER', null, 1000000000);
        $rrd_def->addDataset('TunInReplayDropPkts', 'COUNTER', null, 1000000000);
        $rrd_def->addDataset('TunEspAuthFails', 'COUNTER', null, 1000000000);
        $rrd_def->addDataset('TunDecryptFails', 'COUNTER', null, 1000000000);

        $field_map = [
            'TunInOctets' => 'jnxIpSecTunMonInDecryptedBytes',
            'TunOutOctets' => 'jnxIpSecTunMonOutEncryptedBytes',
            'TunInPkts' => 'jnxIpSecTunMonInDecryptedPkts',
            'TunOutPkts' => 'jnxIpSecTunMonOutEncryptedPkts',
            'TunInReplayDropPkts' => 'jnxIpSecTunMonReplayDropPkts',
            'TunEspAuthFails' => 'jnxIpSecTunMonEspAuthFails',
            'TunDecryptFails' => 'jnxIpSecTunMonDecryptFails',
        ];

        foreach ($tunnel_rows as $tunnel_key => [$peer_addr, $tunnel_index, $row, $row_index]) {
            $local_addr = (string) IP::fromHexString($row[$mib . '::jnxIpSecTunMonLocalGwAddr'] ?? '', true);
            $vpn_name = trim($row[$mib . '::jnxIpSecTunMonVpnName'] ?? '');
            $ts_name = trim($row[$mib . '::jnxIpSecTunMonTsName'] ?? '');
            $tunnel_name = $vpn_name !== '' ? $vpn_name : 'Phase2-' . $tunnel_index;
            if ($ts_name !== '') {
                $tunnel_name .= ' / ' . $ts_name;
            }
            $tunnel_name = mb_substr($tunnel_name, 0, 96);

            $tunnel = $tunnels[$tunnel_key] ?? null;
            if ($tunnel === null) {
                // only tunnels with an SA exist for us (Junos keeps placeholder rows)
                if (! $sa_known || ! isset($sa_present[$row_index])) {
                    continue;
                }

                $tunnel = IpsecTunnel::create([
                    'device_id' => $device['device_id'],
                    'tunnel_index' => $tunnel_index,
                    'peer_port' => 0,
                    'peer_addr' => $peer_addr,
                    'local_addr' => $local_addr,
                    'local_port' => 0,
                    'tunnel_name' => $tunnel_name,
                    'tunnel_status' => isset($sa_active[$row_index]) ? 'active' : 'inactive',
                ]);
                $tunnels[$tunnel_key] = $tunnel;
            } else {
                $update = ['local_addr' => $local_addr, 'tunnel_name' => $tunnel_name];
                if ($sa_known) {
                    $update['tunnel_status'] = isset($sa_active[$row_index]) ? 'active' : 'inactive';
                }
                $tunnel->update($update);
            }

            $fields = [];
            foreach ($field_map as $ds => $column) {
                $value = $row[$mib . '::' . $column] ?? 0;
                $fields[$ds] = is_numeric($value) ? $value : 0;
            }

            $rrd_name = $tunnel->rrdName();
            $tags = ['address' => $rrd_name[1], 'rrd_name' => $rrd_name, 'rrd_def' => $rrd_def];
            app('Datastore')->put($device, 'ipsectunnel', $tags, $fields);
        }

        // the tunnel walk succeeded: tunnels it no longer reports are down, keep the rows (and graphs)
        foreach ($tunnels as $tunnel_key => $tunnel) {
            if (! isset($tunnel_rows[$tunnel_key]) && $tunnel->tunnel_status !== 'inactive') {
                $tunnel->update(['tunnel_status' => 'inactive']);
            }
        }
    }

    unset($rrd_def, $fields, $tunnel_rows, $tunnels);
}

unset(
    $ipsec_array,
    $ike_array,
    $tunnels_db,
    $valid_tunnels
);
