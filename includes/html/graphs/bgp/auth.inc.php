<?php

declare(strict_types=1);

if (is_numeric($vars['id'])) {
    $data = dbFetchRow('SELECT * FROM bgpPeers WHERE bgpPeer_id = ?', [$vars['id']]);

    if (is_numeric($data['device_id']) && ($auth || device_permitted($data['device_id']))) {
        $device = device_by_id_cache($data['device_id']);

        $title = ' :: BGP :: ' . $data['bgpPeerIdentifier'];
        $auth = true;
    }
}
