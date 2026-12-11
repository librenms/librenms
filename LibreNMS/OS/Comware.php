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
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\MempoolsDiscovery;
use LibreNMS\Interfaces\Discovery\ProcessorDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessApCountDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessClientsDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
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
                'ssid-' . substr(sha1((string) $ssid), 0, 12),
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
        $this->getDevice()->serial = $serial_nums[0]; // use the first s/n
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
}
