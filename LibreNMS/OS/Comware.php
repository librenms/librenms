<?php

/**
 * Comware.php
 *
 * H3C/HPE Comware OS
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
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Mempool;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\IfOperStatus;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\MempoolsDiscovery;
use LibreNMS\Interfaces\Discovery\ProcessorDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessApCountDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessClientsDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\UserFuncHelper;
use SnmpQuery;

class Comware extends OS implements
    MempoolsDiscovery,
    ProcessorDiscovery,
    TransceiverDiscovery,
    WirelessApCountDiscovery,
    WirelessClientsDiscovery
{
    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessApCount(): array
    {
        $value = SnmpQuery::get('HH3C-DOT11-ACMT-MIB::hh3cDot11APConnectCount.0')->value();

        if (! is_numeric($value)) {
            return [];
        }

        return [
            new WirelessSensor(
                WirelessSensorType::ApCount,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.25506.2.75.1.1.2.1.0',
                'h3c-wlan',
                1,
                'Connected APs',
                (int) $value
            ),
        ];
    }

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessClients(): array
    {
        $sensors = [];
        $totalValue = SnmpQuery::get('HH3C-DOT11-ACMT-MIB::hh3cDot11StationConnectCount.0')->value();

        if (is_numeric($totalValue)) {
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Clients,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.25506.2.75.1.1.2.2.0',
                'h3c-wlan',
                1,
                'Wireless Clients',
                (int) $totalValue
            );
        }

        $ssidPrefix = '1.3.6.1.4.1.25506.2.75.2.1.4.1.4.';
        $clientOid = '.1.3.6.1.4.1.25506.2.75.2.2.6.1.6';

        $ssidValues = SnmpQuery::numeric()->walk('HH3C-DOT11-APMT-MIB::hh3cDot11SSID')->values();
        $clientValues = SnmpQuery::numeric()->walk('HH3C-DOT11-APMT-MIB::hh3cDot11BSSStationCurAssocSum')->values();

        $ssidGroups = [];

        // Match BSS client counters to SSIDs using their shared index.
        foreach ($ssidValues as $fullOid => $ssid) {
            $fullOid = ltrim((string) $fullOid, '.');

            if (! str_starts_with($fullOid, $ssidPrefix)) {
                continue;
            }

            $index = substr($fullOid, strlen($ssidPrefix));
            $ssid = trim(trim((string) $ssid), '"');

            if ($ssid === '') {
                continue;
            }

            $ssidGroups[$ssid][] = $clientOid . '.' . $index;
        }

        // Aggregate client counts across all BSS instances of each SSID.
        foreach ($ssidGroups as $ssid => $oids) {
            $total = 0;
            $valid = 0;

            foreach ($oids as $oid) {
                $value = $clientValues[ltrim($oid, '.')]
                    ?? $clientValues[$oid]
                    ?? null;

                if (is_numeric($value)) {
                    $total += (int) $value;
                    $valid++;
                }
            }

            if ($valid !== count($oids)) {
                continue;
            }

            $sensors[] = new WirelessSensor(
                WirelessSensorType::Clients,
                $this->getDeviceId(),
                $oids,
                'h3c-ssid',
                'ssid-' . substr(sha1($ssid), 0, 12),
                'SSID: ' . $ssid,
                $total,
                1,
                1,
                'sum'
            );
        }

        return $sensors;
    }

    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device); // yaml

        // serial
        $serial_nums = explode("\n", (string) snmp_walk($this->getDeviceArray(), 'hh3cEntityExtManuSerialNum', '-Osqv', 'HH3C-ENTITY-EXT-MIB'));
        $serial = trim($serial_nums[0]); // use the first s/n

        // some HPE models (ex. 1920) return the H3C board serial here, the HPE serial is only in ENTITY-MIB
        if ($serial === '' || preg_match('/^21[0-9A-Z]{18}$/', $serial)) {
            $entity_serials = array_filter(SnmpQuery::walk('ENTITY-MIB::entPhysicalSerialNum')->values());
            $serial = reset($entity_serials) ?: $serial;
        }

        $this->getDevice()->serial = $serial;
    }

    public function discoverMempools(): Collection
    {
        $mempools = new Collection();
        $data = snmpwalk_group($this->getDeviceArray(), 'hh3cEntityExtMemUsage', 'HH3C-ENTITY-EXT-MIB');

        if (empty($data)) {
            return $mempools; // avoid additional walks
        }

        $data = snmpwalk_group($this->getDeviceArray(), 'hh3cEntityExtMemSize', 'HH3C-ENTITY-EXT-MIB', 1, $data);
        $entity_name = SnmpQuery::walk('ENTITY-MIB::entPhysicalName')->pluck();
        $entity_class = SnmpQuery::enumStrings()->walk('ENTITY-MIB::entPhysicalClass')->pluck();

        foreach ($data as $index => $entry) {
            if (($entity_class[$index] ?? null) == 'module' && $entry['hh3cEntityExtMemUsage'] > 0) {
                $mempools->push(new Mempool([
                    'mempool_index' => $index,
                    'mempool_type' => 'comware',
                    'mempool_class' => 'system',
                    'mempool_descr' => $entity_name[$index] ?? "Module $index",
                    'mempool_precision' => 1,
                    'mempool_perc_oid' => ".1.3.6.1.4.1.25506.2.6.1.1.1.1.8.$index",
                ])->fillUsage(null, $entry['hh3cEntityExtMemSize'] ?? null, null, $entry['hh3cEntityExtMemUsage'] ?? null));
            }
        }

        return $mempools;
    }

    public function discoverTransceivers(): Collection
    {
        return SnmpQuery::cache()->enumStrings()->walk('HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverInfoTable')->mapTable(fn ($data, $ifIndex): Transceiver => new Transceiver([
            'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
            'index' => $ifIndex,
            'type' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverType'] ?? null,
            'vendor' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverVendorName'] ?? null,
            'oui' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverVendorOUI'] ?? null,
            'revision' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverRevisionNumber'] ?? null,
            'model' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverPartNumber'] ?? null,
            'serial' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverSerialNumber'] ?? null,
            'ddm' => isset($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverDiagnostic']) && $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverDiagnostic'] == 'true',
            'cable' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverHardwareType'] ?? null,
            'distance' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverTransferDistance'] ?? null,
            'wavelength' => isset($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverWaveLength']) && $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverWaveLength'] != 2147483647 ? $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverWaveLength'] : null,
            'entity_physical_index' => $ifIndex,
        ]));
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('transceivers', SensorType::Current, SensorType::Dbm, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverTransceiverSensors(): Collection
    {
        $sensors = new Collection;
        $isValid = fn (?string $value): bool => is_numeric($value) && $value != 2147483647;

        foreach (SnmpQuery::cache()->enumStrings()->walk('HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverInfoTable')->throwIfConnectionError()->table(1) as $ifIndex => $data) {
            $port = PortCache::getByIfIndex($ifIndex, $this->getDevice());
            if ($port?->ifAdminStatus !== IfOperStatus::Up || ! isset($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverDiagnostic'])) {
                continue;
            }

            // all thresholds are 0 when the transceiver has none
            $hasThresholds = ! empty($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverTempHiAlarm']);
            $limit = fn (?string $value, int $divisor): ?float => $hasThresholds && is_numeric($value) ? $value / $divisor : null;
            $dbmLimit = fn (?string $value): ?float => is_numeric($value) && $value > 0 ? round(UserFuncHelper::apply('uw_to_dbm', $value / 10), 2) : null;

            if ($isValid($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverBiasCurrent'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'current',
                    'sensor_oid' => ".1.3.6.1.4.1.25506.2.70.1.1.1.17.$ifIndex",
                    'sensor_index' => "bias-$ifIndex",
                    'sensor_type' => 'comware',
                    'sensor_descr' => $port->getShortLabel() . ' Bias Current',
                    'sensor_divisor' => 100000,
                    'sensor_limit_low' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverBiasLoAlarm'] ?? null, 1000000),
                    'sensor_limit_low_warn' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverBiasLoWarn'] ?? null, 1000000),
                    'sensor_limit_warn' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverBiasHiWarn'] ?? null, 1000000),
                    'sensor_limit' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverBiasHiAlarm'] ?? null, 1000000),
                    'sensor_current' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverBiasCurrent'] / 100000,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }

            if ($isValid($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverCurRXPower'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.25506.2.70.1.1.1.12.$ifIndex",
                    'sensor_index' => "rx-$ifIndex",
                    'sensor_type' => 'comware',
                    'sensor_descr' => $port->getShortLabel() . ' Receive Power',
                    'sensor_divisor' => 100,
                    'sensor_limit_low' => $dbmLimit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverRcvPwrLoAlarm'] ?? null),
                    'sensor_limit_low_warn' => $dbmLimit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverRcvPwrLoWarn'] ?? null),
                    'sensor_limit_warn' => $dbmLimit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverRcvPwrHiWarn'] ?? null),
                    'sensor_limit' => $dbmLimit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverRcvPwrHiAlarm'] ?? null),
                    'sensor_current' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverCurRXPower'] / 100,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }

            if ($isValid($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverCurTXPower'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.25506.2.70.1.1.1.9.$ifIndex",
                    'sensor_index' => "tx-$ifIndex",
                    'sensor_type' => 'comware',
                    'sensor_descr' => $port->getShortLabel() . ' Transmit Power',
                    'sensor_divisor' => 100,
                    'sensor_limit_low' => $dbmLimit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverPwrOutLoAlarm'] ?? null),
                    'sensor_limit_low_warn' => $dbmLimit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverPwrOutLoWarn'] ?? null),
                    'sensor_limit_warn' => $dbmLimit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverPwrOutHiWarn'] ?? null),
                    'sensor_limit' => $dbmLimit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverPwrOutHiAlarm'] ?? null),
                    'sensor_current' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverCurTXPower'] / 100,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }

            if ($isValid($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverTemperature'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => ".1.3.6.1.4.1.25506.2.70.1.1.1.15.$ifIndex",
                    'sensor_index' => "temp-trans-$ifIndex",
                    'sensor_type' => 'comware',
                    'sensor_descr' => $port->getShortLabel() . ' Module',
                    'sensor_limit_low' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverTempLoAlarm'] ?? null, 1000),
                    'sensor_limit_low_warn' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverTempLoWarn'] ?? null, 1000),
                    'sensor_limit_warn' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverTempHiWarn'] ?? null, 1000),
                    'sensor_limit' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverTempHiAlarm'] ?? null, 1000),
                    'sensor_current' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverTemperature'],
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }

            if ($isValid($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverVoltage'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'voltage',
                    'sensor_oid' => ".1.3.6.1.4.1.25506.2.70.1.1.1.16.$ifIndex",
                    'sensor_index' => "volt-$ifIndex",
                    'sensor_type' => 'comware',
                    'sensor_descr' => $port->getShortLabel() . ' Supply Voltage',
                    'sensor_divisor' => 100,
                    'sensor_limit_low' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverVccLoAlarm'] ?? null, 10000),
                    'sensor_limit_low_warn' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverVccLoWarn'] ?? null, 10000),
                    'sensor_limit_warn' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverVccHiWarn'] ?? null, 10000),
                    'sensor_limit' => $limit($data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverVccHiAlarm'] ?? null, 10000),
                    'sensor_current' => $data['HH3C-TRANSCEIVER-INFO-MIB::hh3cTransceiverVoltage'] / 100,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }
        }

        return $sensors;
    }
}
