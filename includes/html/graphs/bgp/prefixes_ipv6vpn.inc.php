<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename = RrdNaming::name($device['hostname'], ['cbgp', $data['bgpPeerIdentifier'] . '.ipv6.vpn.']);

require 'includes/html/graphs/bgp/prefixes.inc.php';
