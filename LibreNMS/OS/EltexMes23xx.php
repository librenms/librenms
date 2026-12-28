<?php

/**
 * EltexMes23xx.php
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
 * @copyright  2022 PipoCanaja
 * @author     PipoCanaja
 * @author     Peca Nesovanovic
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\EntPhysical;
use App\Models\Ipv6Address;
use App\Models\PortPoe;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Interfaces\Discovery\Ipv6AddressDiscovery;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS\Shared\Radlan;
use LibreNMS\OS\Traits\EntityMib;
use LibreNMS\OS\Traits\MarvellPowerEthernet;
use LibreNMS\Util\IPv6;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class EltexMes23xx extends Radlan implements TransceiverDiscovery, Ipv6AddressDiscovery, PoeDiscovery, PoePolling
{
    use MarvellPowerEthernet;
    use EntityMib {
        EntityMib::discoverEntityPhysical as discoverBaseEntityPhysical;
    }

    public function discoverEntityPhysical(): Collection
    {
        $inventory = $this->discoverBaseEntityPhysical();

        // add in transceivers
        $trans = SnmpQuery::hideMib()->enumStrings()->cache()->walk('ELTEX-MES-PHYSICAL-DESCRIPTION-MIB::eltPhdTransceiverInfoTable')->table(1);
        $ifIndexToEntIndexMap = array_flip($this->getIfIndexEntPhysicalMap());

        foreach ($trans as $ifIndex => $data) {
            $inventory->push(new EntPhysical([
                'entPhysicalIndex' => 1000000 + $ifIndex,
                'entPhysicalDescr' => $data['eltPhdTransceiverInfoType'],
                'entPhysicalClass' => 'sfp-cage',
                'entPhysicalName' => strtoupper((string) $data['eltPhdTransceiverInfoConnectorType']),
                'entPhysicalModelName' => StringHelpers::decodeSnmpHexText($data['eltPhdTransceiverInfoPartNumber']),
                'entPhysicalSerialNum' => $data['eltPhdTransceiverInfoSerialNumber'],
                'entPhysicalContainedIn' => $ifIndexToEntIndexMap[$ifIndex] ?? 0,
                'entPhysicalMfgName' => $data['eltPhdTransceiverInfoVendorName'],
                'entPhysicalHardwareRev' => StringHelpers::decodeSnmpHexText($data['eltPhdTransceiverInfoVendorRev']),
                'entPhysicalParentRelPos' => 0,
                'entPhysicalIsFRU' => 'true',
                'ifIndex' => $ifIndex,
            ]));
        }

        return $inventory;
    }

    public function discoverTransceivers(): Collection
    {
        return SnmpQuery::hideMib()->enumStrings()->cache()->walk('ELTEX-MES-PHYSICAL-DESCRIPTION-MIB::eltPhdTransceiverInfoTable')
            ->mapTable(fn ($data, $ifIndex): Transceiver => new Transceiver([
                'port_id' => PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                'index' => $ifIndex,
                'type' => $data['eltPhdTransceiverInfoComplianceCode'] ?? null,
                'connector' => $data['eltPhdTransceiverInfoConnectorType'] ? strtoupper((string) $data['eltPhdTransceiverInfoConnectorType']) : null,
                'distance' => $data['eltPhdTransceiverInfoTransferDistance'] ?? null,
                'model' => StringHelpers::decodeSnmpHexText($data['eltPhdTransceiverInfoPartNumber'] ?? ''),
                'revision' => StringHelpers::decodeSnmpHexText($data['eltPhdTransceiverInfoVendorRev'] ?? ''),
                'serial' => $data['eltPhdTransceiverInfoSerialNumber'] ?? null,
                'vendor' => StringHelpers::decodeSnmpHexText($data['eltPhdTransceiverInfoVendorName'] ?? ''),
                'wavelength' => $data['eltPhdTransceiverInfoWaveLength'] ?? null,
                'entity_physical_index' => 1000000 + $ifIndex, // see discoverEntityPhysical()
            ]));
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('transceiver', SensorType::Current, SensorType::Dbm, SensorType::State, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverTransceiverSensors(): Collection
    {
        $tests = [
            'rlPhyTestTableTransceiverTemp' => [SensorType::Temperature, 5, 'SfpTemp', 'rlPhyTestTableTransceiverTemp', 1, 'temperature'],
            'rlPhyTestTableTransceiverSupply' => [SensorType::Voltage, 6, 'SfpVolt', 'rlPhyTestTableTransceiverSupply', 1000000, 'supply'],
            'rlPhyTestTableTxBias' => [SensorType::Current, 7, 'SfpTxBias', 'rlPhyTestTableTxBias', 1000000, 'txBias'],
            'rlPhyTestTableTxOutput' => [SensorType::Dbm, 8, 'SfpTxDbm', 'rlPhyTestTableTxOpticalPower', 1000, 'txOutput'],
            'rlPhyTestTableRxOpticalPower' => [SensorType::Dbm, 9, 'SfpRxDbm', 'rlPhyTestTableRxOpticalPower', 1000, 'rxOpticalPower'],
            'rlPhyTestTableLOS' => [SensorType::State, 11, 'SfpLOS', 'rlPhyTestGetTable', 1, ''],
        ];

        $thresholds = SnmpQuery::walk('ELTEX-MES-PHYSICAL-DESCRIPTION-MIB::eltPhdTransceiverThresholdTable')->throwIfConnectionError()->table(2);

        return SnmpQuery::walk('RADLAN-PHY-MIB::rlPhyTestGetResult')->throwIfConnectionError()
            ->mapTable(function (array $data, $ifIndex, $test) use ($tests, $thresholds): ?Sensor {
                if (! isset($tests[$test])) {
                    return null;
                }

                [$type, $testId, $name, $sensorType, $divisor, $threshold] = $tests[$test];
                $limit = function (string $level) use ($thresholds, $ifIndex, $threshold, $divisor): int|float|null {
                    $value = $thresholds[$ifIndex][$threshold]["ELTEX-MES-PHYSICAL-DESCRIPTION-MIB::eltPhdTransceiverThreshold$level"] ?? null;

                    // 2147483647 is not available
                    return $value === null || $value == 2147483647 ? null : $value / $divisor;
                };

                $sensor = new Sensor([
                    'poller_type' => 'snmp',
                    'sensor_class' => $type->value,
                    'sensor_oid' => ".1.3.6.1.4.1.89.90.1.2.1.3.$ifIndex.$testId",
                    'sensor_index' => $name . $ifIndex,
                    'sensor_type' => $sensorType,
                    'sensor_descr' => "$name-" . PortCache::getNameFromIfIndex($ifIndex, $this->getDevice()),
                    'sensor_divisor' => $divisor,
                    'sensor_multiplier' => 1,
                    'sensor_limit_low' => $limit('LowAlarm'),
                    'sensor_limit_low_warn' => $limit('LowWarning'),
                    'sensor_limit_warn' => $limit('HighWarning'),
                    'sensor_limit' => $limit('HighAlarm'),
                    'sensor_current' => $data['RADLAN-PHY-MIB::rlPhyTestGetResult'] / $divisor,
                    'entPhysicalIndex' => 1000000 + $ifIndex,
                    'group' => 'transceiver',
                ]);

                return $type === SensorType::State ? $sensor->withStates([
                    ['value' => 0, 'descr' => 'False', 'generic' => 0],
                    ['value' => 1, 'descr' => 'True', 'generic' => 2],
                ]) : $sensor;
            })->filter()->values();
    }

    public function discoverIpv6Addresses(): Collection
    {
        $ips = new Collection;

        $ips = $ips->merge(SnmpQuery::enumStrings()->walk([
            'IP-MIB::ipAddressIfIndex.ipv6',
            'RADLAN-IPv6::rlIpAddressTable',
        ])->throwIfConnectionError()->mapTable(function ($data, $addrType, $address = '') {
            if ($addrType == 'ipv6') {
                try {
                    $ip = IPv6::fromHexString($address);

                    return new Ipv6Address([
                        'ipv6_address' => $ip->uncompressed(),
                        'ipv6_compressed' => $ip->compressed(),
                        'ipv6_prefixlen' => $data['RADLAN-IPv6::rlIpAddressPrefixLength'] ?? '',
                        'ipv6_origin' => $data['RADLAN-IPv6::rlIpAddressType'] ?? 'unknown',
                        'port_id' => PortCache::getIdFromIfIndex($data['IP-MIB::ipAddressIfIndex'], $this->getDevice()),
                    ]);
                } catch (InvalidIpException $e) {
                    Log::error('Failed to parse IP: ' . $e->getMessage());

                    return null;
                }
            }
        }));

        $ips = $ips->filter();

        return $ips->isNotEmpty() ? $ips : parent::discoverIpv6Addresses();
    }

    /**
     * @return Collection<int|string, PortPoe>
     */
    public function pollPoe(): Collection
    {
        return $this->pollMarvellPoe('MARVELL-POE-MIB');
    }
}
