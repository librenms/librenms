<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Models\Device;
use LibreNMS\OS;
use SnmpQuery;

class Toolpack extends OS
{
    /** Part number prefix => model */
    private const array MODELS = [
        '500-0810' => 'Tmedia TMG800',
    ];

    /**
     * Hardware and serial come from the first entry of tbHwIdentTable. Its index
     * is <unit serial>.<n>, so yaml can not fetch it with a fixed oid.
     */
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device);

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

                return;
            }
        }
    }
}
