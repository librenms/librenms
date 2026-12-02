<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename = RrdNaming::name($device['hostname'], ['cbgp', $data['bgpPeerIdentifier'] . '.ipv6.multicast']);

require 'includes/html/graphs/bgp/prefixes.inc.php';
