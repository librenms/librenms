<?php

/**
 * AviatWtm.php
 *
 * Aviat WTM
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2020 Josh Baird
 * @author     Josh Baird<joshbaird@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Device;
use App\Models\Sensor;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRateDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class AviatWtm extends OS implements
    OSDiscovery,
    WirelessFrequencyDiscovery,
    WirelessRateDiscovery,
    WirelessRssiDiscovery,
    WirelessSnrDiscovery,
    WirelessPowerDiscovery
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device);

        if (empty($device->version)) {
            $entities = SnmpQuery::walk([
                'ENTITY-MIB::entPhysicalSoftwareRev',
                'ENTITY-MIB::entPhysicalName',
            ])->table(1);

            $fallback = null;
            foreach ($entities as $entity) {
                $version = trim((string) ($entity['ENTITY-MIB::entPhysicalSoftwareRev'] ?? ''));
                if ($version === '') {
                    continue;
                }

                if (str_ends_with(trim((string) ($entity['ENTITY-MIB::entPhysicalName'] ?? '')), '/SPM')) {
                    $device->version = $version;

                    return;
                }

                $fallback ??= $version;
            }

            if ($fallback !== null) {
                $device->version = $fallback;
            }
        }
    }

    /**
     * AOS 6.x sets both entPhySensorScale and entPhySensorPrecision for the same scale,
     * and emits 1000000000 for RFC 3433 overflow sentinel readings.
     */
    protected function entitySensor(Sensor $sensor, array $entry): ?Sensor
    {
        $rawValue = $entry['entPhySensorValue'] ?? null;
        if ($rawValue == 1000000000) {
            return null;
        }

        $scaleName = $entry['entPhySensorScale'] ?? null;
        $precision = $entry['entPhySensorPrecision'] ?? null;
        if ($scaleName !== null && $scaleName !== 'units' && is_numeric($precision) && $precision > 0 && is_numeric($rawValue)) {
            $scale = self::entitySensorScale($scaleName, 0);
            if ($scale === null) {
                return null;
            }

            [$divisor, $multiplier] = $scale;
            $current = $rawValue * $multiplier / $divisor;
            if ($sensor->sensor_class === SensorType::Temperature->value && $current > 200) {
                return null;
            }

            $sensor->sensor_divisor = $divisor;
            $sensor->sensor_multiplier = $multiplier;
            $sensor->sensor_current = $current;
        }

        return $sensor;
    }

    /**
     * Discover wireless tx or rx power. This is in dBm. Type is power.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessFrequency(): array
    {
        $sensors = [];
        $name = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalName')->pluck();
        $frequency = snmpwalk_cache_oid($this->getDeviceArray(), 'aviatRfFreqTx', [], 'AVIAT-RF-MIB:');
        foreach ($frequency as $index => $data) {
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Frequency,
                $this->getDeviceId(),
                ".1.3.6.1.4.1.2509.9.5.2.1.1.1.$index",
                'aviat-wtm-carrier-tx-freq',
                $index,
                'TX Frequency (' . ($name[$index] ?? '') . ')',
                $data['aviatRfFreqTx'],
                1,
                1000
            );
        }

        return $sensors;
    }

    /**
     * Discover wireless tx or rx capacity. This is in bps. Type is rate.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessRate(): array
    {
        $sensors = [];
        $name = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalName')->pluck();

        $tx = snmpwalk_cache_oid($this->getDeviceArray(), 'aviatModemCurCapacityTx', [], 'AVIAT-MODEM-MIB');
        foreach ($tx as $index => $data) {
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Rate,
                $this->getDeviceId(),
                ".1.3.6.1.4.1.2509.9.3.2.1.1.11.$index",
                'aviat-wtm-carrier-tx-rate',
                $index,
                'TX Capacity (' . ($name[$index] ?? '') . ')',
                $data['aviatModemCurCapacityTx'],
                1000
            );
        }

        $rx = snmpwalk_cache_oid($this->getDeviceArray(), 'aviatModemCurCapacityRx', [], 'AVIAT-MODEM-MIB');
        foreach ($rx as $index => $data) {
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Rate,
                $this->getDeviceId(),
                ".1.3.6.1.4.1.2509.9.3.2.1.1.12.$index",
                'aviat-wtm-carrier-rx-rate',
                $index,
                'RX Capacity (' . ($name[$index] ?? '') . ')',
                $data['aviatModemCurCapacityRx'],
                1000
            );
        }

        return $sensors;
    }

    /**
     * Discover wireless tx or rx RSL. This is in dbm. Type is rssi.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessRssi(): array
    {
        $sensors = [];
        $name = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalName')->pluck();
        $rsl = snmpwalk_cache_oid($this->getDeviceArray(), 'aviatRxPerformRslReadingCurrent', [], 'AVIAT-RXPERFORMANCE-MIB');

        foreach ($rsl as $index => $data) {
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Rssi,
                $this->getDeviceId(),
                ".1.3.6.1.4.1.2509.9.15.2.2.1.4.$index",
                'aviat-wtm-carrier-rsl',
                $index,
                'RSL (' . ($name[$index] ?? '') . ')',
                $data['aviatRxPerformRslReadingCurrent'],
                1,
                10
            );
        }

        return $sensors;
    }

    /**
     * Discover wireless SNR (CINR). This is in dbm. Type is snr.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessSnr(): array
    {
        $sensors = [];
        $name = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalName')->pluck();
        $snr = snmpwalk_cache_oid($this->getDeviceArray(), 'aviatRxPerformCinrReadingCurrent', [], 'AVIAT-RXPERFORMANCE-EX-MIB');

        foreach ($snr as $index => $data) {
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Snr,
                $this->getDeviceId(),
                ".1.3.6.1.4.1.2509.9.33.2.2.1.3.$index",
                'aviat-wtm-carrier-snr',
                $index,
                'SNR (' . ($name[$index] ?? '') . ')',
                $data['aviatRxPerformCinrReadingCurrent'],
                1,
                10
            );
        }

        return $sensors;
    }

    /**
     * Discover wireless TX power. This is in dbm. Type is power.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessPower(): array
    {
        $sensors = [];
        $name = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalName')->pluck();
        $power = snmpwalk_cache_oid($this->getDeviceArray(), 'aviatRxPerformTxpowReadingCurrent', [], 'AVIAT-RXPERFORMANCE-EX-MIB');

        foreach ($power as $index => $data) {
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Power,
                $this->getDeviceId(),
                ".1.3.6.1.4.1.2509.9.33.2.2.1.7.$index",
                'aviat-wtm-carrier-txpower',
                $index,
                'TX Power (' . ($name[$index] ?? '') . ')',
                $data['aviatRxPerformTxpowReadingCurrent'],
                1,
                10
            );
        }

        return $sensors;
    }
}
