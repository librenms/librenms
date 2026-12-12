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
    private ?array $portIfIndexes = null;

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

        [$device->hardware] = explode(' : ', $device->sysDescr, 2);
    }

    /**
     * @return Collection<Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        $transceivers = new Collection;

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

    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        $statusOids = [];
        foreach ($sensors->where('sensor_type', 'ifotecSfp') as $sensor) {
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

    private function powerStatusOid(string $sensorOid): ?string
    {
        $prefix = '.1.3.6.1.4.1.21362.101.5.1.1.';
        if (! str_starts_with($sensorOid, $prefix)) {
            return null;
        }

        $parts = explode('.', substr($sensorOid, strlen($prefix)));
        if (count($parts) !== 3) {
            return null;
        }

        [$column, $sysIndex, $sfpIndex] = $parts;
        $statusColumn = match ((int) $column) {
            10 => 15,
            16 => 21,
            default => null,
        };

        return $statusColumn === null ? null : "$prefix$statusColumn.$sysIndex.$sfpIndex";
    }

    /**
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

        foreach ($table[$sysIndex] ?? [] as $tempIndex => $temp) {
            $sensors->push(new Sensor([
                'poller_type' => 'snmp',
                'sensor_class' => 'temperature',
                'sensor_oid' => ".1.3.6.1.4.1.21362.101.2.1.1.5.$sysIndex.$tempIndex",
                'sensor_index' => $temp['IFOTEC-SMI::ifoTempName'] ?? $tempIndex,
                'sensor_type' => 'ifotecSensor',
                'sensor_descr' => $temp['IFOTEC-SMI::ifoTempDescr'] ?? "Temperature $tempIndex",
                'sensor_divisor' => 10,
                'sensor_multiplier' => 1,
                'sensor_limit_low' => (float) ($temp['IFOTEC-SMI::ifoTempLowThldAlarm'] ?? 0),
                'sensor_limit_low_warn' => (float) ($temp['IFOTEC-SMI::ifoTempLowThldWarning'] ?? 0),
                'sensor_limit_warn' => (float) ($temp['IFOTEC-SMI::ifoTempHighThldWarning'] ?? 0),
                'sensor_limit' => (float) ($temp['IFOTEC-SMI::ifoTempHighThldAlarm'] ?? 0),
                'sensor_current' => (float) ($temp['IFOTEC-SMI::ifoTempValue'] ?? 0),
                'entPhysicalIndex' => (int) ($temp['IFOTEC-SMI::ifoTempEntPhysicalIndex'] ?? 0) ?: null,
            ]));
        }

        return $sensors;
    }

    /**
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
                $minusInfinity = is_numeric($value) && (float) $value < -1000.0;
                $unknown = ! is_numeric($value)
                    || self::isNoData($sfp['IFOTEC-SMI::ifoSFP' . $prefix . 'PowerStatus'] ?? null)
                    || ($minusInfinity && $prefix === 'tx');

                if ($unknown) {
                    continue;
                }

                [$limitLow, $limitLowWarn, $limitWarn, $limitHigh] = $this->sfpThresholds($sfp, $prefix);

                $sensors->push(new Sensor([
                    'poller_type' => 'snmp',
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.21362.101.5.1.1.$valueColumn.$sysIndex.$sfpIndex",
                    'sensor_index' => "ifoSFP{$prefix}PowerVal.$sfpIndex",
                    'sensor_type' => 'ifotecSfp',
                    'sensor_descr' => "$ifName Transceiver $label Power",
                    'sensor_divisor' => 10,
                    'sensor_multiplier' => 1,
                    'sensor_limit_low' => $limitLow,
                    'sensor_limit_low_warn' => $limitLowWarn,
                    'sensor_limit_warn' => $limitWarn,
                    'sensor_limit' => $limitHigh,
                    'sensor_current' => $minusInfinity ? (is_numeric($limitLow) ? (float) $limitLow - 3.0 : -40.0) : (float) $value,
                    'user_func' => 'ifotecOpticalPower',
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]));
            }
        }

        return $sensors;
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ifotec-sfp-state', SensorType::State)]
    protected function discoverSfpStateSensors(): Collection
    {
        $stateSensors = new Collection;
        $sysIndex = $this->sysProductIndex();
        $yesNo = [1 => ['yes', 0], 2 => ['no', 3]];
        $dataStatus = [
            1 => ['noData', 3], 2 => ['ok', 0], 3 => ['warning', 1], 4 => ['warningLowThreshold', 1],
            5 => ['warningHighThreshold', 1], 6 => ['error', 2], 7 => ['errorLowThreshold', 2],
            8 => ['errorHighThreshold', 2], 9 => ['errorWrongData', 2], 10 => ['errorLowDataOverflow', 2],
            11 => ['errorHighDataOverflow', 2],
        ];
        $sensors = [
            ['ifoSFPisPlugged', 4, 'ifoSFPisPlugged', 'Presence', $yesNo],
            ['ifoSFPrxSignalDetect', 7, 'ifoSFPrxSignalDetect', 'Receive Signal', $yesNo],
            ['ifoSFPAlarmeOptStatus', 9, 'ifoDataStatus', 'Optical Alarm', $dataStatus],
            ['ifoSFPrxPowerStatus', 15, 'ifoDataStatus', 'Receive Power Status', $dataStatus],
            ['ifoSFPtxPowerStatus', 21, 'ifoDataStatus', 'Transmit Power Status', $dataStatus],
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
                    'sensor_oid' => ".1.3.6.1.4.1.21362.101.5.1.1.$column.$sysIndex.$sfpIndex",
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

    private static function isNoData(mixed $status): bool
    {
        return $status === 'noData' || (is_numeric($status) && (int) $status === 1);
    }

    private function isYes(mixed $value): bool
    {
        return $value === 'yes' || (is_numeric($value) && (int) $value === 1);
    }

    /**
     * @param  array<string, mixed>  $sfp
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
     * @param  array<string, mixed>  $sfp
     */
    private function sfpConnector(array $sfp): ?string
    {
        $connectors = [1 => 'undefined', 2 => 'SC', 3 => 'LC', 4 => 'RJ45', 5 => 'DAC'];
        $connector = $sfp['IFOTEC-SMI::ifoSFPConnectorType'] ?? null;

        if (is_numeric($connector)) {
            return $connectors[(int) $connector] ?? null;
        }

        foreach ($connectors as $name) {
            if (is_string($connector) && strcasecmp($name, $connector) === 0) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @return array<int, float|null>
     * @param  array<string, mixed>  $sfp
     */
    private function sfpThresholds(array $sfp, string $direction): array
    {
        $none = [null, null, null, null];
        $thresholds = [];

        foreach (['ErrThsdLow', 'WrngThsdLow', 'WrngThsdHigh', 'ErrThsdHigh'] as $name) {
            $value = $sfp['IFOTEC-SMI::ifoSFP' . $direction . 'Power' . $name] ?? null;
            if (! is_numeric($value) || (float) $value < -1000.0) {
                return $none;
            }
            $thresholds[] = (float) $value;
        }

        if (count(array_filter($thresholds)) === 0) {
            return $none;
        }

        for ($i = 1; $i < count($thresholds); $i++) {
            if ($thresholds[$i] <= $thresholds[$i - 1]) {
                return $none;
            }
        }

        return $thresholds;
    }
}
