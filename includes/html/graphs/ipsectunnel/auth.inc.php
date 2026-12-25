<?php

use App\Facades\DeviceCache;
use App\Models\IpsecTunnel;

if (is_numeric($vars['id'])) {
    $tunnel = IpsecTunnel::with('device')->find($vars['id']);

    if ($tunnel && ($auth || device_permitted($tunnel->device_id))) {
        $device = DeviceCache::get($tunnel->device_id);
        $rrd_filename = Rrd::name($device->hostname, $tunnel->rrdName());

        $title = ' :: IPSEC Tunnel :: ' . $tunnel->peer_addr;
        if (! empty($tunnel->tunnel_name)) {
            $title .= ' (' . $tunnel->tunnel_name . ')';
        }
        $auth = true;
    }
}
