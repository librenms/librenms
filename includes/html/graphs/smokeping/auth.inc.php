<?php

use App\Facades\DeviceCache;

// the graph relates two devices: the graphed device and the source (in) or destination (out)
// in.inc.php reads src and out.inc.php reads dest, so every supplied peer must be permitted
$peer_device_ids = array_filter([$vars['src'] ?? null, $vars['dest'] ?? null], fn ($id): bool => $id !== null);

if (is_numeric($vars['device']) && $peer_device_ids !== [] && array_all($peer_device_ids, fn ($id): bool => is_numeric($id))
    && ($auth || (device_permitted($vars['device']) && array_all($peer_device_ids, fn ($id): bool => device_permitted($id))))) {
    $device = DeviceCache::get($vars['device']);
    $graph_title = $device->display;
    $auth = true;
}
