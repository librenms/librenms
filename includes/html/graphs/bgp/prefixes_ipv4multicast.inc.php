<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename = RrdNaming::name($device['hostname'], ['cbgp', $data['bgpPeerIdentifier'] . '.ipv4.multicast']);

require 'includes/html/graphs/bgp/prefixes.inc.php';
