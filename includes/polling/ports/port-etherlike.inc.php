<?php

use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\Number;

if (! empty($this_port['dot3StatsIndex']) && $port['ifType'] == 'ethernetCsmacd') {
    $rrd_oldname = 'etherlike-' . $port['ifIndex']; // TODO: remove oldname check?
    $rrd_name = Rrd::portName($port_id, 'dot3');

    $rrd_def = new RrdDefinition();
    $fields = [];
    foreach ($etherlike_oids as $oid) {
        $oid_ds = str_replace('dot3Stats', '', $oid);
        $rrd_def->addDataset($oid_ds, 'COUNTER', null, 100000000000);

        $data = isset($this_port[$oid]) ? Number::cast($this_port[$oid]) : null;
        $fields[$oid_ds] = $data;
    }

    $tags = ['ifName' => $ifName, 'rrd_name' => $rrd_name, 'rrd_def' => $rrd_def, 'rrd_oldname' => $rrd_oldname];
    app('Datastore')->put($device, 'dot3', $tags, $fields);

    echo 'EtherLike ';
}
