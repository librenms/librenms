<?php

/**
 * Apc.php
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
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Device;
use App\Models\Sensor;
use App\Models\StateTranslation;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorState;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Apc extends OS implements OSDiscovery
{
    public function discoverOS(Device $device): void
    {
        $device->serial = array_last(SnmpQuery::get([
            'PowerNet-MIB::rPDUIdentSerialNumber.0',
            'PowerNet-MIB::atsIdentSerialNumber.0',
            'PowerNet-MIB::upsAdvIdentSerialNumber.0',
            'PowerNet-MIB::sPDUIdentSerialNumber.0',
            'PowerNet-MIB::airIRRCUnitIdentSerialNumber.0',
            'PowerNet-MIB::isxModularPduIdentSerialNumber.0',
            'PowerNet-MIB::airIRRP100UnitIdentSerialNumber.0',
            'PowerNet-MIB::airIRRP500UnitIdentSerialNumber.0',
        ])->values());
        $model = array_last(SnmpQuery::get([
            'PowerNet-MIB::rPDUIdentModelNumber.0',
            'PowerNet-MIB::atsIdentModelNumber.0',
            'PowerNet-MIB::upsBasicIdentModel.0',
            'PowerNet-MIB::sPDUIdentModelNumber.0',
            'PowerNet-MIB::airIRRCUnitIdentModelNumber.0',
            'PowerNet-MIB::isxModularPduIdentModelNumber.0',
            'PowerNet-MIB::airIRRP100UnitIdentModelNumber.0',
            'PowerNet-MIB::airIRRP500UnitIdentModelNumber.0',
        ])->values());
        $revision = array_last(SnmpQuery::get([
            'PowerNet-MIB::rPDUIdentHardwareRev.0',
            'PowerNet-MIB::atsIdentHardwareRev.0',
            'PowerNet-MIB::upsAdvIdentFirmwareRevision.0',
            'PowerNet-MIB::sPDUIdentHardwareRev.0',
            'PowerNet-MIB::airIRRCUnitIdentHardwareRevision.0',
            'PowerNet-MIB::isxModularPduIdentMonitorCardHardwareRev.0',
            'PowerNet-MIB::airIRRP100UnitIdentHardwareRevision.0',
            'PowerNet-MIB::airIRRP500UnitIdentHardwareRevision.0',
        ])->values());

        $hardware = trim("$model $revision");
        if (empty($hardware)) {
            preg_match('/APC (.+) \(/', $device->sysDescr, $hardwareMatches);
            $hardware = $hardwareMatches[1] ?? null;
        }
        $device->hardware = $hardware;

        $aosOid = '.1.3.6.1.4.1.318.1.4.2.4.1.4.1';
        $appOid = '.1.3.6.1.4.1.318.1.4.2.4.1.4.2';
        $firmware = SnmpQuery::numeric()->get([$aosOid, $appOid]);
        $aosRevision = $firmware->value($aosOid);
        if ($aosRevision) {
            $appRevision = $firmware->value($appOid);
            $device->version = "AOS $aosRevision / App $appRevision";

            return;
        }

        $version = array_last(SnmpQuery::get([
            'PowerNet-MIB::rPDUIdentFirmwareRev.0',
            'PowerNet-MIB::atsIdentFirmwareRev.0',
            'PowerNet-MIB::sPDUIdentFirmwareRev.0',
            'PowerNet-MIB::airIRRCUnitIdentFirmwareRevision.0',
            'PowerNet-MIB::isxModularPduIdentMonitorCardFirmwareAppRev.0',
            'PowerNet-MIB::airIRRP100UnitIdentFirmwareRevision.0',
            'PowerNet-MIB::airIRRP500UnitIdentFirmwareRevision.0',
        ])->values());
        if (empty($version) && preg_match('/PF:([^ ]+) .*AF1:([^ ]+) /', $device->sysDescr, $versionMatches)) {
            $version = "AOS {$versionMatches[1]} / App $versionMatches[2]";
        }
        $device->version = $version;
    }

    /**
     * Phase sensors of UPSes with more than two phases, other UPSes report their output current here
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Current, SensorType::Load, SensorType::Voltage)]
    protected function discoverUpsPhaseSensors(): Collection
    {
        $sensors = new Collection;
        $phaseCount = (int) SnmpQuery::get('PowerNet-MIB::upsPhaseNumInputPhases.1')->value();

        if ($phaseCount > 1) {
            $outputs = SnmpQuery::walk(['PowerNet-MIB::upsPhaseOutputVoltage', 'PowerNet-MIB::upsPhaseOutputCurrent', 'PowerNet-MIB::upsPhaseOutputPercentLoad'])
                ->throwIfConnectionError()->valuesByIndex();

            foreach ($outputs as $index => $output) {
                $phase = explode('.', (string) $index)[1] ?? $index;
                $load = $output['PowerNet-MIB::upsPhaseOutputPercentLoad'] ?? null;
                if (is_numeric($load) && $load >= 0) {
                    $sensors->push(new Sensor([
                        'sensor_class' => SensorType::Load->value,
                        'sensor_oid' => ".1.3.6.1.4.1.318.1.1.1.9.3.3.1.10.$index",
                        'sensor_index' => $index,
                        'sensor_type' => 'apcUPS',
                        'sensor_descr' => "Phase $phase",
                        'sensor_current' => $load,
                    ]));
                }

                if ($phaseCount <= 2) {
                    continue;
                }

                $voltage = $output['PowerNet-MIB::upsPhaseOutputVoltage'] ?? null;
                if (is_numeric($voltage) && $voltage >= 0) {
                    $sensors->push(new Sensor([
                        'sensor_class' => SensorType::Voltage->value,
                        'sensor_oid' => ".1.3.6.1.4.1.318.1.1.1.9.3.3.1.3.$index",
                        'sensor_index' => $index,
                        'sensor_type' => 'apcUPS',
                        'sensor_descr' => "Phase $phase Output",
                        'sensor_current' => $voltage,
                    ]));
                }

                $current = $output['PowerNet-MIB::upsPhaseOutputCurrent'] ?? null;
                if (is_numeric($current) && $current >= 0) {
                    $sensors->push(new Sensor([
                        'sensor_class' => SensorType::Current->value,
                        'sensor_oid' => ".1.3.6.1.4.1.318.1.1.1.9.3.3.1.4.$index",
                        'sensor_index' => $index,
                        'sensor_type' => 'apcUPS',
                        'sensor_descr' => "Phase $phase Output",
                        'sensor_divisor' => 10,
                        'sensor_current' => $current / 10,
                    ]));
                }
            }
        }

        if ($phaseCount > 2) {
            $inputs = SnmpQuery::walk(['PowerNet-MIB::upsPhaseInputVoltage', 'PowerNet-MIB::upsPhaseInputCurrent'])->throwIfConnectionError()->valuesByIndex();

            foreach ($inputs as $index => $input) {
                [$inputIndex, $phase] = explode('.', (string) $index, 2) + [1 => $index];
                $name = match ($inputIndex) {
                    '1' => "Phase $phase Input",
                    '2' => "Phase $phase Bypass Input",
                    default => null,
                };

                $voltage = $input['PowerNet-MIB::upsPhaseInputVoltage'] ?? null;
                if ($name && is_numeric($voltage) && $voltage >= 0) {
                    $sensors->push(new Sensor([
                        'sensor_class' => SensorType::Voltage->value,
                        'sensor_oid' => ".1.3.6.1.4.1.318.1.1.1.9.2.3.1.3.$index",
                        'sensor_index' => "3.1.3.$index",
                        'sensor_type' => 'apcUPS',
                        'sensor_descr' => $name,
                        'sensor_current' => $voltage,
                    ]));
                }

                $current = $input['PowerNet-MIB::upsPhaseInputCurrent'] ?? null;
                if ($name && is_numeric($current) && $current >= 0) {
                    $sensors->push(new Sensor([
                        'sensor_class' => SensorType::Current->value,
                        'sensor_oid' => ".1.3.6.1.4.1.318.1.1.1.9.2.3.1.6.$index",
                        'sensor_index' => "3.1.4.$index",
                        'sensor_type' => 'apcUPS',
                        'sensor_descr' => $name,
                        'sensor_divisor' => 10,
                        'sensor_current' => $current / 10,
                    ]));
                }
            }

            return $sensors;
        }

        $current = SnmpQuery::get('PowerNet-MIB::upsHighPrecOutputCurrent.0')->value();
        if (is_numeric($current) && $current >= 0) {
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Current->value,
                'sensor_oid' => '.1.3.6.1.4.1.318.1.1.1.4.3.4.0',
                'sensor_index' => 0,
                'sensor_type' => 'apcUPS',
                'sensor_descr' => 'Phase 0 Output',
                'sensor_divisor' => 10,
                'sensor_current' => $current / 10,
            ]));
        }

        return $sensors;
    }

    /**
     * Phase and bank currents of rack PDUs
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Current)]
    protected function discoverRackPduLoadSensors(): Collection
    {
        $sensors = new Collection;
        $rows = SnmpQuery::numericIndex()->walk([
            'PowerNet-MIB::rPDULoadStatusLoad',
            'PowerNet-MIB::rPDULoadStatusPhaseNumber',
            'PowerNet-MIB::rPDULoadStatusBankNumber',
        ])->throwIfConnectionError()->valuesByIndex();

        $phaseRows = array_filter($rows, fn (array $row) => isset($row['PowerNet-MIB::rPDULoadStatusPhaseNumber']));
        if (empty($phaseRows)) {
            return $sensors;
        }

        $phaseLimits = SnmpQuery::numericIndex()->walk('PowerNet-MIB::rPDULoadPhaseConfigTable')->valuesByIndex();
        $bankLimits = SnmpQuery::get('PowerNet-MIB::rPDULoadDevNumBanks.0')->value() > 0
            ? SnmpQuery::numericIndex()->walk('PowerNet-MIB::rPDULoadBankConfigTable')->valuesByIndex()
            : null;

        foreach ($rows as $index => $row) {
            $load = $row['PowerNet-MIB::rPDULoadStatusLoad'] ?? null;
            if (! is_numeric($load)) {
                continue;
            }

            $phase = (int) ($row['PowerNet-MIB::rPDULoadStatusPhaseNumber'] ?? 0);
            $bank = (int) ($row['PowerNet-MIB::rPDULoadStatusBankNumber'] ?? 0);
            $descr = $low = $warn = $high = null;

            if ($phase) {
                $limits = $phaseLimits[$phase] ?? [];
                $descr = count($phaseRows) == 1 ? 'Output' : "Phase $phase";
                $low = $limits['PowerNet-MIB::rPDULoadPhaseConfigLowLoadThreshold'] ?? null;
                $warn = $limits['PowerNet-MIB::rPDULoadPhaseConfigNearOverloadThreshold'] ?? null;
                $high = $limits['PowerNet-MIB::rPDULoadPhaseConfigOverloadThreshold'] ?? null;
            }

            if ($bank && $bankLimits !== null) {
                $limits = $bankLimits[$bank] ?? [];
                $bankLow = $limits['PowerNet-MIB::rPDULoadBankConfigLowLoadThreshold'] ?? null;
                $bankWarn = $limits['PowerNet-MIB::rPDULoadBankConfigNearOverloadThreshold'] ?? null;
                $bankHigh = $limits['PowerNet-MIB::rPDULoadBankConfigOverloadThreshold'] ?? null;

                // the bank that is the total has no thresholds, -1
                if (! in_array(-1, [$bankLow, $bankWarn, $bankHigh])) {
                    $descr = "Bank $bank";
                    [$low, $warn, $high] = [$bankLow, $bankWarn, $bankHigh];
                }
            }

            if ($descr === null) {
                continue;
            }

            // thresholds are in amps, the load in tenths
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Current->value,
                'sensor_oid' => ".1.3.6.1.4.1.318.1.1.12.2.3.1.1.2.$index",
                'sensor_index' => $index,
                'sensor_type' => 'apc',
                'sensor_descr' => $descr,
                'sensor_divisor' => 10,
                'sensor_current' => $load / 10,
                'sensor_limit_low' => is_numeric($low) ? $low : null,
                'sensor_limit_warn' => is_numeric($warn) ? $warn : null,
                'sensor_limit' => is_numeric($high) ? $high : null,
            ]));
        }

        return $sensors;
    }

    /**
     * Temperature and humidity probes of the Universal I/O ports, or of the Integrated Environmental Monitor of NMC1 cards
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Humidity, SensorType::Temperature)]
    protected function discoverEnvironmentProbes(): Collection
    {
        $sensors = new Collection;
        $probes = SnmpQuery::walk('PowerNet-MIB::uioSensor')->throwIfConnectionError()->valuesByIndex();

        if (! empty($probes)) {
            foreach ($probes as $index => $probe) {
                $descr = $probe['PowerNet-MIB::uioSensorConfigSensorName'] ?? '';
                $temperature = $probe['PowerNet-MIB::uioSensorStatusTemperatureDegC'] ?? 0;
                // 0 or less is a probe without the sensor
                if ($temperature > 0) {
                    $sensors->push(new Sensor([
                        'sensor_class' => SensorType::Temperature->value,
                        'sensor_oid' => ".1.3.6.1.4.1.318.1.1.25.1.2.1.6.$index",
                        'sensor_index' => $this->uioIndex($index),
                        'sensor_type' => 'apc',
                        'sensor_descr' => $descr,
                        'sensor_current' => $temperature,
                        ...$this->enabledLimits($probe, [
                            'sensor_limit_low' => 'MinTemperature',
                            'sensor_limit_low_warn' => 'LowTemperature',
                            'sensor_limit_warn' => 'HighTemperature',
                            'sensor_limit' => 'MaxTemperature',
                        ]),
                    ]));
                }

                $humidity = $probe['PowerNet-MIB::uioSensorStatusHumidity'] ?? 0;
                if ($humidity > 0) {
                    $sensors->push(new Sensor([
                        'sensor_class' => SensorType::Humidity->value,
                        'sensor_oid' => ".1.3.6.1.4.1.318.1.1.25.1.2.1.7.$index",
                        'sensor_index' => $this->uioIndex($index),
                        'sensor_type' => 'apc',
                        'sensor_descr' => $descr,
                        'sensor_current' => $humidity,
                        ...$this->enabledLimits($probe, [
                            'sensor_limit_low' => 'MinHumidity',
                            'sensor_limit_low_warn' => 'LowHumidity',
                            'sensor_limit_warn' => 'HighHumidity',
                            'sensor_limit' => 'MaxHumidity',
                        ]),
                    ]));
                }
            }

            return $sensors;
        }

        $probes = SnmpQuery::walk(['PowerNet-MIB::iemConfigProbesTable', 'PowerNet-MIB::iemStatusProbesTable'])->throwIfConnectionError()->valuesByIndex();
        foreach ($probes as $index => $probe) {
            $descr = $probe['PowerNet-MIB::iemStatusProbeName'] ?? '';

            // 2 is connected
            $temperature = $probe['PowerNet-MIB::iemStatusProbeCurrentTemp'] ?? 0;
            if (($probe['PowerNet-MIB::iemStatusProbeStatus'] ?? null) != 1 && $temperature > 0) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Temperature->value,
                    'sensor_oid' => ".1.3.6.1.4.1.318.1.1.10.2.3.2.1.4.$index",
                    'sensor_index' => $index,
                    'sensor_type' => 'apc',
                    'sensor_descr' => $descr,
                    'sensor_current' => $temperature,
                    ...$this->enabledLimits($probe, [
                        'sensor_limit_low' => 'MinTemp',
                        'sensor_limit_low_warn' => 'LowTemp',
                        'sensor_limit_warn' => 'HighTemp',
                        'sensor_limit' => 'MaxTemp',
                    ], 'PowerNet-MIB::iemConfigProbe'),
                ]));
            }

            $humidity = $probe['PowerNet-MIB::iemStatusProbeCurrentHumid'] ?? 0;
            if ($humidity > 0) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Humidity->value,
                    'sensor_oid' => ".1.3.6.1.4.1.318.1.1.10.2.3.2.1.6.$index",
                    'sensor_index' => $index,
                    'sensor_type' => 'apc',
                    'sensor_descr' => $descr,
                    'sensor_current' => $humidity,
                    ...$this->enabledLimits($probe, [
                        'sensor_limit_low' => 'MinHumid',
                        'sensor_limit_low_warn' => 'LowHumid',
                        'sensor_limit_warn' => 'HighHumid',
                        'sensor_limit' => 'MaxHumid',
                    ], 'PowerNet-MIB::iemConfigProbe'),
                ]));
            }
        }

        return $sensors;
    }

    /**
     * Input contacts of the Universal I/O ports, or of the Integrated Environmental Monitor of NMC1 cards
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::State)]
    protected function discoverContactSensors(): Collection
    {
        $sensors = new Collection;
        $contacts = SnmpQuery::walk('PowerNet-MIB::uioInputContactStatusTable')->throwIfConnectionError()->valuesByIndex();

        if (! empty($contacts)) {
            foreach ($contacts as $index => $contact) {
                $status = $contact['PowerNet-MIB::uioInputContactStatusAlarmStatus'] ?? null;
                // 4 is not applicable
                if (! is_numeric($status) || $status == 4) {
                    continue;
                }

                $name = $contact['PowerNet-MIB::uioInputContactStatusContactName'] ?? '';
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::State->value,
                    'sensor_oid' => ".1.3.6.1.4.1.318.1.1.25.2.2.1.6.$index",
                    'sensor_index' => "$name." . $this->uioIndex($index),
                    'sensor_type' => $name,
                    'sensor_descr' => $name,
                    'sensor_current' => $status,
                ])->withStates([
                    StateTranslation::define('normal', 1, Severity::Ok),
                    StateTranslation::define('warning', 2, Severity::Warning),
                    StateTranslation::define('critical', 3, Severity::Error),
                ]));
            }

            return $sensors;
        }

        $contacts = SnmpQuery::walk(['PowerNet-MIB::iemConfigContactsTable', 'PowerNet-MIB::iemStatusContactsTable'])->throwIfConnectionError()->valuesByIndex();
        foreach ($contacts as $index => $contact) {
            // 2 is enabled
            if (($contact['PowerNet-MIB::iemConfigContactEnable'] ?? null) != 2) {
                continue;
            }

            $name = $contact['PowerNet-MIB::iemConfigContactName'] ?? '';
            // 1 is critical
            $faultSeverity = ($contact['PowerNet-MIB::iemConfigContactSeverity'] ?? null) == 1 ? Severity::Error : Severity::Warning;
            $status = $contact['PowerNet-MIB::iemStatusContactStatus'] ?? null;
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::State->value,
                'sensor_oid' => ".1.3.6.1.4.1.318.1.1.10.2.3.4.1.3.$index",
                'sensor_index' => "$name.$index",
                'sensor_type' => $name,
                'sensor_descr' => $name,
                'sensor_current' => is_numeric($status) ? $status : null,
            ])->withStates([
                StateTranslation::define('noFault', 1, Severity::Ok),
                StateTranslation::define('fault', 2, $faultSeverity),
                StateTranslation::define('disabled', 3, Severity::Ok),
            ]));
        }

        return $sensors;
    }

    /**
     * Output relays and switched outlets of the Environmental Monitoring System, named by the user
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::State)]
    protected function discoverEmsControlSensors(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::walk('PowerNet-MIB::emsOutputRelayControlTable')->throwIfConnectionError()->valuesByIndex() as $index => $relay) {
            $oid = ".1.3.6.1.4.1.318.1.1.10.3.2.1.1.3.$index";
            $name = $relay['PowerNet-MIB::emsOutputRelayControlOutputRelayName'] ?? '';
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::State->value,
                'sensor_oid' => $oid,
                'sensor_index' => $oid,
                'sensor_type' => $name,
                'sensor_descr' => $name,
                'sensor_current' => $relay['PowerNet-MIB::emsOutputRelayControlOutputRelayCommand'] ?? null,
            ])->withStates([
                StateTranslation::define('immediateCloseEMS', 1, Severity::Error),
                StateTranslation::define('immediateOpenEMS', 2, Severity::Ok),
            ]));
        }

        foreach (SnmpQuery::walk('PowerNet-MIB::emsOutletControlTable')->throwIfConnectionError()->valuesByIndex() as $index => $outlet) {
            $oid = ".1.3.6.1.4.1.318.1.1.10.3.3.1.1.3.$index";
            $name = $outlet['PowerNet-MIB::emsOutletControlOutletName'] ?? '';
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::State->value,
                'sensor_oid' => $oid,
                'sensor_index' => $oid,
                'sensor_type' => $name,
                'sensor_descr' => $name,
                'sensor_current' => $outlet['PowerNet-MIB::emsOutletControlOutletCommand'] ?? null,
            ])->withStates([
                StateTranslation::define('immediateOnEMS', 1, Severity::Error),
                StateTranslation::define('immediateOffEMS', 2, Severity::Ok),
            ]));
        }

        return $sensors->filter(fn (Sensor $sensor) => is_numeric($sensor->sensor_current))->values();
    }

    /**
     * Discrete values of cooling units, each with its own states, such as Standby(0),On(1),Idle(2)
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::State)]
    protected function discoverCoolingUnitStates(): Collection
    {
        $sensors = new Collection;
        $tables = [
            'coolingUnitStatusDiscrete' => '.1.3.6.1.4.1.318.1.1.27.1.4.2.2.1.4',
            'coolingUnitExtendedDiscrete' => '.1.3.6.1.4.1.318.1.1.27.1.6.2.2.1.4',
        ];

        foreach ($tables as $table => $baseOid) {
            $rows = SnmpQuery::walk("PowerNet-MIB::{$table}Table")->throwIfConnectionError()->valuesByIndex();
            foreach ($rows as $index => $row) {
                preg_match_all('/([\w ]+)\((\d+)\)/', (string) ($row["PowerNet-MIB::{$table}IntegerReferenceKey"] ?? ''), $matches, PREG_SET_ORDER);
                $states = array_map(function (array $match): StateTranslation {
                    $descr = trim($match[1]);

                    return StateTranslation::define($descr, (int) $match[2], SensorState::fromDescr($descr));
                }, $matches);

                $oid = "$baseOid.$index";
                $name = $row["PowerNet-MIB::{$table}Description"] ?? '';
                $value = $row["PowerNet-MIB::{$table}ValueAsInteger"] ?? null;
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::State->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => $oid,
                    'sensor_type' => $name,
                    'sensor_descr' => $name,
                    'sensor_current' => is_numeric($value) ? $value : null,
                ])->withStates($states));
            }
        }

        return $sensors;
    }

    /**
     * Temperatures of InRow RC chillers
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Temperature)]
    protected function discoverInRowChillerTemperatures(): Collection
    {
        $sensors = new Collection;
        $temperatures = [
            'airIRRCUnitStatusRackInletTempMetric' => ['.1.3.6.1.4.1.318.1.1.13.3.2.2.2.7.0', 'Rack Inlet'],
            'airIRRCUnitStatusSupplyAirTempMetric' => ['.1.3.6.1.4.1.318.1.1.13.3.2.2.2.9.0', 'Supply Air'],
            'airIRRCUnitStatusReturnAirTempMetric' => ['.1.3.6.1.4.1.318.1.1.13.3.2.2.2.11.0', 'Return Air'],
            'airIRRCUnitStatusEnteringFluidTemperatureMetric' => ['.1.3.6.1.4.1.318.1.1.13.3.2.2.2.24.0', 'Entering Fluid'],
            'airIRRCUnitStatusLeavingFluidTemperatureMetric' => ['.1.3.6.1.4.1.318.1.1.13.3.2.2.2.26.0', 'Leaving Fluid'],
        ];
        $oids = array_map(fn (string $name) => "PowerNet-MIB::$name.0", array_keys($temperatures));
        $values = SnmpQuery::get(['PowerNet-MIB::airIRRCGroupSetpointsCoolMetric.0', ...$oids])->values();

        if (! isset($values['PowerNet-MIB::airIRRCGroupSetpointsCoolMetric.0'])) {
            return $sensors;
        }

        foreach ($temperatures as $name => [$oid, $descr]) {
            $value = $values["PowerNet-MIB::$name.0"] ?? null;
            if (! is_numeric($value)) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Temperature->value,
                'sensor_oid' => $oid,
                'sensor_index' => 0,
                'sensor_type' => substr($descr, 0, 2), // tells them apart, they all have index 0
                'sensor_descr' => $descr,
                'sensor_divisor' => 10,
                'sensor_current' => $value / 10,
            ]));
        }

        return $sensors;
    }

    /**
     * Run time of InRow RP parts, the high limit is the service interval
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Runtime)]
    protected function discoverInRowRunHours(): Collection
    {
        $sensors = new Collection;
        $runHours = [
            'airIRRP100UnitRunHoursAirFilter' => ['.1.3.6.1.4.1.318.1.1.13.3.3.1.2.3.1.0', 'Filter', 'airIRRP100UnitServiceIntervalAirFilter'],
            'airIRRP100UnitRunHoursFan1' => ['.1.3.6.1.4.1.318.1.1.13.3.3.1.2.3.4.0', 'Fan 1', 'airIRRP100UnitServiceIntervalFans'],
            'airIRRP100UnitRunHoursFan2' => ['.1.3.6.1.4.1.318.1.1.13.3.3.1.2.3.6.0', 'Fan 2', 'airIRRP100UnitServiceIntervalFans'],
            'airIRRP100UnitRunHoursCompressor' => ['.1.3.6.1.4.1.318.1.1.13.3.3.1.2.3.8.0', 'Compressor', 'airIRRP100UnitServiceIntervalCompressor'],
        ];
        $oids = ['PowerNet-MIB::airIRRP100GroupSetpointsCoolMetric.0', 'PowerNet-MIB::airIRRP100UnitServiceIntervalAirFilterAlarm.0'];
        foreach ($runHours as $name => [, , $interval]) {
            $oids[] = "PowerNet-MIB::$name.0";
            $oids[] = "PowerNet-MIB::$interval.0";
        }
        $values = SnmpQuery::get(array_values(array_unique($oids)))->values();

        if (! isset($values['PowerNet-MIB::airIRRP100GroupSetpointsCoolMetric.0'])) {
            return $sensors;
        }

        foreach ($runHours as $name => [$oid, $descr, $interval]) {
            $hours = $values["PowerNet-MIB::$name.0"] ?? null;
            if (! is_numeric($hours)) {
                continue;
            }

            // the filter alarm can be disabled, 1 is enabled
            $weeks = $values["PowerNet-MIB::$interval.0"] ?? null;
            $alarm = $name != 'airIRRP100UnitRunHoursAirFilter' || ($values['PowerNet-MIB::airIRRP100UnitServiceIntervalAirFilterAlarm.0'] ?? null) == 1;

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Runtime->value,
                'sensor_oid' => $oid,
                'sensor_index' => "$name.0",
                'sensor_type' => 'apc',
                'sensor_descr' => $descr,
                'sensor_multiplier' => 60,
                'sensor_current' => $hours * 60,
                'sensor_limit' => $alarm && is_numeric($weeks) ? $weeks * 10080 : null,
            ]));
        }

        return $sensors;
    }

    /**
     * Thresholds of the probe that have their alarm enabled
     *
     * @param  array<string, mixed>  $probe
     * @param  array<string, string>  $columns  sensor column => threshold name
     * @return array<string, int|float|null>
     */
    private function enabledLimits(array $probe, array $columns, string $prefix = 'PowerNet-MIB::uioSensorConfig'): array
    {
        $limits = [];
        foreach ($columns as $column => $name) {
            $threshold = $probe["$prefix{$name}Threshold"] ?? null;
            // 2 is enabled
            $limits[$column] = ($probe["$prefix{$name}Enable"] ?? null) == 2 && is_numeric($threshold) ? $threshold + 0 : null;
        }

        return $limits;
    }

    /**
     * The first sensor of a Universal I/O port drops its sensor sub index, it keeps the index of the iem sensor it replaced
     */
    private function uioIndex(int|string $index): string
    {
        return preg_replace('/^(\d+)\.1$/', '$1', (string) $index);
    }
}
