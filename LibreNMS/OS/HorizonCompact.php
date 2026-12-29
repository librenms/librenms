<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessErrorsDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\OS;

class HorizonCompact extends OS implements WirelessSnrDiscovery, WirelessPowerDiscovery, WirelessRssiDiscovery, WirelessErrorsDiscovery
{
    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessSnr(): array
    {
        $oid = '.1.3.6.1.4.1.7262.2.2.5.1.2.8.0';

        return [
            new WirelessSensor(WirelessSensorType::Snr, $this->getDeviceId(), $oid, 'horizon-compact', 0, 'SNR', null, 1, 10),
        ];
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessPower(): array
    {
        $oid = '.1.3.6.1.4.1.7262.2.2.5.1.3.2.0';

        return [
            new WirelessSensor(WirelessSensorType::Power, $this->getDeviceId(), $oid, 'horizon-compact', 0, 'Tx Power', null, 1, 10),
        ];
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessRssi(): array
    {
        $oid = '.1.3.6.1.4.1.7262.2.2.5.1.2.4.0';

        return [
            new WirelessSensor(WirelessSensorType::Rssi, $this->getDeviceId(), $oid, 'horizon-compact', 0, 'RSL', null, 1, 10),
        ];
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessErrors(): array
    {
        $oid = '.1.3.6.1.4.1.7262.2.2.5.1.2.15.3.0';

        return [
            new WirelessSensor(WirelessSensorType::Errors, $this->getDeviceId(), $oid, 'horizon-compact', 0, 'Rx Errors', null, 1, 10),
        ];
    }
}
