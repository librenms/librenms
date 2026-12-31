<?php

/*
 * Printer.php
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

namespace LibreNMS\OS\Shared;

use App\Models\Device;
use App\Models\Sensor;
use App\Models\StateTranslation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\Enum\SnmpQuickPrint;
use LibreNMS\Enum\SnmpStringOutput;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class Printer extends \LibreNMS\OS
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device); // yaml

        $device->serial = $device->serial ?? $this->getSerial() ?: null;
    }

    protected function getSerial(): string|false|null
    {
        return snmp_get($this->getDeviceArray(), 'prtGeneralSerialNumber.1', '-Oqv', 'Printer-MIB');
    }

    protected function parseDeviceId($data): array
    {
        $vars = [];
        foreach (explode(';', (string) $data) as $pair) {
            if (! Str::contains($pair, ':')) {
                continue;
            }

            [$key, $value] = explode(':', $pair);
            $vars[trim($key)] = $value;
        }

        return $vars;
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('printer-status', SensorType::State)]
    protected function discoverPrinterStatusSensors(): Collection
    {
        $sensors = new Collection;

        $status = SnmpQuery::get('HOST-RESOURCES-MIB::hrDeviceStatus.1')->throwIfConnectionError()->value();
        if (is_numeric($status)) {
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::State->value,
                'sensor_oid' => '.1.3.6.1.2.1.25.3.2.1.5.1',
                'sensor_index' => 0,
                'sensor_type' => 'hrDeviceStatus',
                'sensor_descr' => 'Printer Device Status',
                'sensor_current' => $status,
                'entPhysicalIndex' => 0,
            ])->withStates([
                StateTranslation::define('Unknown', 1, Severity::Unknown),
                StateTranslation::define('Running', 2, Severity::Ok),
                StateTranslation::define('Warning', 3, Severity::Warning),
                StateTranslation::define('Testing', 4, Severity::Ok),
                StateTranslation::define('Down', 5, Severity::Error),
            ]));
        }

        $errorState = $this->fetchErrorState();
        if ($errorState !== '') {
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::State->value,
                'sensor_oid' => '.1.3.6.1.2.1.25.3.5.1.2.1',
                'sensor_index' => 0,
                'sensor_type' => 'hrPrinterDetectedErrorState',
                'sensor_descr' => 'Printer Error Status',
                'sensor_current' => $this->parseErrorState($errorState),
                'entPhysicalIndex' => 0,
            ])->withStates([
                StateTranslation::define('Normal', 0, Severity::Ok),
                StateTranslation::define('Paper Low', 1, Severity::Warning),
                StateTranslation::define('No Paper', 2, Severity::Error),
                StateTranslation::define('Toner Low', 3, Severity::Warning),
                StateTranslation::define('No Toner', 4, Severity::Error),
                StateTranslation::define('Door Open', 5, Severity::Error),
                StateTranslation::define('Jammed', 6, Severity::Error),
                StateTranslation::define('Offline', 7, Severity::Error),
                StateTranslation::define('Service Needed', 8, Severity::Error),
                StateTranslation::define('Warning, multiple issues', 9, Severity::Warning),
                StateTranslation::define('Critical, multiple issues', 10, Severity::Error),
            ]));
        }

        return $sensors;
    }

    /**
     * Counters of the first marker only, others mostly duplicate it
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('printer-marker', SensorType::Count)]
    protected function discoverMarkerSensors(): Collection
    {
        $sensors = new Collection;
        $markers = SnmpQuery::enumStrings()->walk('Printer-MIB::prtMarkerTable')->throwIfConnectionError()->valuesByIndex();
        if (empty($markers)) {
            return $sensors;
        }

        $index = array_key_first($markers);
        $marker = $markers[$index];
        $unit = $marker['Printer-MIB::prtMarkerCounterUnit'] ?? '?';

        if (is_numeric($marker['Printer-MIB::prtMarkerLifeCount'] ?? null)) {
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Count->value,
                'sensor_oid' => ".1.3.6.1.2.1.43.10.2.1.4.$index",
                'sensor_index' => 'prtMarkerLifeCount',
                'sensor_type' => $this->getName(),
                'sensor_descr' => "Life time $unit",
                'sensor_current' => $marker['Printer-MIB::prtMarkerLifeCount'],
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
            ]));
        }

        if (is_numeric($marker['Printer-MIB::prtMarkerPowerOnCount'] ?? null)) {
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Count->value,
                'sensor_oid' => ".1.3.6.1.2.1.43.10.2.1.5.$index",
                'sensor_index' => 'prtMarkerPowerOnCount',
                'sensor_type' => $this->getName(),
                'sensor_descr' => ucfirst($unit) . ' since powered on',
                'sensor_current' => $marker['Printer-MIB::prtMarkerPowerOnCount'],
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
            ]));
        }

        return $sensors;
    }

    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        foreach ($sensors->where('sensor_class', 'state')->where('sensor_type', 'hrPrinterDetectedErrorState') as $sensor) {
            $values[$sensor->sensor_id] = $this->parseErrorState($this->fetchErrorState());
        }

        return $values;
    }

    /**
     * Always as hex, a single byte such as 0x40 (no paper) is a printable character
     */
    private function fetchErrorState(): string
    {
        return SnmpQuery::options(new SnmpQueryOptions(
            printUnits: false,
            stringFormat: SnmpStringOutput::Hex,
            quickPrint: SnmpQuickPrint::Equals,
        ))->get('HOST-RESOURCES-MIB::hrPrinterDetectedErrorState.1')->throwIfConnectionError()->value();
    }

    /**
     * hrPrinterDetectedErrorState is a bit string, translate it to one state, multiple issues are a warning or critical
     */
    private function parseErrorState(string $errorState): int
    {
        $bits = StringHelpers::bitsToIndices($errorState);

        if (count($bits) > 1) {
            // 1 (paper low) and 3 (toner low) are warnings, bits above 8 are not reliable
            return array_intersect($bits, [2, 4, 5, 6, 7, 8]) ? 10 : 9;
        }

        return in_array($bits[0] ?? 0, range(1, 8)) ? $bits[0] : 0;
    }
}
