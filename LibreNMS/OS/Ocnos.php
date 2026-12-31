<?php

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\EntPhysical;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\EntityPhysicalDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Ocnos extends OS implements EntityPhysicalDiscovery, TransceiverDiscovery
{
    private ?bool $portBreakoutEnabled = null;

    /**
     * Limits that are unavailable (-100001) or not applicable (-100002) are not limits
     */
    public function discoverSensors(array $types): Collection
    {
        return parent::discoverSensors($types)->each(function (Sensor $sensor): void {
            foreach (Sensor::LIMITS as $limit) {
                if ($sensor->$limit < -100) {
                    $sensor->$limit = null;
                }
            }
        });
    }

    public function discoverEntityPhysical(): Collection
    {
        $inventory = new Collection;

        $stacks = SnmpQuery::walk('IPI-CMM-CHASSIS-MIB::cmmStackUnitTable')->table(1);
        SnmpQuery::walk('IPI-CMM-CHASSIS-MIB::cmmSysSwModuleTable')->table(1, $stacks); // software version
        foreach ($stacks as $cmmStackUnitIndex => $stack) {
            $inventory->push(new EntPhysical([
                'entPhysicalIndex' => $cmmStackUnitIndex,
                'entPhysicalDescr' => $this->describeChassis($stack),
                'entPhysicalClass' => 'chassis',
                'entPhysicalName' => $stack['IPI-CMM-CHASSIS-MIB::cmmStackUnitModelName'] ?? null,
                'entPhysicalModelName' => $stack['IPI-CMM-CHASSIS-MIB::cmmStackUnitPartNum'] ?? null,
                'entPhysicalSerialNum' => $stack['IPI-CMM-CHASSIS-MIB::cmmStackUnitSerialNumber'] ?? null,
                'entPhysicalContainedIn' => 0,
                'entPhysicalMfgName' => $stack['IPI-CMM-CHASSIS-MIB::cmmStackMfgName'] ?? null,
                'entPhysicalParentRelPos' => $cmmStackUnitIndex,
                'entPhysicalHardwareRev' => $stack['IPI-CMM-CHASSIS-MIB::cmmStackUnitSwitchChipRev'] ?? null,
                'entPhysicalSoftwareRev' => $stack['IPI-CMM-CHASSIS-MIB::cmmSysSwRuntimeImgVersion'] ?? null,
                'entPhysicalFirmwareRev' => $stack['IPI-CMM-CHASSIS-MIB::cmmStackOnieVersion'] ?? null,
                'entPhysicalIsFRU' => 'false',
            ]));
        }

        $psus = SnmpQuery::enumStrings()->walk('IPI-CMM-CHASSIS-MIB::cmmPsuFruTable')->table(2);
        foreach ($psus as $cmmStackUnitIndex => $chassisPsu) {
            foreach ($chassisPsu as $cmmSysPSUIndex => $psu) {
                $inventory->push(new EntPhysical([
                    'entPhysicalIndex' => $cmmStackUnitIndex * 1000 + $cmmSysPSUIndex,
                    'entPhysicalDescr' => (isset($psu['IPI-CMM-CHASSIS-MIB::cmmPsuType']) && $psu['IPI-CMM-CHASSIS-MIB::cmmPsuType'] != 'not-applicable') ? $psu['IPI-CMM-CHASSIS-MIB::cmmPsuType'] : null,
                    'entPhysicalClass' => 'powerSupply',
                    'entPhysicalName' => $psu['IPI-CMM-CHASSIS-MIB::cmmSysPowerSupplyType'] ?? null,
                    'entPhysicalModelName' => $psu['IPI-CMM-CHASSIS-MIB::cmmPsuPartNum'] ?? null,
                    'entPhysicalSerialNum' => $psu['IPI-CMM-CHASSIS-MIB::cmmPsuSerialNumber'] ?? null,
                    'entPhysicalContainedIn' => $cmmStackUnitIndex,
                    'entPhysicalMfgName' => $psu['IPI-CMM-CHASSIS-MIB::cmmPsuManufactureId'] ?? null,
                    'entPhysicalParentRelPos' => $cmmSysPSUIndex,
                    'entPhysicalHardwareRev' => $psu['IPI-CMM-CHASSIS-MIB::cmmPsuPartNumRev'] ?? null,
                    'entPhysicalIsFRU' => 'true',
                ]));
            }
        }

        $fans = SnmpQuery::enumStrings()->walk('IPI-CMM-CHASSIS-MIB::cmmFanFruTable')->table(3);
        foreach ($fans as $cmmStackUnitIndex => $chassisFans) {
            foreach ($chassisFans as $cmmFanTrayNumber => $fan) {
                $inventory->push(new EntPhysical([
                    'entPhysicalIndex' => $cmmStackUnitIndex * 1000 + 100 + $cmmFanTrayNumber,
                    'entPhysicalDescr' => isset($psu['IPI-CMM-CHASSIS-MIB::cmmFanNumOfFanPerTray']) ? "Fan Tray with {$psu['IPI-CMM-CHASSIS-MIB::cmmFanNumOfFanPerTray']} Fan(s)" : null,
                    'entPhysicalClass' => 'fan',
                    'entPhysicalName' => $psu['IPI-CMM-CHASSIS-MIB::cmmFanType'] ?? null,
                    'entPhysicalModelName' => $psu['IPI-CMM-CHASSIS-MIB::cmmFanPartNum'] ?? null,
                    'entPhysicalSerialNum' => $psu['IPI-CMM-CHASSIS-MIB::cmmFanSerialNumber'] ?? null,
                    'entPhysicalContainedIn' => $cmmStackUnitIndex,
                    'entPhysicalMfgName' => $psu['IPI-CMM-CHASSIS-MIB::cmmFanManufactureId'] ?? null,
                    'entPhysicalParentRelPos' => $cmmFanTrayNumber,
                    'entPhysicalHardwareRev' => $psu['IPI-CMM-CHASSIS-MIB::cmmFanPartNumRev'] ?? null,
                    'entPhysicalIsFRU' => 'true',
                ]));
            }
        }

        $transceivers = SnmpQuery::enumStrings()->walk('IPI-CMM-CHASSIS-MIB::cmmTransEEPROMTable')->table(2);

        // load port name to port_id map
        if (! empty($transceivers)) {
            $ifNameToIndex = array_flip(SnmpQuery::cache()->walk('IF-MIB::ifName')->pluck());
        }

        foreach ($transceivers as $cmmStackUnitIndex => $chassisTransceivers) {
            foreach ($chassisTransceivers as $cmmTransIndex => $transceiver) {
                $ifName = $this->guessIfName($cmmTransIndex, $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransType'] ?? 'missing', $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransEEPROMEntry.60'] ?? '');

                $inventory->push(new EntPhysical([
                    'entPhysicalIndex' => $cmmStackUnitIndex * 10000 + $cmmTransIndex,
                    'entPhysicalDescr' => $this->describeTransceiver($transceiver),
                    'entPhysicalClass' => 'module',
                    'entPhysicalName' => $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransVendorPartNumber'] ?? null,
                    'entPhysicalModelName' => $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransVendorPartNumber'] ?? null,
                    'entPhysicalSerialNum' => $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransVendorSerialNumber'] ?? null,
                    'entPhysicalContainedIn' => $cmmStackUnitIndex,
                    'entPhysicalMfgName' => $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransVendorName'] ?? null,
                    'entPhysicalParentRelPos' => $cmmTransIndex,
                    'entPhysicalHardwareRev' => $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransVendorRevision'] ?? null,
                    'entPhysicalIsFRU' => 'true',
                    'ifIndex' => $ifNameToIndex[$ifName] ?? null,
                ]));
            }
        }

        return $inventory;
    }

    /**
     * @param  array<string, mixed>  $stack
     */
    private function describeChassis(array $stack): string
    {
        $description = $stack['IPI-CMM-CHASSIS-MIB::cmmStackUnitModelName'] ?? '';

        $items = [
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNum100GigEtherPorts' => '100G',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNum50GigEtherPorts' => '50G',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNum40GigEtherPorts' => '40G',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNum25GigEtherPorts' => '25G',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNum10GigEtherPorts' => '10G',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNumGigEtherPorts' => '1G',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNumFastEtherPorts' => '100M',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNumPluggableModules' => 'Pluggable',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNumPowerSupplies' => 'PSU',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNumFanControllers' => 'FCU',
            'IPI-CMM-CHASSIS-MIB::cmmStackUnitNumFanTrays' => 'Fans',
        ];

        foreach ($items as $oid => $label) {
            $value = $stack[$oid] ?? -100001;
            if ($value > 0) {
                $description .= " $stack[$oid]x$label";
            }
        }

        return $description;
    }

    /**
     * @param  array<string, mixed>  $transceiver
     */
    private function describeTransceiver(array $transceiver): string
    {
        $description = $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransType'] ?? '';

        if (isset($transceiver['IPI-CMM-CHASSIS-MIB::cmmTransExtEthCompliance']) && $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransExtEthCompliance'] != 'unavailable') {
            $description .= ' ' . str_replace('eec-', '', $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransExtEthCompliance']);
        } elseif (isset($transceiver['IPI-CMM-CHASSIS-MIB::cmmTransEthCompliance']) && $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransEthCompliance'] != 'unavailable') {
            $description .= ' ' . str_replace('ec-', '', $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransEthCompliance']);
        }

        if (isset($transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthKmtrs']) && $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthKmtrs'] > 0) {
            $description .= ' ' . $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthKmtrs'] . 'km';
        } elseif (isset($transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthMtrs']) && $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthMtrs'] > 0) {
            $description .= ' ' . $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthMtrs'] . 'm';
        } elseif (isset($transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM4']) && $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM4'] > 0) {
            $description .= ' ' . $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM4'] . 'm';
        } elseif (isset($transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM3']) && $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM3'] > 0) {
            $description .= ' ' . $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM3'] . 'm';
        } elseif (isset($transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM2']) && $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM2'] > 0) {
            $description .= ' ' . $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM2'] . 'm';
        } elseif (isset($transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM1']) && $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM1'] > 0) {
            $description .= ' ' . $transceiver['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM1'] . 'm';
        }

        return $description;
    }

    private function guessIfName($cmmTransIndex, $cmmTransType, $cmmTransInterfaceIdentifier = ''): ?string
    {
        // IP Infusion has no reliable way of mapping a transceiver to a port it varies by hardware

        $prefix = match ($cmmTransType) {
            'sfp' => 'xe',
            'qsfp' => 'ce',
            default => 'ge',
        };

        if (! empty($cmmTransInterfaceIdentifier)) {
            return Str::startsWith($cmmTransInterfaceIdentifier, 'cd') ? $cmmTransInterfaceIdentifier . '/1' : $cmmTransInterfaceIdentifier;
        }

        return match ($this->getDevice()->hardware) {
            'Ufi Space S9600-32X-B' => $prefix . ($this->portBreakoutEnabled() ? ($cmmTransType == 'qsfp' ? $cmmTransIndex - 5 : $cmmTransIndex - 2) : $cmmTransIndex - 1),
            'Ufi Space S9600-32X-R' => $prefix . ($this->portBreakoutEnabled() ? ($cmmTransType == 'qsfp' ? $cmmTransIndex - 5 : $cmmTransIndex - 2) : $cmmTransIndex - 1),
            'Ufi Space S9510-28DC-B' => $prefix . ($cmmTransIndex - 1),
            'Ufi Space S9610-36D-R' => 'cd' . ($this->portBreakoutEnabled() ? ($cmmTransType == 'qsfp' ? $cmmTransIndex - 3 : $cmmTransIndex - 1) : $cmmTransIndex - 1) . '/1',
            'Ufi Space S9502-12SM-8' => $prefix . ($cmmTransIndex - 1),
            'Ufi Space S9500-30XS-P' => $prefix . ($cmmTransType == 'qsfp' ? $cmmTransIndex - 29 : $cmmTransIndex - 1),
            'Ufi Space S9600-72XC-R' => $prefix . ($this->portBreakoutEnabled() ? ($cmmTransType == 'qsfp' ? $cmmTransIndex - 3 : $cmmTransIndex - 1) : $cmmTransIndex - 1),
            'Edgecore 7316-26XB-O-48V-F' => $prefix . ($cmmTransType == 'qsfp' ? $cmmTransIndex - 1 : $cmmTransIndex - 3),
            'Edgecore 5912-54X-O-AC-F' => $prefix . $cmmTransIndex,
            'Edgecore 7712-32X-O-AC-F' => $prefix . $cmmTransIndex . '/1',
            default => null, // no port map, so we can't guess
        };
    }

    public function discoverTransceivers(): Collection
    {
        return SnmpQuery::enumStrings()->walk('IPI-CMM-CHASSIS-MIB::cmmTransEEPROMTable')->mapTable(function ($data, $cmmStackUnitIndex, $cmmTransIndex): Transceiver {
            $distance = 0;
            if (! empty($data['IPI-CMM-CHASSIS-MIB::cmmTransLengthMtrs']) && $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthMtrs'] !== '-100002') {
                $distance = (int) $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthMtrs'];
            } elseif (! empty($data['IPI-CMM-CHASSIS-MIB::cmmTransLengthKmtrs']) && $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthKmtrs'] !== '-100002') {
                $distance = $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthKmtrs'] * 1000;
            } elseif (! empty($data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM4']) && $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM4'] !== '-100002') {
                $distance = (int) $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM4'];
            } elseif (! empty($data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM3']) && $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM3'] !== '-100002') {
                $distance = (int) $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM3'];
            } elseif (! empty($data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM2']) && $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM2'] !== '-100002') {
                $distance = (int) $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM2'];
            } elseif (! empty($data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM1']) && $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM1'] !== '-100002') {
                $distance = (int) $data['IPI-CMM-CHASSIS-MIB::cmmTransLengthOM1'];
            }

            $connector = match ($data['IPI-CMM-CHASSIS-MIB::cmmTransconnectortype'] ?? null) {
                'bayonet-or-threaded-neill-concelman' => 'ST',
                'copper-pigtail' => 'DAC',
                'fiber-jack' => 'FJ',
                'fibrechannel-style1-copperconnector', 'fibrechannel-style2-copperconnector', 'fibrechannel-coaxheaders' => 'FC',
                'hssdcii' => 'HSSDC',
                'lucent-connector' => 'LC',
                'mechanical-transfer-registeredjack' => 'MTRJ',
                'multifiber-paralleloptic-1x12' => 'MPO-12',
                'multifiber-paralleloptic-1x16' => 'MPO-16',
                'multiple-optical' => 'MPO',
                'mxc2-x16' => 'MXC2-X16',
                'no-separable-connector' => 'None',
                'optical-pigtail' => 'AOC',
                'rj45' => 'RJ45',
                'sg' => 'SG',
                'subscriber-connector' => 'SC',
                default => 'unknown',
            };

            $cmmTransType = $data['IPI-CMM-CHASSIS-MIB::cmmTransType'] ?? 'missing';
            $cmmTransInterfaceIdentifier = $data['IPI-CMM-CHASSIS-MIB::cmmTransEEPROMEntry.60'] ?? '';

            return new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfName($this->guessIfName($cmmTransIndex, $cmmTransType, $cmmTransInterfaceIdentifier), $this->getDevice()),
                'index' => "$cmmStackUnitIndex.$cmmTransIndex",
                'type' => $cmmTransType,
                'vendor' => $data['IPI-CMM-CHASSIS-MIB::cmmTransVendorName'] ?? 'missing',
                'oui' => $data['IPI-CMM-CHASSIS-MIB::cmmTransVendorOUI'] ?? 'missing',
                'model' => $data['IPI-CMM-CHASSIS-MIB::cmmTransVendorPartNumber'] ?? 'missing',
                'revision' => $data['IPI-CMM-CHASSIS-MIB::cmmTransVendorRevision'] ?? 'missing',
                'serial' => $data['IPI-CMM-CHASSIS-MIB::cmmTransVendorSerialNumber'] ?? 'missing',
                'date' => $data['IPI-CMM-CHASSIS-MIB::cmmTransDateCode'] ?? null,
                'ddm' => isset($data['IPI-CMM-CHASSIS-MIB::cmmTransDDMSupport']) && $data['IPI-CMM-CHASSIS-MIB::cmmTransDDMSupport'] == 'yes',
                'encoding' => $data['IPI-CMM-CHASSIS-MIB::cmmTransEncoding'] ?? 'missing',
                'distance' => $distance,
                'wavelength' => isset($data['IPI-CMM-CHASSIS-MIB::cmmTransWavelength']) && $data['IPI-CMM-CHASSIS-MIB::cmmTransWavelength'] !== '-100002' ? $data['IPI-CMM-CHASSIS-MIB::cmmTransWavelength'] : null,
                'connector' => $connector,
                'channels' => $data['IPI-CMM-CHASSIS-MIB::cmmTransNoOfChannels'] ?? 0,
                'entity_physical_index' => $cmmStackUnitIndex * 10000 + $cmmTransIndex,
            ]);
        });
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('transceivers', SensorType::Current, SensorType::Dbm, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverTransceiverSensors(): Collection
    {
        $sensors = new Collection;
        $ddm = SnmpQuery::enumStrings()->walk('IPI-CMM-CHASSIS-MIB::cmmTransDDMTable')->throwIfConnectionError()->table(3);
        if (empty($ddm)) {
            return $sensors;
        }

        $eeprom = SnmpQuery::enumStrings()->walk([
            'IPI-CMM-CHASSIS-MIB::cmmTransType',
            'IPI-CMM-CHASSIS-MIB::cmmTransEEPROMEntry.60',
        ])->table(2);

        foreach ($ddm as $cmmStackUnitIndex => $transceivers) {
            foreach ($transceivers as $cmmTransIndex => $channels) {
                $ifName = $this->guessIfName(
                    $cmmTransIndex,
                    $eeprom[$cmmStackUnitIndex][$cmmTransIndex]['IPI-CMM-CHASSIS-MIB::cmmTransType'] ?? 'unknown',
                    $eeprom[$cmmStackUnitIndex][$cmmTransIndex]['IPI-CMM-CHASSIS-MIB::cmmTransEEPROMEntry.60'] ?? '',
                );

                // temperature and voltage are the same for all channels, use the first channel that has them
                $first = array_find_key($channels, fn (array $channel): bool => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransTemperature'] ?? null, 100) !== null);
                if ($first !== null) {
                    $sensors->push(new Sensor([
                        'sensor_class' => SensorType::Temperature->value,
                        'sensor_oid' => ".1.3.6.1.4.1.36673.100.1.2.3.1.2.$cmmStackUnitIndex.$cmmTransIndex.$first",
                        'sensor_index' => "$cmmStackUnitIndex.$cmmTransIndex",
                        'sensor_type' => 'transceiver',
                        'sensor_descr' => "$ifName xcvr temperature",
                        'sensor_divisor' => 100,
                        'sensor_current' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransTemperature'] ?? null, 100),
                        'sensor_limit_low' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransTempAlertThresholdMin'] ?? null, 100),
                        'sensor_limit_low_warn' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransTempCriticalThresholdMin'] ?? null, 100),
                        'sensor_limit_warn' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransTempCriticalThresholdMax'] ?? null, 100),
                        'sensor_limit' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransTempAlertThresholdMax'] ?? null, 100),
                        'entPhysicalIndex' => $cmmStackUnitIndex * 10000 + $cmmTransIndex,
                        'entPhysicalIndex_measured' => 'port',
                        'group' => 'transceiver',
                    ]));
                }

                $first = array_find_key($channels, fn (array $channel): bool => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransVoltage'] ?? null, 1000) !== null);
                if ($first !== null) {
                    $sensors->push(new Sensor([
                        'sensor_class' => SensorType::Voltage->value,
                        'sensor_oid' => ".1.3.6.1.4.1.36673.100.1.2.3.1.7.$cmmStackUnitIndex.$cmmTransIndex.$first",
                        'sensor_index' => "$cmmStackUnitIndex.$cmmTransIndex",
                        'sensor_type' => 'ocnos',
                        'sensor_descr' => "$ifName xcvr voltage",
                        'sensor_divisor' => 1000,
                        'sensor_current' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransVoltage'] ?? null, 1000),
                        'sensor_limit_low' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransVoltAlertThresholdMin'] ?? null, 1000),
                        'sensor_limit_low_warn' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransVoltCriticalThresholdMin'] ?? null, 1000),
                        'sensor_limit_warn' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransVoltCriticalThresholdMax'] ?? null, 1000),
                        'sensor_limit' => $this->ddmValue($channels[$first]['IPI-CMM-CHASSIS-MIB::cmmTransVoltAlertThresholdMax'] ?? null, 1000),
                        'entPhysicalIndex' => $cmmStackUnitIndex * 10000 + $cmmTransIndex,
                        'entPhysicalIndex_measured' => 'port',
                        'group' => 'transceiver',
                    ]));
                }

                foreach ($channels as $cmmTransChannelIndex => $channel) {
                    $name = count($channels) > 1 ? "$ifName Channel $cmmTransChannelIndex" : $ifName;

                    if ($this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransLaserBiasCurrent'] ?? null, 1000000) !== null) {
                        $sensors->push(new Sensor([
                            'sensor_class' => SensorType::Current->value,
                            'sensor_oid' => ".1.3.6.1.4.1.36673.100.1.2.3.1.12.$cmmStackUnitIndex.$cmmTransIndex.$cmmTransChannelIndex",
                            'sensor_index' => "$cmmStackUnitIndex.$cmmTransIndex.$cmmTransChannelIndex",
                            'sensor_type' => 'ocnos',
                            'sensor_descr' => "$name xcvr bias",
                            'sensor_divisor' => 1000000,
                            'sensor_current' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransLaserBiasCurrent'] ?? null, 1000000),
                            'sensor_limit_low' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransLaserBiasCurrAlertThresholdMin'] ?? null, 1000000),
                            'sensor_limit_low_warn' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransLaserBiasCurrCriticalThresholdMin'] ?? null, 1000000),
                            'sensor_limit_warn' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransLaserBiasCurrCriticalThresholdMax'] ?? null, 1000000),
                            'sensor_limit' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransLaserBiasCurrAlertThresholdMax'] ?? null, 1000000),
                            'entPhysicalIndex' => $cmmStackUnitIndex * 10000 + $cmmTransIndex,
                            'entPhysicalIndex_measured' => 'port',
                            'group' => 'transceiver',
                        ]));
                    }

                    if (($channel['IPI-CMM-CHASSIS-MIB::cmmTransTxPowerSupported'] ?? null) == 'supported') {
                        $sensors->push(new Sensor([
                            'sensor_class' => SensorType::Dbm->value,
                            'sensor_oid' => ".1.3.6.1.4.1.36673.100.1.2.3.1.17.$cmmStackUnitIndex.$cmmTransIndex.$cmmTransChannelIndex",
                            'sensor_index' => "tx-$cmmStackUnitIndex.$cmmTransIndex.$cmmTransChannelIndex",
                            'sensor_type' => 'ocnos',
                            'sensor_descr' => "$name xcvr TX power",
                            'sensor_divisor' => 1000,
                            'sensor_current' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransTxPower'] ?? null, 1000),
                            'sensor_limit_low' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransTxPowerAlertThresholdMin'] ?? null, 1000),
                            'sensor_limit_low_warn' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransTxPowerCriticalThresholdMin'] ?? null, 1000),
                            'sensor_limit_warn' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransTxPowerCriticalThresholdMax'] ?? null, 1000),
                            'sensor_limit' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransTxPowerAlertThresholdMax'] ?? null, 1000),
                            'entPhysicalIndex' => $cmmStackUnitIndex * 10000 + $cmmTransIndex,
                            'entPhysicalIndex_measured' => 'port',
                            'group' => 'transceiver',
                        ]));
                    }

                    if (($channel['IPI-CMM-CHASSIS-MIB::cmmTransRxPowerSupported'] ?? null) == 'supported') {
                        $sensors->push(new Sensor([
                            'sensor_class' => SensorType::Dbm->value,
                            'sensor_oid' => ".1.3.6.1.4.1.36673.100.1.2.3.1.22.$cmmStackUnitIndex.$cmmTransIndex.$cmmTransChannelIndex",
                            'sensor_index' => "rx-$cmmStackUnitIndex.$cmmTransIndex.$cmmTransChannelIndex",
                            'sensor_type' => 'ocnos',
                            'sensor_descr' => "$name xcvr RX power",
                            'sensor_divisor' => 1000,
                            'sensor_current' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransRxPower'] ?? null, 1000),
                            'sensor_limit_low' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransRxPowerAlertThresholdMin'] ?? null, 1000),
                            'sensor_limit_low_warn' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransRxPowerCriticalThresholdMin'] ?? null, 1000),
                            'sensor_limit_warn' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransRxPowerCriticalThresholdMax'] ?? null, 1000),
                            'sensor_limit' => $this->ddmValue($channel['IPI-CMM-CHASSIS-MIB::cmmTransRxPowerAlertThresholdMax'] ?? null, 1000),
                            'entPhysicalIndex' => $cmmStackUnitIndex * 10000 + $cmmTransIndex,
                            'entPhysicalIndex_measured' => 'port',
                            'group' => 'transceiver',
                        ]));
                    }
                }
            }
        }

        return $sensors;
    }

    private function ddmValue(?string $value, int $divisor): int|float|null
    {
        // -100001 is unavailable, -100002 is not applicable
        return is_numeric($value) && $value > -100001 ? $value / $divisor : null;
    }

    private function portBreakoutEnabled(): bool
    {
        // Handle UfiSpace S9600 10G breakout, which is optionally enabled
        if ($this->portBreakoutEnabled === null) {
            // check for xe ports in ifTable
            $this->portBreakoutEnabled = $this->getDevice()->ports()->exists()
                ? $this->getDevice()->ports()->where('ifName', 'LIKE', 'xe%')->exists() // ports module has run
                : collect(SnmpQuery::cache()->walk('IF-MIB::ifName')->values())->contains(fn ($name): bool => str_starts_with($name, 'xe')); // no ports in db
        }

        return $this->portBreakoutEnabled;
    }
}
