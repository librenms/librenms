<?php

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class FsCentec extends OS implements TransceiverDiscovery
{
    public function discoverTransceivers(): Collection
    {
        return SnmpQuery::cache()->walk('FS-SWITCH-V2-MIB::transbasicinformationTable')->mapTable(function ($data, $ifIndex): ?Transceiver {
            if ($data['FS-SWITCH-V2-MIB::transceiveStatus'] == 'inactive') {
                return null;
            }

            $distance = null;
            $cable = null;
            if (isset($data['FS-SWITCH-V2-MIB::link9SinglemodeLengthKm']) && $data['FS-SWITCH-V2-MIB::link9SinglemodeLengthKm'] != 0) {
                $distance = $data['FS-SWITCH-V2-MIB::link9SinglemodeLengthKm'] * 1000;
                $cable = 'SM';
            } elseif (isset($data['FS-SWITCH-V2-MIB::link9SinglemodeLengthM']) && $data['FS-SWITCH-V2-MIB::link9SinglemodeLengthM'] != 0) {
                $distance = $data['FS-SWITCH-V2-MIB::link9SinglemodeLengthM'];
                $cable = 'SM';
            } elseif (isset($data['FS-SWITCH-V2-MIB::link50MultimodeLength']) && $data['FS-SWITCH-V2-MIB::link50MultimodeLength'] != 0) {
                $distance = $data['FS-SWITCH-V2-MIB::link50MultimodeLength'];
                $cable = 'MM';
            } elseif (isset($data['FS-SWITCH-V2-MIB::link62MultimodeLength']) && $data['FS-SWITCH-V2-MIB::link62MultimodeLength'] != 0) {
                $distance = $data['FS-SWITCH-V2-MIB::link62MultimodeLength'];
                $cable = 'MM';
            } elseif (isset($data['FS-SWITCH-V2-MIB::linkCopperLength']) && $data['FS-SWITCH-V2-MIB::linkCopperLength'] != 0) {
                $distance = $data['FS-SWITCH-V2-MIB::linkCopperLength'];
                $cable = 'Copper';
            }

            return new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                'index' => $ifIndex,
                'vendor' => $data['FS-SWITCH-V2-MIB::transceiveVender'] ?? null,
                'type' => $data['FS-SWITCH-V2-MIB::transceiveType'] ?? null,
                'model' => $data['FS-SWITCH-V2-MIB::transceivePartNumber'] ?? null,
                'serial' => $data['FS-SWITCH-V2-MIB::transceiveSerialNumber'] ?? null,
                'cable' => $cable,
                'distance' => $distance,
                'wavelength' => $data['FS-SWITCH-V2-MIB::transceiveWaveLength'] ?? null,
                'entity_physical_index' => $ifIndex,
            ]);
        })->filter();
    }

    /**
     * In PHP because a value holds all lanes of the transceiver, separated by commas.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('transceiver-lanes', SensorType::Current, SensorType::Dbm)]
    protected function discoverTransceiverLaneSensors(): Collection
    {
        $sensors = new Collection;
        $ifNames = SnmpQuery::cache()->walk('IF-MIB::ifName')->pluck();
        $limit = fn (?string $value, int $divisor = 1): int|float|null => is_numeric($value) ? $value / $divisor : null;

        foreach (SnmpQuery::walk([
            'FS-SWITCH-V2-MIB::transBiasinformationTable',
            'FS-SWITCH-V2-MIB::transTransmitPowerTable',
            'FS-SWITCH-V2-MIB::transReceivePowerTable',
        ])->throwIfConnectionError()->valuesByIndex() as $ifIndex => $transceiver) {
            $ifName = $ifNames[$ifIndex] ?? $ifIndex;

            $bias = $transceiver['FS-SWITCH-V2-MIB::biasCurrent'] ?? '';
            if (! in_array($bias, ['', '0', '0.00'], true)) {
                foreach (explode(',', $bias) as $lane => $value) {
                    $sensors->push(new Sensor([
                        'sensor_class' => 'current',
                        'sensor_oid' => ".1.3.6.1.4.1.52642.1.37.1.10.4.1.5.$ifIndex",
                        'sensor_index' => "$ifIndex.$lane",
                        'sensor_type' => 'fs-centec',
                        'sensor_descr' => "$ifName:$lane xcvr bias",
                        'sensor_divisor' => 1000,
                        'sensor_limit_low' => $limit($transceiver['FS-SWITCH-V2-MIB::biasLowAlarmThreshold'] ?? null, 1000),
                        'sensor_limit_low_warn' => $limit($transceiver['FS-SWITCH-V2-MIB::biasLowWarnThreshold'] ?? null, 1000),
                        'sensor_limit_warn' => $limit($transceiver['FS-SWITCH-V2-MIB::biasHighWarnThreshold'] ?? null, 1000),
                        'sensor_limit' => $limit($transceiver['FS-SWITCH-V2-MIB::biasHighAlarmThreshold'] ?? null, 1000),
                        'sensor_current' => Number::cast($value) / 1000,
                        'entPhysicalIndex' => $ifIndex,
                        'entPhysicalIndex_measured' => 'ports',
                        'user_func' => 'fsParseChannelValue',
                        'group' => 'transceiver',
                    ]));
                }
            }

            $rxPower = $transceiver['FS-SWITCH-V2-MIB::receivepowerCurrent'] ?? '';
            if (! in_array($rxPower, ['', '0', '0.00'], true)) {
                foreach (explode(',', $rxPower) as $lane => $value) {
                    $sensors->push(new Sensor([
                        'sensor_class' => 'dbm',
                        'sensor_oid' => ".1.3.6.1.4.1.52642.1.37.1.10.6.1.5.$ifIndex",
                        'sensor_index' => "rx-$ifIndex.$lane",
                        'sensor_type' => 'fs-centec',
                        'sensor_descr' => "$ifName:$lane xcvr RX power",
                        'sensor_limit_low' => $limit($transceiver['FS-SWITCH-V2-MIB::receivepowerLowAlarmThreshold'] ?? null),
                        'sensor_limit_low_warn' => $limit($transceiver['FS-SWITCH-V2-MIB::receivepowerLowWarnThreshold'] ?? null),
                        'sensor_limit_warn' => $limit($transceiver['FS-SWITCH-V2-MIB::receivepowerHighWarnThreshold'] ?? null),
                        'sensor_limit' => $limit($transceiver['FS-SWITCH-V2-MIB::receivepowerHighAlarmThreshold'] ?? null),
                        'sensor_current' => Number::cast($value),
                        'entPhysicalIndex' => $ifIndex,
                        'entPhysicalIndex_measured' => 'ports',
                        'user_func' => 'fsParseChannelValue',
                        'group' => 'transceiver',
                    ]));
                }
            }

            $txPower = $transceiver['FS-SWITCH-V2-MIB::transpowerCurrent'] ?? '';
            if (! in_array($txPower, ['', '0', '0.00'], true)) {
                foreach (explode(',', $txPower) as $lane => $value) {
                    $sensors->push(new Sensor([
                        'sensor_class' => 'dbm',
                        'sensor_oid' => ".1.3.6.1.4.1.52642.1.37.1.10.5.1.5.$ifIndex",
                        'sensor_index' => "tx-$ifIndex.$lane",
                        'sensor_type' => 'fs-centec',
                        'sensor_descr' => "$ifName:$lane xcvr TX power",
                        'sensor_limit_low' => $limit($transceiver['FS-SWITCH-V2-MIB::transpowerLowAlarmThreshold'] ?? null),
                        'sensor_limit_low_warn' => $limit($transceiver['FS-SWITCH-V2-MIB::transpowerLowWarnThreshold'] ?? null),
                        'sensor_limit_warn' => $limit($transceiver['FS-SWITCH-V2-MIB::transpowerHighWarnThreshold'] ?? null),
                        'sensor_limit' => $limit($transceiver['FS-SWITCH-V2-MIB::transpowerHighAlarmThreshold'] ?? null),
                        'sensor_current' => Number::cast($value),
                        'entPhysicalIndex' => $ifIndex,
                        'entPhysicalIndex_measured' => 'ports',
                        'user_func' => 'fsParseChannelValue',
                        'group' => 'transceiver',
                    ]));
                }
            }
        }

        return $sensors;
    }
}
