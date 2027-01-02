<?php

/**
 * Dxmos.php
 *
 * XKL DXM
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use SnmpQuery;

class Dxmos extends OS
{
    /**
     * In PHP because the value is calculated from a mantissa and an exponent.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('host-side-ber', SensorType::Ber)]
    protected function discoverBerSensors(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::walk('XKL-MIB::xklWaveHostSideRxBERTable')->throwIfConnectionError()->valuesByIndex() as $index => $row) {
            // status 2 is not present
            if (($row['XKL-MIB::xklWaveHostSideRxBERWaveStatus'] ?? 2) == 2 || empty($row['XKL-MIB::xklWaveHostSideRxBERPreFECCurrentMantissa']) || ! isset($row['XKL-MIB::xklWaveHostSideRxBERPreFECCurrentExponent'])) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Ber->value,
                'sensor_oid' => ".1.3.6.1.4.1.21150.1.1.39.1.7.$index",
                'sensor_index' => "xklWaveHostSideRxBERPreFECCurrentMantissa.$index",
                'sensor_type' => 'xkl',
                'sensor_descr' => "{$row['XKL-MIB::xklWaveHostSideRxBERWaveDescr']} RX Pre-FEC BER",
                'sensor_current' => $row['XKL-MIB::xklWaveHostSideRxBERPreFECCurrentMantissa'] / 100 * 10 ** (int) $row['XKL-MIB::xklWaveHostSideRxBERPreFECCurrentExponent'],
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
            ]));
        }

        foreach (SnmpQuery::walk('XKL-MIB::xklWaveHostSideTxBERTable')->throwIfConnectionError()->valuesByIndex() as $index => $row) {
            // status 2 is not present
            if (($row['XKL-MIB::xklWaveHostSideTxBERWaveStatus'] ?? 2) == 2 || empty($row['XKL-MIB::xklWaveHostSideTxBERPreFECCurrentMantissa']) || ! isset($row['XKL-MIB::xklWaveHostSideTxBERPreFECCurrentExponent'])) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Ber->value,
                'sensor_oid' => ".1.3.6.1.4.1.21150.1.1.43.1.8.$index",
                'sensor_index' => "xklWaveHostSideTxBERPreFECCurrentMantissa.$index",
                'sensor_type' => 'xkl',
                'sensor_descr' => "{$row['XKL-MIB::xklWaveHostSideTxBERWaveDescr']} Tx Pre-FEC BER",
                'sensor_current' => $row['XKL-MIB::xklWaveHostSideTxBERPreFECCurrentMantissa'] / 100 * 10 ** (int) $row['XKL-MIB::xklWaveHostSideTxBERPreFECCurrentExponent'],
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
            ]));
        }

        return $sensors;
    }

    /**
     * BER is a mantissa (times 100) and an exponent, read both from the table of the sensor
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);
        $ber = $sensors->where('sensor_class', 'ber');

        if ($ber->isNotEmpty()) {
            $data = SnmpQuery::walk(['XKL-MIB::xklWaveHostSideRxBERTable', 'XKL-MIB::xklWaveHostSideTxBERTable'])->valuesByIndex();

            foreach ($ber as $sensor) {
                if (preg_match('/^xklWaveHostSide([RT]x)BERPreFECCurrentMantissa\.(.+)$/', (string) $sensor->sensor_index, $matches)) {
                    $mantissa = $data[$matches[2]]["XKL-MIB::xklWaveHostSide{$matches[1]}BERPreFECCurrentMantissa"] ?? null;
                    $exponent = $data[$matches[2]]["XKL-MIB::xklWaveHostSide{$matches[1]}BERPreFECCurrentExponent"] ?? null;

                    if (is_numeric($mantissa) && is_numeric($exponent)) {
                        $values[$sensor->sensor_id] = $mantissa / 100 * 10 ** (int) $exponent;
                    }
                }
            }
        }

        return $values;
    }
}
