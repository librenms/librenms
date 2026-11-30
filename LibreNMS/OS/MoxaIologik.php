<?php

namespace LibreNMS\OS;

use App\Models\Device;
use LibreNMS\OS;
use SnmpQuery;

class MoxaIologik extends OS
{
    public function discoverOS(Device $device): void
    {
        // each model has its own subtree under its sysObjectID (.1.3.6.1.4.1.8691.10.1240 for the E1240),
        // with the model name at .2.0 and the firmware at .4.0
        $modelOid = $device->sysObjectID . '.2.0';
        $firmwareOid = $device->sysObjectID . '.4.0';
        $response = SnmpQuery::numeric()->get([$modelOid, $firmwareOid]);

        $device->hardware = $response->value($modelOid) ?: $device->sysDescr;
        $device->version = $response->value($firmwareOid) ?: null;
    }
}
