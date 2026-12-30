<?php

// The NT ports and the backplane ports from the NT to the line cards are in another SNMP context
$hub = $os->discoverHubContext();
if ($hub !== '') {
    SnmpQuery::context($hub)->hideMib()->enumStrings()->walk([
        'IF-MIB::ifDescr',
        'IF-MIB::ifName',
        'IF-MIB::ifAlias',
        'IF-MIB::ifType',
        'IF-MIB::ifOperStatus',
    ])->table(1, $port_stats);
}

unset($hub);
