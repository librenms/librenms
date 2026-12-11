<?php

/**
 * ifotec.inc.php
 *
 * LibreNMS os poller module for Ifotec devices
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
 * @copyright  LibreNMS contributors
 * @author     Cedric MARMONIER
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Port;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\SnmpOidOutput;
use LibreNMS\Enum\SnmpQuickPrint;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Ifotec extends OS implements OSDiscovery, TransceiverDiscovery
{
    // IfotecSFPConnectorType (IFOTEC-SMI)
    private const array SFP_CONNECTORS = [1 => 'undefined', 2 => 'SC', 3 => 'LC', 4 => 'RJ45', 5 => 'DAC'];

    // -10000000 (-1000000.0 after the IfotecTenthDbm display hint) means minus infinity: no optical signal
    public const float OPTICAL_POWER_MIN_VALID = -1000.0;

    private const float OPTICAL_POWER_FLOOR = -40.0;

    // the device reports minus infinity when the power is 3 dB under the low alarm threshold
    private const float OPTICAL_POWER_INFINITY_MARGIN = 3.0;

    // ifoTemperatureTable (IFOTEC-SMI) entry oid
    private const string TEMPERATURE_ENTRY_OID = '.1.3.6.1.4.1.21362.101.2.1.1';

    // ifoSFPTable (IFOTEC-SMI) entry oid
    private const string SFP_ENTRY_OID = '.1.3.6.1.4.1.21362.101.5.1.1';

    // ifoSFPTable: column of the power value (rx, tx) => column of its status
    private const array POWER_STATUS_COLUMNS = [10 => 15, 16 => 21];

    // IfotecYesNoType and IfotecDataStatus (IFOTEC-SMI): value => [name, generic state]
    private const array YES_NO = [1 => ['yes', 0], 2 => ['no', 3]];

    private const array DATA_STATUS = [
        1 => ['noData', 3], 2 => ['ok', 0], 3 => ['warning', 1], 4 => ['warningLowThreshold', 1],
        5 => ['warningHighThreshold', 1], 6 => ['error', 2], 7 => ['errorLowThreshold', 2],
        8 => ['errorHighThreshold', 2], 9 => ['errorWrongData', 2], 10 => ['errorLowDataOverflow', 2],
        11 => ['errorHighDataOverflow', 2],
    ];

    private ?array $portIfIndexes = null;

    private ?array $powerSensorCustoms = null;

    /**
     * Power to report for a minus infinity reading: 3 dB under the low alarm threshold, or -40 dBm without threshold.
     */
    public static function minusInfinityPower(float|string|null $lowLimit): float
    {
        return is_numeric($lowLimit) ? (float) $lowLimit - self::OPTICAL_POWER_INFINITY_MARGIN : self::OPTICAL_POWER_FLOOR;
    }

    /**
     * Read the firmware, bootloader and serial number from IFOTEC-SMI, and the hardware from sysDescr.
     */
    public function discoverOS(Device $device): void
    {
        if (Str::startsWith($device->sysObjectID, '.1.3.6.1.4.1.21362.100.')) {
            $ifoSysProductIndex = snmp_get($this->getDeviceArray(), 'ifoSysProductIndex.0', '-Oqv', 'IFOTEC-SMI');

            if ($ifoSysProductIndex !== false) {
                $oids = [
                    'ifoSysSerialNumber.' . $ifoSysProductIndex,
                    'ifoSysFirmware.' . $ifoSysProductIndex,
                    'ifoSysBootloader.' . $ifoSysProductIndex,
                ];
                $data = snmp_get_multi($this->getDeviceArray(), $oids, ['-OQUs'], 'IFOTEC-SMI');

                $device->version = $data[1]['ifoSysFirmware'] . ' (Bootloader ' . $data[1]['ifoSysBootloader'] . ')';
                $device->serial = $data[1]['ifoSysSerialNumber'];
            }
        }

        // sysDecr struct = (<product_reference> . ' : ' . <product_description>) OR (<product_reference>)
        [$device->hardware] = explode(' : ', $device->sysDescr, 2);
    }

    /**
     * One transceiver for each plugged SFP whose port is known.
     *
     * @return Collection<Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        $transceivers = new Collection;

        // throws when the device did not answer, so the existing transceivers are kept
        foreach ($this->sfpRows(throwIfNoAnswer: true) as $sfpIndex => $sfp) {
            if (! $this->isYes($sfp['IFOTEC-SMI::ifoSFPisPlugged'] ?? null)) {
                continue;
            }

            $ifIndex = $this->sfpIfIndex($sfp);
            if ($ifIndex === null) {
                continue;
            }

            $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
            if ($portId === null) {
                continue;
            }

            $transceivers->push(new Transceiver([
                'port_id' => $portId,
                'index' => $sfpIndex,
                'entity_physical_index' => $ifIndex,
                'connector' => $this->sfpConnector($sfp),
            ]));
        }

        return $transceivers;
    }

    /**
     * A power value that is missing or whose status is noData is not a measure: it is returned empty, so that
     * UserFuncHelper::ifotecOpticalPower() records it as unknown. The statuses are read in one get.
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        $statusOids = [];
        foreach ($sensors->where('sensor_type', 'ifotecSfp') as $sensor) {
            // no answer is unknown, not 0
            $values[$sensor->sensor_id] ??= '';

            $statusOid = $this->powerStatusOid((string) $sensor->sensor_oid);
            if ($statusOid !== null) {
                $statusOids[$sensor->sensor_id] = $statusOid;
            }
        }

        if (empty($statusOids)) {
            return $values;
        }

        $statuses = SnmpQuery::options(new SnmpQueryOptions(
            oidFormat: SnmpOidOutput::Numeric,
            numericEnums: true,
            quickPrint: SnmpQuickPrint::Equals,
        ))->get(array_values(array_unique($statusOids)))->values();

        foreach ($statusOids as $sensorId => $statusOid) {
            if (self::isNoData($statuses[$statusOid] ?? null)) {
                $values[$sensorId] = '';
            }
        }

        return $values;
    }

    /**
     * Numeric oid of the status of an optical power value, null when the oid is not an ifoSFPTable power value.
     */
    private function powerStatusOid(string $sensorOid): ?string
    {
        if (! str_starts_with($sensorOid, self::SFP_ENTRY_OID . '.')) {
            return null;
        }

        $parts = explode('.', substr($sensorOid, strlen(self::SFP_ENTRY_OID) + 1));
        if (count($parts) !== 3) {
            return null;
        }

        [$column, $sysIndex, $sfpIndex] = $parts;
        $statusColumn = self::POWER_STATUS_COLUMNS[(int) $column] ?? null;

        return $statusColumn === null ? null : self::SFP_ENTRY_OID . ".$statusColumn.$sysIndex.$sfpIndex";
    }

    /**
     * Temperature sensors of ifoTemperatureTable for the device system.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ifotec-temperature', SensorType::Temperature)]
    protected function discoverTemperatureSensors(): Collection
    {
        $sensors = new Collection;
        $sysIndex = $this->sysProductIndex(throwIfNoAnswer: true);
        if ($sysIndex === null) {
            return $sensors;
        }

        $table = SnmpQuery::walk('IFOTEC-SMI::ifoTemperatureTable')->throwIfConnectionError()->table(2);

        // values read through the MIB are in degrees (DISPLAY-HINT d-1), the numeric OID polled is in tenths of degrees
        foreach ($table[$sysIndex] ?? [] as $tempIndex => $temp) {
            $sensors->push(new Sensor([
                'poller_type' => 'snmp',
                'sensor_class' => 'temperature',
                'sensor_oid' => self::TEMPERATURE_ENTRY_OID . ".5.$sysIndex.$tempIndex",
                'sensor_index' => $temp['IFOTEC-SMI::ifoTempName'] ?? $tempIndex, // each sensor id must be unique
                'sensor_type' => 'ifotecSensor',
                'sensor_descr' => $temp['IFOTEC-SMI::ifoTempDescr'] ?? "Temperature $tempIndex",
                'sensor_divisor' => 10,
                'sensor_multiplier' => 1,
                'sensor_limit_low' => (float) ($temp['IFOTEC-SMI::ifoTempLowThldAlarm'] ?? 0),
                'sensor_limit_low_warn' => (float) ($temp['IFOTEC-SMI::ifoTempLowThldWarning'] ?? 0),
                'sensor_limit_warn' => (float) ($temp['IFOTEC-SMI::ifoTempHighThldWarning'] ?? 0),
                'sensor_limit' => (float) ($temp['IFOTEC-SMI::ifoTempHighThldAlarm'] ?? 0),
                'sensor_current' => (float) ($temp['IFOTEC-SMI::ifoTempValue'] ?? 0),
                'entPhysicalIndex' => (int) ($temp['IFOTEC-SMI::ifoTempEntPhysicalIndex'] ?? 0) ?: null, // 0 when not described
            ]));
        }

        return $sensors;
    }

    /**
     * Receive and transmit optical power sensors of the plugged optical SFPs (SC or LC connector).
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ifotec-sfp-power', SensorType::Dbm)]
    protected function discoverSfpPowerSensors(): Collection
    {
        $sensors = new Collection;
        $sysIndex = $this->sysProductIndex();
        $directions = ['rx' => ['Receive', 10], 'tx' => ['Transmit', 16]];

        foreach ($this->sfpRows(throwIfNoAnswer: true) as $sfpIndex => $sfp) {
            if (! $this->isYes($sfp['IFOTEC-SMI::ifoSFPisPlugged'] ?? null) || ! in_array($this->sfpConnector($sfp), ['SC', 'LC'], true)) {
                continue;
            }

            $ifIndex = $this->sfpIfIndex($sfp);
            if ($ifIndex === null) {
                continue;
            }

            $ifName = PortCache::getNameFromIfIndex($ifIndex, $this->getDevice());

            foreach ($directions as $prefix => [$label, $valueColumn]) {
                $value = $sfp['IFOTEC-SMI::ifoSFP' . $prefix . 'PowerVal'] ?? null;
                $minusInfinity = is_numeric($value) && (float) $value < self::OPTICAL_POWER_MIN_VALID;
                // minus infinity is an alarm on the received power, but only "not measured" on the transmit power
                $unknown = ! is_numeric($value) || self::isNoData($sfp['IFOTEC-SMI::ifoSFP' . $prefix . 'PowerStatus'] ?? null)
                    || ($minusInfinity && $prefix === 'tx');
                $sensorIndex = "ifoSFP{$prefix}PowerVal.$sfpIndex";

                // a sensor is created from a measure, an existing sensor is kept while its reading is unknown
                if ($unknown && $this->powerSensorCustom($sensorIndex) === null) {
                    continue;
                }

                [$limitLow, $limitLowWarn, $limitWarn, $limitHigh] = $this->sfpThresholds($sfp, $prefix);

                // values read through the MIB are in dBm (DISPLAY-HINT d-1), the numeric OID polled is in tenths of dBm
                $sensor = new Sensor([
                    'poller_type' => 'snmp',
                    'sensor_class' => 'dbm',
                    'sensor_oid' => self::SFP_ENTRY_OID . ".$valueColumn.$sysIndex.$sfpIndex",
                    'sensor_index' => $sensorIndex,
                    'sensor_type' => 'ifotecSfp',
                    'sensor_descr' => "$ifName Transceiver $label Power",
                    'sensor_divisor' => 10,
                    'sensor_multiplier' => 1,
                    'sensor_limit_low' => $limitLow,
                    'sensor_limit_low_warn' => $limitLowWarn,
                    'sensor_limit_warn' => $limitWarn,
                    'sensor_limit' => $limitHigh,
                    'sensor_current' => $unknown ? null : ($minusInfinity ? self::minusInfinityPower($limitLow) : (float) $value),
                    'user_func' => 'ifotecOpticalPower',
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]);

                // rejected thresholds (e.g. after a module change): drop the limits kept from the previous module,
                // unless the user set them or the reading is unknown
                if ($limitLow === null && ! $unknown && $this->powerSensorCustom($sensorIndex) === 'No') {
                    $sensor->sensor_custom = 'Reset';
                }

                $sensors->push($sensor);
            }
        }

        return $sensors;
    }

    /**
     * sensor_custom of an existing optical power sensor, null when the sensor does not exist yet.
     */
    private function powerSensorCustom(string $sensorIndex): ?string
    {
        $this->powerSensorCustoms ??= Sensor::where('device_id', $this->getDevice()->device_id)
            ->where('sensor_class', 'dbm')
            ->where('sensor_type', 'ifotecSfp')
            ->pluck('sensor_custom', 'sensor_index')
            ->all();

        return $this->powerSensorCustoms[$sensorIndex] ?? null;
    }

    /**
     * Presence, signal and status sensors of each SFP cage, linked to the port entity.
     * The state name is the sensor_type: ifoDataStatus is shared by three sensors of each SFP.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ifotec-sfp-state', SensorType::State)]
    protected function discoverSfpStateSensors(): Collection
    {
        $stateSensors = new Collection;
        $sysIndex = $this->sysProductIndex();
        $sensors = [
            ['ifoSFPisPlugged', 4, 'ifoSFPisPlugged', 'Presence', self::YES_NO],
            ['ifoSFPrxSignalDetect', 7, 'ifoSFPrxSignalDetect', 'Receive Signal', self::YES_NO],
            ['ifoSFPAlarmeOptStatus', 9, 'ifoDataStatus', 'Optical Alarm', self::DATA_STATUS],
            ['ifoSFPrxPowerStatus', 15, 'ifoDataStatus', 'Receive Power Status', self::DATA_STATUS],
            ['ifoSFPtxPowerStatus', 21, 'ifoDataStatus', 'Transmit Power Status', self::DATA_STATUS],
        ];

        foreach ($this->sfpRows(throwIfNoAnswer: true) as $sfpIndex => $sfp) {
            $ifIndex = $this->sfpIfIndex($sfp);
            if ($ifIndex === null) {
                continue;
            }

            $ifName = PortCache::getNameFromIfIndex($ifIndex, $this->getDevice());

            foreach ($sensors as [$field, $column, $stateName, $label, $map]) {
                $stateSensors->push(new Sensor([
                    'poller_type' => 'snmp',
                    'sensor_class' => 'state',
                    'sensor_oid' => self::SFP_ENTRY_OID . ".$column.$sysIndex.$sfpIndex",
                    'sensor_index' => "$field.$sysIndex.$sfpIndex",
                    'sensor_type' => $stateName,
                    'sensor_descr' => "$ifName Transceiver $label",
                    'sensor_current' => $this->stateValue($sfp['IFOTEC-SMI::' . $field] ?? null, $map),
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ])->withStates($this->stateDefinitions($map)));
            }
        }

        return $stateSensors;
    }

    /**
     * Rows of ifoSFPTable for the device system, indexed by SFP index.
     * Sensor discovery throws when the device did not answer, so its sensors are kept.
     */
    private function sfpRows(bool $throwIfNoAnswer = false): array
    {
        $sysIndex = $this->sysProductIndex($throwIfNoAnswer);
        if ($sysIndex === null) {
            return [];
        }

        $response = SnmpQuery::cache()->walk('IFOTEC-SMI::ifoSFPTable');
        if ($throwIfNoAnswer) {
            $response->throwIfConnectionError();
        }
        $table = $response->table(2);

        return $table[$sysIndex] ?? [];
    }

    /**
     * First index of the IFOTEC-SMI tables, or null when the device does not report it.
     * Sensor discovery throws when the device did not answer, so its sensors are kept.
     */
    private function sysProductIndex(bool $throwIfNoAnswer = false): ?string
    {
        $response = SnmpQuery::cache()->get('IFOTEC-SMI::ifoSysProductIndex.0');
        if ($throwIfNoAnswer) {
            $response->throwIfConnectionError();
        }
        $index = $response->value();

        return is_numeric($index) ? (string) $index : null;
    }

    /**
     * @param  array<int, array{string, int}>  $map
     * @return array<int, array{value: int, generic: int, graph: int, descr: string}>
     */
    private function stateDefinitions(array $map): array
    {
        $states = [];
        foreach ($map as $value => [$name, $generic]) {
            $states[] = ['value' => $value, 'generic' => $generic, 'graph' => 0, 'descr' => $name];
        }

        return $states;
    }

    /**
     * Numeric state value of an enum returned as a number or as its name, 0 when unknown.
     *
     * @param  array<int, array{string, int}>  $map
     */
    private function stateValue(mixed $raw, array $map): int
    {
        if (is_numeric($raw)) {
            return (int) $raw;
        }

        foreach ($map as $value => [$name]) {
            if ($name === $raw) {
                return $value;
            }
        }

        return 0;
    }

    /**
     * True for the noData value of IfotecDataStatus, returned as a number or as its name.
     */
    private static function isNoData(mixed $status): bool
    {
        return $status === 'noData' || (is_numeric($status) && (int) $status === 1);
    }

    /**
     * True for the yes value of IfotecYesNoType, returned as a number or as its name.
     */
    private function isYes(mixed $value): bool
    {
        return $value === 'yes' || (is_numeric($value) && (int) $value === 1);
    }

    /**
     * ifoSFPportName is the number of the port, that is its ifIndex; any other name is looked up as an ifName.
     */
    private function sfpIfIndex(array $sfp): ?int
    {
        $name = $sfp['IFOTEC-SMI::ifoSFPportName'] ?? null;
        if (is_numeric($name)) {
            return (int) $name;
        }

        $this->portIfIndexes ??= Port::where('device_id', $this->getDevice()->device_id)->pluck('ifIndex', 'ifName')->all();

        return isset($this->portIfIndexes[$name]) ? (int) $this->portIfIndexes[$name] : null;
    }

    /**
     * Connector name from SFP_CONNECTORS, whether the enum is returned as a number or as its name.
     */
    private function sfpConnector(array $sfp): ?string
    {
        $connector = $sfp['IFOTEC-SMI::ifoSFPConnectorType'] ?? null;

        if (is_numeric($connector)) {
            return self::SFP_CONNECTORS[(int) $connector] ?? null;
        }

        foreach (self::SFP_CONNECTORS as $name) {
            if (is_string($connector) && strcasecmp($name, $connector) === 0) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Thresholds come from the SFP and several modules report wrong ones: all null when they are not trusted.
     *
     * @return array<int, float|null>
     */
    private function sfpThresholds(array $sfp, string $direction): array
    {
        $none = [null, null, null, null];
        $thresholds = [];

        foreach (['ErrThsdLow', 'WrngThsdLow', 'WrngThsdHigh', 'ErrThsdHigh'] as $name) {
            $value = $sfp['IFOTEC-SMI::ifoSFP' . $direction . 'Power' . $name] ?? null;
            if (! is_numeric($value) || (float) $value < self::OPTICAL_POWER_MIN_VALID) {
                return $none;
            }
            $thresholds[] = (float) $value;
        }

        if (count(array_filter($thresholds)) === 0) {
            return $none; // the agent reports 0 for absent thresholds
        }

        for ($i = 1; $i < count($thresholds); $i++) {
            if ($thresholds[$i] <= $thresholds[$i - 1]) {
                return $none; // not in strictly increasing order
            }
        }

        return $thresholds;
    }
}
