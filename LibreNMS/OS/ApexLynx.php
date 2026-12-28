<?php

declare(strict_types=1);

/**
 * ApexLynx.php
 * Trango Systems Apex Lynx Wireless Sensors for LibreNMS
 * Author: Cory Hill (cory@metavrs.com)
 */

namespace LibreNMS\OS;

use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessErrorRateDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessMseDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRateDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\OS;

class ApexLynx extends OS implements
    WirelessRssiDiscovery,
    WirelessFrequencyDiscovery,
    WirelessMseDiscovery,
    WirelessRateDiscovery,
    WirelessErrorRateDiscovery
{
    /**
     * @return list<WirelessSensor>
     */
    public function discoverWirelessRssi(): array
    {
        // GIGA-PLUS-MIB::rfRSSIInt
        $oid = '.1.3.6.1.4.1.5454.1.80.3.14.2.0';
        $sensors = [];

        $sensors[] = new WirelessSensor(
            WirelessSensorType::Rssi,
            $this->getDeviceId(),
            $oid,
            'apex-lynx',
            1,
            'RSSI'
        );

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessFrequency(): array
    {
        // GIGA-PLUS-MIB::rfTxFrequencyInt, rfRxFrequencyInt
        $txoid = '.1.3.6.1.4.1.5454.1.80.3.1.1.2.0';
        $rxoid = '.1.3.6.1.4.1.5454.1.80.3.1.2.2.0';

        return [
            new WirelessSensor(
                WirelessSensorType::Frequency,
                $this->getDeviceId(),
                $txoid,
                'apex-lynx',
                0,
                'Tx Frequency'
            ),
            new WirelessSensor(
                WirelessSensorType::Frequency,
                $this->getDeviceId(),
                $rxoid,
                'apex-lynx',
                1,
                'Rx Frequency'
            ),
        ];
    }

    /**
     * @return list<WirelessSensor>
     */
    public function discoverWirelessMse(): array
    {
        // GIGA-PLUS-MIB::modemMSEInt
        $oid = '.1.3.6.1.4.1.5454.1.80.2.4.2.2.0';
        $sensors = [];

        $sensors[] = new WirelessSensor(
            WirelessSensorType::Mse,
            $this->getDeviceId(),
            $oid,
            'apex-lynx',
            1,
            'MSE'
        );

        return $sensors;
    }

    /**
     * @return list<WirelessSensor>
     */
    public function discoverWirelessRate(): array
    {
        // GIGA-PLUS-MIB::rfSpeedInt
        $oid = '.1.3.6.1.4.1.5454.1.80.3.6.4.2.0';
        $sensors = [];

        $sensors[] = new WirelessSensor(
            WirelessSensorType::Rate,
            $this->getDeviceId(),
            $oid,
            'apex-lynx',
            1,
            'Rate'
        );

        return $sensors;
    }

    /**
     * @return list<WirelessSensor>
     */
    public function discoverWirelessErrorRate(): array
    {
        // GIGA-PLUS-MIB::modemBER
        $oid = '.1.3.6.1.4.1.5454.1.80.2.4.1.1.0';
        $sensors = [];

        $sensors[] = new WirelessSensor(
            WirelessSensorType::ErrorRate,
            $this->getDeviceId(),
            $oid,
            'apex-lynx',
            1,
            'BER'
        );

        return $sensors;
    }
}
