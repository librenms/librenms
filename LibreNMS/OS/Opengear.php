<?php

namespace LibreNMS\OS;

use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessQualityDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Opengear extends OS implements
    WirelessRssiDiscovery,
    WirelessQualityDiscovery
{
    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessRssi(): array
    {
        $sensors = [];

        foreach (SnmpQuery::cache()->walk('OG-OMTELEM-MIB::ogOmCellUimTable')->valuesByIndex() as $index => $row) {
            $rssi = $row['OG-OMTELEM-MIB::ogOmCellUimRssi'] ?? null;
            if (! is_numeric($rssi) || (int) $rssi === 0) {
                continue;
            }

            $slot = $row['OG-OMTELEM-MIB::ogOmCellUimPhysicalSlot'] ?? null;
            $descr = is_numeric($slot) ? "Cellular Slot $slot RSSI" : 'Cellular RSSI';

            $sensors[] = new WirelessSensor(
                WirelessSensorType::Rssi,
                $this->getDeviceId(),
                ".1.3.6.1.4.1.25049.10.19.6.1.1.10.$index",
                'opengear',
                "ogOmCellUimRssi.$index",
                $descr,
                (int) $rssi,
            );
        }

        return $sensors;
    }

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessQuality(): array
    {
        $sensors = [];

        foreach (SnmpQuery::cache()->walk('OG-OMTELEM-MIB::ogOmCellUimTable')->valuesByIndex() as $index => $row) {
            $quality = $row['OG-OMTELEM-MIB::ogOmCellUimSignalQuality'] ?? null;
            if (! is_numeric($quality) || (int) $quality === 0) {
                continue;
            }

            $slot = $row['OG-OMTELEM-MIB::ogOmCellUimPhysicalSlot'] ?? null;
            $descr = is_numeric($slot) ? "Cellular Slot $slot Signal Quality" : 'Cellular Signal Quality';

            $sensors[] = new WirelessSensor(
                WirelessSensorType::Quality,
                $this->getDeviceId(),
                ".1.3.6.1.4.1.25049.10.19.6.1.1.9.$index",
                'opengear',
                "ogOmCellUimSignalQuality.$index",
                $descr,
                (int) $quality,
            );
        }

        return $sensors;
    }
}
