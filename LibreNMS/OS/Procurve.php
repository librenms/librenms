<?php

/*
 * Procurve.php
 *
 * -Description-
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
 * @package    LibreNMS
 * @link       https://www.librenms.org
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\PortsNac;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Interfaces\Polling\NacPolling;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\Number;
use LibreNMS\Util\Rewrite;
use LibreNMS\Util\UserFuncHelper;
use SnmpQuery;

class Procurve extends \LibreNMS\OS implements OSPolling, NacPolling, TransceiverDiscovery
{
    public function pollOS(DataStorageInterface $datastore): void
    {
        $FdbAddressCount = snmp_get($this->getDeviceArray(), 'hpSwitchFdbAddressCount.0', '-Ovqn', 'STATISTICS-MIB');

        if (is_numeric($FdbAddressCount)) {
            $rrd_def = RrdDefinition::make()->addDataset('value', 'GAUGE', -1, 100000);

            $fields = [
                'value' => $FdbAddressCount,
            ];

            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($this->getDeviceArray(), 'fdb_count', $tags, $fields);

            $this->enableGraph('fdb_count');
        }
    }

    public function pollNac(): Collection
    {
        $nac = new Collection();

        $enabled = SnmpQuery::mibs(['IEEE8021-PAE-MIB'])->hideMib()->enumStrings()->get('dot1xPaeSystemAuthControl.0')->value();
        if ($enabled !== 'enabled') {
            return $nac;
        }

        $rowSet = [];

        $table = SnmpQuery::mibDir('hp')->mibs(['HP-DOT1X-EXTENSIONS-MIB'])->hideMib()->enumStrings()->walk('hpicfDot1xSMAuthConfigTable')->table(2);

        foreach ($table as $ifIndex => $entry) {
            $nacEntry = array_pop($entry);

            $rowSet[$ifIndex] = [
                'domain' => '',
                'ip_address' => '',
                'host_mode' => '',
                'authz_by' => '',
                'username' => '',
            ];

            $rowSet[$ifIndex]['authc_status'] = match ($nacEntry['hpicfDot1xSMAuthPaeState']) {
                null => '',
                'connecting' => 'authcFailed',
                'authenticated' => 'authcSuccess',
                default => $nacEntry['hpicfDot1xSMAuthPaeState']
            };

            $rowSet[$ifIndex]['mac_address'] = $nacEntry['hpicfDot1xSMAuthMacAddr'];

            $rowSet[$ifIndex]['timeout'] = $nacEntry['hpicfDot1xSMAuthSessionTimeout'];
        }

        $table = SnmpQuery::mibs(['IEEE8021-PAE-MIB'])->hideMib()->enumStrings()->walk('dot1xAuthConfigTable')->table(2);
        foreach ($table as $ifIndex => $row) {
            if (! isset($rowSet[$ifIndex])) {
                continue;
            }

            $rowSet[$ifIndex]['auth_id'] = $ifIndex;
            $rowSet[$ifIndex]['authz_status'] = match ($row['dot1xAuthAuthControlledPortStatus']) {
                'authorized' => 'authorizationSuccess',
                'unauthorized' => 'authorizationFailed',
                default => $row['dot1xAuthAuthControlledPortStatus']
            };

            $rowSet[$ifIndex]['port_id'] = (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
        }

        $table = SnmpQuery::mibs(['HP-DOT1X-EXTENSIONS-MIB'])->mibDir('hp')->hideMib()->enumStrings()->walk('hpicfDot1xAuthSessionStatsTable')->table(2);
        foreach ($table as $ifIndex => $entry) {
            if (! isset($rowSet[$ifIndex])) {
                continue;
            }
            $nacEntry = array_pop($entry);

            $rowSet[$ifIndex]['vlan'] = $nacEntry['hpicfDot1xAuthSessionVid'];
            $rowSet[$ifIndex]['authz_by'] = $nacEntry['hpicfDot1xAuthSessionAuthenticMethod'];
            $rowSet[$ifIndex]['username'] = $nacEntry['hpicfDot1xAuthSessionUserName'];
            $rowSet[$ifIndex]['time_elapsed'] = $nacEntry['hpicfDot1xAuthSessionTime'] / 100;
        }

        $table = SnmpQuery::mibs(['HP-DOT1X-EXTENSIONS-MIB'])->hideMib()->enumStrings()->walk('hpicfDot1xPaePortTable')->table(2);
        foreach ($table as $ifIndex => $nacEntry) {
            if (! isset($rowSet[$ifIndex])) {
                continue;
            }

            $rowSet[$ifIndex]['method'] = ($nacEntry['hpicfDot1xPaePortAuth'] === 'true') ? 'dot1x' : '';
        }

        foreach ($rowSet as $row) {
            $nac->put($row['mac_address'], new PortsNac($row));
        }

        return $nac;
    }

    public function discoverTransceivers(): Collection
    {
        return SnmpQuery::cache()->walk('HP-ICF-TRANSCEIVER-MIB::hpicfXcvrInfoTable')->mapTable(fn ($data, $ifIndex): Transceiver => new Transceiver([
            'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
            'index' => $ifIndex,
            'entity_physical_index' => $ifIndex,
            'type' => $data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrType'] ?? null,
            'date' => $data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrManufacDate'] ?? null,
            'model' => $data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrModel'] ?? null,
            'serial' => $data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrSerial'] ?? null,
            'ddm' => empty($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrDiagnostics']) ? 0 : 1,
            'distance' => isset($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrTxDist']) ? Number::extract($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrTxDist']) : null,
            'wavelength' => isset($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrWavelength']) ? Number::extract($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrTxDist']) : null,
            'connector' => $data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrConnectorType'] ?? null,
        ]));
    }

    /**
     * In PHP because the power is in thousandths of dBm, but its thresholds are in tenths of microwatts.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('procurve-transceiver-power', SensorType::Dbm)]
    protected function discoverTransceiverPowerSensors(): Collection
    {
        $sensors = new Collection;
        $transceivers = SnmpQuery::cache()->walk('HP-ICF-TRANSCEIVER-MIB::hpicfXcvrInfoTable')->throwIfConnectionError()->table(1);
        $toDbm = fn (?string $value): ?float => is_numeric($value) ? round(new UserFuncHelper($value / 10)->uwToDbm(), 2) : null;

        foreach ($transceivers as $ifIndex => $data) {
            if (! isset($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrDiagnosticsUpdate'])) {
                continue;
            }

            $port = Rewrite::shortenIfName($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrPortDesc'] ?? '');
            $rxPower = $data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrRxPower'] ?? null;
            $txPower = $data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrTxPower'] ?? null;

            // -99999999 is no power (0 microwatts)
            if (is_numeric($rxPower) && $rxPower != -99999999) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.11.2.14.11.5.1.82.1.1.1.1.15.$ifIndex",
                    'sensor_index' => "hpicfXcvrRxPower.$ifIndex",
                    'sensor_type' => 'procurve',
                    'sensor_descr' => "$port Rx Power",
                    'sensor_divisor' => 1000,
                    'sensor_limit_low' => $toDbm($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrRcvPwrLoAlarm'] ?? null),
                    'sensor_limit_low_warn' => $toDbm($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrRcvPwrLoWarn'] ?? null),
                    'sensor_limit_warn' => $toDbm($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrRcvPwrHiWarn'] ?? null),
                    'sensor_limit' => $toDbm($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrRcvPwrHiAlarm'] ?? null),
                    'sensor_current' => $rxPower / 1000,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }

            if (is_numeric($txPower) && $txPower != -99999999) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.11.2.14.11.5.1.82.1.1.1.1.14.$ifIndex",
                    'sensor_index' => "hpicfXcvrTxPower.-$ifIndex",
                    'sensor_type' => 'procurve',
                    'sensor_descr' => "$port Tx Power",
                    'sensor_divisor' => 1000,
                    'sensor_limit_low' => $toDbm($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrPwrOutLoAlarm'] ?? null),
                    'sensor_limit_low_warn' => $toDbm($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrPwrOutLoWarn'] ?? null),
                    'sensor_limit_warn' => $toDbm($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrPwrOutHiWarn'] ?? null),
                    'sensor_limit' => $toDbm($data['HP-ICF-TRANSCEIVER-MIB::hpicfXcvrPwrOutHiAlarm'] ?? null),
                    'sensor_current' => $txPower / 1000,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }
        }

        return $sensors;
    }
}
