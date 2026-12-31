<?php

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\EntPhysical;
use App\Models\Ipv6Address;
use App\Models\Sensor;
use App\Models\StateTranslation;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Interfaces\Discovery\Ipv6AddressDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use LibreNMS\OS\Traits\EntityMib;
use LibreNMS\Util\IPv6;
use LibreNMS\Util\Number;
use LibreNMS\Util\UserFuncHelper;
use SnmpQuery;

class EltexMes24xx extends OS implements Ipv6AddressDiscovery, TransceiverDiscovery
{
    use EntityMib {
        EntityMib::discoverEntityPhysical as discoverBaseEntityPhysical;
    }

    protected function useEntLogicalIndexAsIfIndex(): bool
    {
        return true;
    }

    public function discoverEntityPhysical(): Collection
    {
        $inventory = $this->discoverBaseEntityPhysical();

        // add SFPs
        $oidSfp = SnmpQuery::hideMib()->enumStrings()->cache()->walk('ELTEX-PHY-MIB::eltexPhyTransceiverInfoTable')->table(1);
        $ifIndexToEntIndexMap = array_flip($this->getIfIndexEntPhysicalMap());

        $moduleIndex = $inventory->where('entPhysicalClass', 'module')->value('entPhysicalIndex');
        foreach ($oidSfp as $ifIndex => $data) {
            $inventory->push(new EntPhysical([
                'entPhysicalIndex' => $ifIndexToEntIndexMap[$ifIndex] ?? 1000000 + $ifIndex,
                'entPhysicalSerialNum' => $data['eltexPhyTransceiverInfoSerialNumber'] ?? null,
                'entPhysicalModelName' => $data['eltexPhyTransceiverInfoPartNumber'] ?? null,
                'entPhysicalName' => $data['eltexPhyTransceiverInfoConnectorType'] ?? null,
                'entPhysicalDescr' => $data['eltexPhyTransceiverInfoType'] ?? null,
                'entPhysicalClass' => 'sfp-cage',
                'entPhysicalContainedIn' => $moduleIndex ?? 0,
                'entPhysicalMfgName' => $data['eltexPhyTransceiverInfoVendorName'] ?? null,
                'entPhysicalHardwareRev' => $data['eltexPhyTransceiverInfoVendorRevision'] ?? null,
                'entPhysicalIsFRU' => 'true',
                'entPhysicalParentRelPos' => $ifIndex,
                'ifIndex' => $ifIndex,
            ]));
        }

        return $inventory;
    }

    public function discoverTransceivers(): Collection
    {
        $ifIndexToEntIndexMap = array_flip($this->getIfIndexEntPhysicalMap());

        return SnmpQuery::hideMib()->enumStrings()->cache()->walk('ELTEX-PHY-MIB::eltexPhyTransceiverInfoTable')
            ->mapTable(function ($data, $ifIndex) use ($ifIndexToEntIndexMap): ?Transceiver {
                if (($data['eltexPhyTransceiverInfoType'] ?? 'unknown') === 'unknown') {
                    return null;
                }

                return new Transceiver([
                    'port_id' => PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                    'index' => $ifIndex,
                    'connector' => ! empty($data['eltexPhyTransceiverInfoConnectorType']) ? strtoupper((string) $data['eltexPhyTransceiverInfoConnectorType']) : null,
                    'distance' => $data['eltexPhyTransceiverInfoTransferDistance'] ?? null,
                    'model' => $data['eltexPhyTransceiverInfoPartNumber'] ?? null,
                    'revision' => $data['eltexPhyTransceiverInfoVendorRevision'] ?? null,
                    'serial' => $data['eltexPhyTransceiverInfoSerialNumber'] ?? null,
                    'vendor' => $data['eltexPhyTransceiverInfoVendorName'] ?? null,
                    'wavelength' => $data['eltexPhyTransceiverInfoWaveLength'] ?? null,
                    'entity_physical_index' => $ifIndexToEntIndexMap[$ifIndex] ?? null,
                ]);
            })->filter();
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('transceiver', SensorType::Current, SensorType::Dbm, SensorType::State, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverTransceiverSensors(): Collection
    {
        $sensors = new Collection;
        $ifIndexToEntIndexMap = array_flip($this->getIfIndexEntPhysicalMap());

        // thresholds have other units than the values: mV, uA and 0.1 uW
        $limit = fn (?string $value, int $divisor = 1): ?float => is_numeric($value) ? $value / $divisor : null;
        $dbmLimit = fn (?string $value): ?float => is_numeric($value) && $value > 0 ? round(UserFuncHelper::apply('uw_to_dbm', $value / 10), 2) : null;

        foreach (SnmpQuery::numericIndex()->walk('ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticTable')->throwIfConnectionError()->valuesByIndex() as $index => $data) {
            [$ifIndex, $type, $channel] = array_map(intval(...), explode('.', $index));
            if ($channel !== 1 || empty($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticUnits']) || ! isset($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticCurrentValue'])) {
                continue;
            }

            $ifName = PortCache::getNameFromIfIndex($ifIndex, $this->getDevice());
            $entPhysicalIndex = $ifIndexToEntIndexMap[$ifIndex] ?? null;

            if ($type === 1) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => ".1.3.6.1.4.1.35265.52.1.1.3.2.1.8.$ifIndex.1.1",
                    'sensor_index' => "SfpTemp$ifIndex",
                    'sensor_type' => 'eltex-mes24xx',
                    'sensor_descr' => "SfpTemp-$ifName",
                    'sensor_limit_low' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowAlarmThreshold'] ?? null),
                    'sensor_limit_low_warn' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowWarningThreshold'] ?? null),
                    'sensor_limit_warn' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighWarningThreshold'] ?? null),
                    'sensor_limit' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighAlarmThreshold'] ?? null),
                    'sensor_current' => Number::cast($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticCurrentValue']),
                    'entPhysicalIndex' => $entPhysicalIndex,
                    'entPhysicalIndex_measured' => 'port',
                    'group' => 'transceiver',
                ]));
            } elseif ($type === 2) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'voltage',
                    'sensor_oid' => ".1.3.6.1.4.1.35265.52.1.1.3.2.1.8.$ifIndex.2.1",
                    'sensor_index' => "SfpVolt$ifIndex",
                    'sensor_type' => 'eltex-mes24xx',
                    'sensor_descr' => "SfpVolt-$ifName",
                    'sensor_limit_low' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowAlarmThreshold'] ?? null, 1000),
                    'sensor_limit_low_warn' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowWarningThreshold'] ?? null, 1000),
                    'sensor_limit_warn' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighWarningThreshold'] ?? null, 1000),
                    'sensor_limit' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighAlarmThreshold'] ?? null, 1000),
                    'sensor_current' => Number::cast($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticCurrentValue']),
                    'entPhysicalIndex' => $entPhysicalIndex,
                    'entPhysicalIndex_measured' => 'port',
                    'group' => 'transceiver',
                ]));
            } elseif ($type === 3) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'current',
                    'sensor_oid' => ".1.3.6.1.4.1.35265.52.1.1.3.2.1.8.$ifIndex.3.1",
                    'sensor_index' => "SfpTxBias$ifIndex",
                    'sensor_type' => 'eltex-mes24xx',
                    'sensor_descr' => "SfpTxBias-$ifName",
                    'sensor_divisor' => 1000,
                    'sensor_limit_low' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowAlarmThreshold'] ?? null, 1000000),
                    'sensor_limit_low_warn' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowWarningThreshold'] ?? null, 1000000),
                    'sensor_limit_warn' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighWarningThreshold'] ?? null, 1000000),
                    'sensor_limit' => $limit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighAlarmThreshold'] ?? null, 1000000),
                    'sensor_current' => Number::cast($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticCurrentValue']) / 1000,
                    'entPhysicalIndex' => $entPhysicalIndex,
                    'entPhysicalIndex_measured' => 'port',
                    'group' => 'transceiver',
                ]));
            } elseif ($type === 4) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.35265.52.1.1.3.2.1.8.$ifIndex.4.1",
                    'sensor_index' => "SfpTxDbm$ifIndex",
                    'sensor_type' => 'eltex-mes24xx',
                    'sensor_descr' => "SfpTxDbm-$ifName",
                    'sensor_divisor' => 1000,
                    'sensor_limit_low' => $dbmLimit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowAlarmThreshold'] ?? null),
                    'sensor_limit_low_warn' => $dbmLimit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowWarningThreshold'] ?? null),
                    'sensor_limit_warn' => $dbmLimit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighWarningThreshold'] ?? null),
                    'sensor_limit' => $dbmLimit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighAlarmThreshold'] ?? null),
                    'sensor_current' => Number::cast($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticCurrentValue']) / 1000,
                    'entPhysicalIndex' => $entPhysicalIndex,
                    'entPhysicalIndex_measured' => 'port',
                    'group' => 'transceiver',
                ]));
            } elseif ($type === 5) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.35265.52.1.1.3.2.1.8.$ifIndex.5.1",
                    'sensor_index' => "SfpRxDbm$ifIndex",
                    'sensor_type' => 'eltex-mes24xx',
                    'sensor_descr' => "SfpRxDbm-$ifName",
                    'sensor_divisor' => 1000,
                    'sensor_limit_low' => $dbmLimit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowAlarmThreshold'] ?? null),
                    'sensor_limit_low_warn' => $dbmLimit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticLowWarningThreshold'] ?? null),
                    'sensor_limit_warn' => $dbmLimit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighWarningThreshold'] ?? null),
                    'sensor_limit' => $dbmLimit($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticHighAlarmThreshold'] ?? null),
                    'sensor_current' => Number::cast($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticCurrentValue']) / 1000,
                    'entPhysicalIndex' => $entPhysicalIndex,
                    'entPhysicalIndex_measured' => 'port',
                    'group' => 'transceiver',
                ]));
            } elseif ($type === 6) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'state',
                    'sensor_oid' => ".1.3.6.1.4.1.35265.52.1.1.3.2.1.8.$ifIndex.6.1",
                    'sensor_index' => "SfpLoss$ifIndex",
                    'sensor_type' => 'eltex-mes24xx',
                    'sensor_descr' => "SfpLoss-$ifName",
                    'sensor_limit' => 1,
                    'sensor_current' => Number::cast($data['ELTEX-PHY-MIB::eltexPhyTransceiverDiagnosticCurrentValue']),
                    'entPhysicalIndex' => $entPhysicalIndex,
                    'entPhysicalIndex_measured' => 'port',
                    'group' => 'transceiver',
                ])->withStates([
                    StateTranslation::define('false', 0, Severity::Ok),
                    StateTranslation::define('true', 1, Severity::Error),
                ]));
            }
        }

        return $sensors;
    }

    public function discoverIpv6Addresses(): Collection
    {
        $ips = SnmpQuery::allowUnordered()->enumStrings()->walk('IP-MIB::ipAddressPrefixTable')->throwIfConnectionError()
            ->mapTable(function ($data, $ifIndex, $addrType, $address, $prefixLen) {
                if ($addrType == 'ipv6') {
                    try {
                        $ip = IPv6::fromHexString($address);

                        return new Ipv6Address([
                            'ipv6_address' => $ip->uncompressed(),
                            'ipv6_compressed' => $ip->compressed(),
                            'ipv6_prefixlen' => $prefixLen ?? '',
                            'ipv6_origin' => $data['IP-MIB::ipAddressPrefixOrigin'] ?? 'unknown',
                            'port_id' => PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                            'context_name' => '',
                        ]);
                    } catch (InvalidIpException $e) {
                        Log::error('Failed to parse IP: ' . $e->getMessage());

                        return null;
                    }
                }
            })->filter();

        return $ips->isNotEmpty() ? $ips : parent::discoverIpv6Addresses();
    }
}
