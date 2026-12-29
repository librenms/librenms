<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Models\Device;
use LibreNMS\OS;
use SnmpQuery;

class Toolpack extends OS
{
    /** Part number prefix => model */
    private const MODELS = [
        '500-0810' => 'Tmedia TMG800',
    ];

    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device); // yaml

        // indexed by <unit serial>.<n>, yaml can not fetch it with a fixed oid
        $ident = SnmpQuery::walk('TB-MIB::tbHwIdentTable')->table(2);

        foreach ($ident as $unit) {
            foreach ($unit as $entry) {
                $part = $entry['TB-MIB::tbHwPartNumber'] ?? null;
                $serial = $entry['TB-MIB::tbHwSerialNumber'] ?? null;

                if ($part) {
                    $model = self::MODELS[substr((string) $part, 0, 8)] ?? 'Tmedia';
                    $device->hardware = "$model ($part)";
                }
                if ($serial) {
                    $device->serial = (string) $serial;
                }

                return; // first unit
            }
        }
    }
}
