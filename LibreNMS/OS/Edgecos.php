<?php

/**
 * Edgecos.php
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
 * @link       https://www.librenms.org
 *
 * @copyright  2018 Tony Murray
 * @copyright  2026 Frederik Kriewitz
 * @author     Tony Murray <murraytony@gmail.com>
 * @author     Frederik Kriewitz <frederik@kriewitz.eu>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Mempool;
use App\Models\Processor;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Discovery\Yaml\YamlSnmpData;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\MempoolsDiscovery;
use LibreNMS\Interfaces\Discovery\ProcessorDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class Edgecos extends OS implements MempoolsDiscovery, ProcessorDiscovery, TransceiverDiscovery
{
    public function discoverMempools(): Collection
    {
        $mib = $this->findMib();
        $data = snmp_get_multi_oid($this->getDeviceArray(), ['memoryTotal.0', 'memoryFreed.0', 'memoryAllocated.0'], '-OUQs', $mib);

        if ($data === []) {
            return new Collection();
        }

        $mempool = new Mempool([
            'mempool_index' => 0,
            'mempool_type' => 'edgecos',
            'mempool_class' => 'system',
            'mempool_precision' => 1,
            'mempool_descr' => 'Memory',
            'mempool_perc_warn' => 90,
        ]);

        if (! empty($data['memoryAllocated.0'])) {
            $mempool->mempool_used_oid = match ($mib) {
                'ECS2100-MIB' => '.1.3.6.1.4.1.259.10.1.43.1.39.3.2.0',
                'ECS3510-MIB' => '.1.3.6.1.4.1.259.10.1.27.1.39.3.2.0',
                'ECS4100-52T-MIB' => '.1.3.6.1.4.1.259.10.1.46.1.39.3.2.0',
                'ECS4110-MIB' => '.1.3.6.1.4.1.259.10.1.39.1.39.3.2.0',
                'ECS4120-MIB' => '.1.3.6.1.4.1.259.10.1.45.1.39.3.2.0',
                'ECS4150-MIB' => '.1.3.6.1.4.1.259.10.1.55.1.39.3.2.0',
                'ECS4210-MIB' => '.1.3.6.1.4.1.259.10.1.42.101.1.39.3.2.0',
                'ECS4510-MIB' => '.1.3.6.1.4.1.259.10.1.24.1.39.3.2.0',
                'ECS4610-24F-MIB' => '.1.3.6.1.4.1.259.10.1.5.1.39.3.2.0',
                'ECS4650-MIB' => '.1.3.6.1.4.1.259.10.1.58.1.39.3.2.0',
                'ECS5520-MIB' => '.1.3.6.1.4.1.259.10.1.51.1.39.3.2.0',
                'ES3510MA-MIB' => '.1.3.6.1.4.1.259.8.1.11.1.39.3.2.0',
                'ES3528MO-MIB' => '.1.3.6.1.4.1.259.6.10.94.1.39.3.2.0',
                'ES3528MV2-MIB' => '.1.3.6.1.4.1.259.10.1.22.1.39.3.2.0',
                default => null,
            };
        } else {
            $mempool->mempool_free_oid = match ($mib) {
                'ECS2100-MIB' => '.1.3.6.1.4.1.259.10.1.43.1.39.3.3.0',
                'ECS3510-MIB' => '.1.3.6.1.4.1.259.10.1.27.1.39.3.3.0',
                'ECS4100-52T-MIB' => '.1.3.6.1.4.1.259.10.1.46.1.39.3.3.0',
                'ECS4110-MIB' => '.1.3.6.1.4.1.259.10.1.39.1.39.3.3.0',
                'ECS4120-MIB' => '.1.3.6.1.4.1.259.10.1.45.1.39.3.3.0',
                'ECS4150-MIB' => '.1.3.6.1.4.1.259.10.1.55.1.39.3.3.0',
                'ECS4210-MIB' => '.1.3.6.1.4.1.259.10.1.42.101.1.39.3.3.0',
                'ECS4510-MIB' => '.1.3.6.1.4.1.259.10.1.24.1.39.3.3.0',
                'ECS4610-24F-MIB' => '.1.3.6.1.4.1.259.10.1.5.1.39.3.3.0',
                'ECS4650-MIB' => '.1.3.6.1.4.1.259.10.1.58.1.39.3.3.0',
                'ECS5520-MIB' => '.1.3.6.1.4.1.259.10.1.51.1.39.3.3.0',
                'ES3510MA-MIB' => '.1.3.6.1.4.1.259.8.1.11.1.39.3.3.0',
                'ES3528MO-MIB' => '.1.3.6.1.4.1.259.6.10.94.1.39.3.3.0',
                'ES3528MV2-MIB' => '.1.3.6.1.4.1.259.10.1.22.1.39.3.3.0',
                default => null,
            };
        }

        $mempool->fillUsage($data['memoryAllocated.0'] ?? null, $data['memoryTotal.0'] ?? null, $data['memoryFreed.0']);

        return new Collection([$mempool]);
    }

    public function discoverOS(Device $device): void
    {
        $mib = $this->findMib();
        $data = snmp_get_multi($this->getDeviceArray(), ['swOpCodeVer.1', 'swProdName.0', 'swSerialNumber.1', 'swHardwareVer.1'], '-OQUs', $mib);

        $device->version = isset($data[1]['swHardwareVer'], $data[1]['swOpCodeVer']) ? trim($data[1]['swHardwareVer'] . ' ' . $data[1]['swOpCodeVer']) : null;
        $device->hardware = $data[0]['swProdName'] ?? null;
        $device->serial = $data[1]['swSerialNumber'] ?? null;
    }

    /**
     * Returns a Collection of Processor models that have been discovered
     *
     * @return Collection<Processor>
     */
    public function discoverProcessors(): Collection
    {
        $device = $this->getDevice();

        if (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.24.')) { //ECS4510
            $oid = '.1.3.6.1.4.1.259.10.1.24.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.22.')) { //ECS3528
            $oid = '.1.3.6.1.4.1.259.10.1.22.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.39.')) { //ECS4110
            $oid = '.1.3.6.1.4.1.259.10.1.39.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.45.')) { //ECS4120
            $oid = '.1.3.6.1.4.1.259.10.1.45.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.55.')) { //ECS4150
            $oid = '.1.3.6.1.4.1.259.10.1.55.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.42.')) { //ECS4210
            $oid = '.1.3.6.1.4.1.259.10.1.42.101.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.58.')) { //ECS4650
            $oid = '.1.3.6.1.4.1.259.10.1.58.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.51.')) { //ECS5520
            $oid = '.1.3.6.1.4.1.259.10.1.51.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.27.')) { //ECS3510
            $oid = '.1.3.6.1.4.1.259.10.1.27.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.8.1.11.')) { //ES3510MA
            $oid = '.1.3.6.1.4.1.259.8.1.11.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.46.')) { //ECS4100-52T
            $oid = '.1.3.6.1.4.1.259.10.1.46.1.39.2.1.0';
        } elseif (str_starts_with($device->sysObjectID, '.1.3.6.1.4.1.259.10.1.5')) { //ECS4610-24F
            $oid = '.1.3.6.1.4.1.259.10.1.5.1.39.2.1.0';
        }

        if (isset($oid)) {
            $value = SnmpQuery::get($oid)->value();
            if (is_numeric($value)) {
                return collect([
                    new Processor([
                        'processor_type' => $this->getName(),
                        'processor_oid' => $oid,
                        'processor_index' => 0,
                        'processor_usage' => $value,
                    ]),
                ]);
            }
        }

        return parent::discoverProcessors();
    }

    /**
     * Returns an array of LibreNMS\Device\Transceiver objects that have been discovered
     *
     * @return Collection<Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        $mib = $this->findMib();

        return SnmpQuery::mibs([$mib])->hideMib()->walk('portMediaInfoTable')->mapTable(function ($data, $ifIndex): Transceiver {
            $distance = Number::cast($data['portMediaInfoLinklength'] ?? null);
            $wavelength = Number::cast($data['portMediaInfoWavelength'] ?? null);

            return new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                'index' => $ifIndex,
                'entity_physical_index' => $ifIndex,
                'type' => $data['portMediaInfoEthComplianceCodes'] ?? null,
                'vendor' => $data['portMediaInfoVendorName'] ?? null,
                'oui' => $data['portMediaInfoVendorOUI'] ?? null,
                'model' => $data['portMediaInfoPartNumber'] ?? null,
                'revision' => $data['portMediaInfoRevision'] ?? null,
                'serial' => $data['portMediaInfoSerialNumber'] ?? null,
                'date' => $data['portMediaInfoDateCode'] ?? null,
                'cable' => $data['portMediaInfoFiberType'] ?? null,
                'distance' => $distance,
                'wavelength' => $wavelength,
                'connector' => $data['portMediaInfoConnectorType'] ?? null,
            ]);
        })->filter();
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('transceivers', SensorType::Current, SensorType::Dbm, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverTransceiverSensors(): Collection
    {
        $sensors = new Collection;
        $mib = $this->findMib();

        $tableOid = match ($mib) {
            'ECS2100-MIB' => '.1.3.6.1.4.1.259.10.1.43.1.2.11',
            'ECS3510-MIB' => '.1.3.6.1.4.1.259.10.1.27.1.2.11',
            'ECS4100-52T-MIB' => '.1.3.6.1.4.1.259.10.1.46.1.2.11',
            'ECS4110-MIB' => '.1.3.6.1.4.1.259.10.1.39.1.2.11',
            'ECS4120-MIB' => '.1.3.6.1.4.1.259.10.1.45.1.2.11',
            'ECS4150-MIB' => '.1.3.6.1.4.1.259.10.1.55.1.2.11',
            'ECS4210-MIB' => '.1.3.6.1.4.1.259.10.1.42.101.1.2.11',
            'ECS4510-MIB' => '.1.3.6.1.4.1.259.10.1.24.1.2.11',
            'ECS4650-MIB' => '.1.3.6.1.4.1.259.10.1.58.1.2.11',
            'ECS5520-MIB' => '.1.3.6.1.4.1.259.10.1.51.1.2.11',
            'ES3510MA-MIB' => '.1.3.6.1.4.1.259.8.1.11.1.2.11',
            'ES3528MV2-MIB' => '.1.3.6.1.4.1.259.10.1.22.1.2.11',
            default => null,
        };

        if ($tableOid === null) {
            return $sensors;
        }

        $transceivers = SnmpQuery::hideMib()->walk("$mib::portOpticalMonitoringInfoTable")->throwIfConnectionError()->table(1);
        if (empty($transceivers)) {
            return $sensors;
        }

        $thresholds = SnmpQuery::hideMib()->walk("$mib::portTransceiverThresholdInfoTable")->table(1);
        // values are strings like "-2.45 dBm normal", thresholds are integers in hundredths of the same unit
        $limit = fn (?string $value, int $divisor = 1): ?float => is_numeric($value) ? $value / (100 * $divisor) : null;

        foreach ($transceivers as $ifIndex => $transceiver) {
            $ifName = PortCache::getNameFromIfIndex($ifIndex, $this->getDevice());

            if (isset($transceiver['portOpticalMonitoringInfoTemperature'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => "$tableOid.1.2.$ifIndex",
                    'sensor_index' => "portOpticalMonitoringInfoTemperature.$ifIndex",
                    'sensor_type' => 'edgecos',
                    'sensor_descr' => "$ifName Transceiver Temperature",
                    'sensor_limit_low' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTemperatureLowAlarm'] ?? null),
                    'sensor_limit_low_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTemperatureLowWarn'] ?? null),
                    'sensor_limit_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTemperatureHighWarn'] ?? null),
                    'sensor_limit' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTemperatureHighAlarm'] ?? null),
                    'sensor_current' => Number::cast($transceiver['portOpticalMonitoringInfoTemperature']),
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }

            if (isset($transceiver['portOpticalMonitoringInfoVcc'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'voltage',
                    'sensor_oid' => "$tableOid.1.3.$ifIndex",
                    'sensor_index' => "portOpticalMonitoringInfoVcc.$ifIndex",
                    'sensor_type' => 'edgecos',
                    'sensor_descr' => "$ifName Transceiver Voltage",
                    'sensor_limit_low' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoVccLowAlarm'] ?? null),
                    'sensor_limit_low_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoVccLowWarn'] ?? null),
                    'sensor_limit_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoVccHighWarn'] ?? null),
                    'sensor_limit' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoVccHighAlarm'] ?? null),
                    'sensor_current' => Number::cast($transceiver['portOpticalMonitoringInfoVcc']),
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }

            if (isset($transceiver['portOpticalMonitoringInfoTxBiasCurrent'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'current',
                    'sensor_oid' => "$tableOid.1.4.$ifIndex",
                    'sensor_index' => "portOpticalMonitoringInfoTxBiasCurrent.$ifIndex",
                    'sensor_type' => 'edgecos',
                    'sensor_descr' => "$ifName Transceiver Bias Current",
                    'sensor_divisor' => 1000,
                    'sensor_limit_low' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTxBiasCurrentLowAlarm'] ?? null, 1000),
                    'sensor_limit_low_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTxBiasCurrentLowWarn'] ?? null, 1000),
                    'sensor_limit_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTxBiasCurrentHighWarn'] ?? null, 1000),
                    'sensor_limit' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTxBiasCurrentHighAlarm'] ?? null, 1000),
                    'sensor_current' => Number::cast($transceiver['portOpticalMonitoringInfoTxBiasCurrent']) / 1000,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }

            if (isset($transceiver['portOpticalMonitoringInfoTxPower'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => "$tableOid.1.5.$ifIndex",
                    'sensor_index' => "portOpticalMonitoringInfoTxPower.$ifIndex",
                    'sensor_type' => 'edgecos',
                    'sensor_descr' => "$ifName Transceiver Transmit Power",
                    'sensor_limit_low' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTxPowerLowAlarm'] ?? null),
                    'sensor_limit_low_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTxPowerLowWarn'] ?? null),
                    'sensor_limit_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTxPowerHighWarn'] ?? null),
                    'sensor_limit' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoTxPowerHighAlarm'] ?? null),
                    'sensor_current' => Number::cast($transceiver['portOpticalMonitoringInfoTxPower']),
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }

            if (isset($transceiver['portOpticalMonitoringInfoRxPower'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => "$tableOid.1.6.$ifIndex",
                    'sensor_index' => "portOpticalMonitoringInfoRxPower.$ifIndex",
                    'sensor_type' => 'edgecos',
                    'sensor_descr' => "$ifName Transceiver Receive Power",
                    'sensor_limit_low' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoRxPowerLowAlarm'] ?? null),
                    'sensor_limit_low_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoRxPowerLowWarn'] ?? null),
                    'sensor_limit_warn' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoRxPowerHighWarn'] ?? null),
                    'sensor_limit' => $limit($thresholds[$ifIndex]['portTransceiverThresholdInfoRxPowerHighAlarm'] ?? null),
                    'sensor_current' => Number::cast($transceiver['portOpticalMonitoringInfoRxPower']),
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }
        }

        return $sensors;
    }

    /**
     * Only walk the tables of the MIB of this model
     *
     * @param  array<string, array{data?: list<array<string, mixed>>}>  $yaml
     */
    protected function walkSensorYaml(array $yaml): YamlSnmpData
    {
        $mib = $this->findMib();

        foreach ($yaml as $class => $section) {
            $yaml[$class]['data'] = array_values(array_filter(
                $section['data'] ?? [],
                fn (array $item): bool => Str::before((string) ($item['table'] ?? $item['oid'] ?? $item['value'] ?? ''), '::') === $mib,
            ));
        }

        return parent::walkSensorYaml($yaml);
    }

    /**
     * Find the MIB based on sysObjectID
     *
     * @return string
     */
    protected function findMib(): ?string
    {
        $table = [
            '.1.3.6.1.4.1.259.6.' => 'ES3528MO-MIB',
            '.1.3.6.1.4.1.259.10.1.22.' => 'ES3528MV2-MIB',
            '.1.3.6.1.4.1.259.10.1.24.' => 'ECS4510-MIB',
            '.1.3.6.1.4.1.259.10.1.39.' => 'ECS4110-MIB',
            '.1.3.6.1.4.1.259.10.1.42.' => 'ECS4210-MIB',
            '.1.3.6.1.4.1.259.10.1.27.' => 'ECS3510-MIB',
            '.1.3.6.1.4.1.259.10.1.45.' => 'ECS4120-MIB',
            '.1.3.6.1.4.1.259.10.1.55.' => 'ECS4150-MIB',
            '.1.3.6.1.4.1.259.10.1.51.' => 'ECS5520-MIB',
            '.1.3.6.1.4.1.259.10.1.58.' => 'ECS4650-MIB',
            '.1.3.6.1.4.1.259.8.1.11' => 'ES3510MA-MIB',
            '.1.3.6.1.4.1.259.10.1.43.' => 'ECS2100-MIB',
            '.1.3.6.1.4.1.259.10.1.46.' => 'ECS4100-52T-MIB',
            '.1.3.6.1.4.1.259.10.1.5' => 'ECS4610-24F-MIB',
        ];

        foreach ($table as $prefix => $mib) {
            if (Str::startsWith($this->getDevice()->sysObjectID, $prefix)) {
                return $mib;
            }
        }

        return null;
    }
}
