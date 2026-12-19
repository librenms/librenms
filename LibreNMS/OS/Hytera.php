<?php

/**
 * Hytera.php
 *
 * Hytera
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

use Illuminate\Database\Eloquent\Collection;
use LibreNMS\OS;
use SnmpQuery;

class Hytera extends OS
{
    /**
     * Temperatures and voltages are floats in 4 raw bytes. The parent fetches strings
     * as ascii, which replaces unprintable bytes with dots, so fetch these here.
     */
    public function pollSensors(Collection $sensors): array
    {
        $floatSensors = $sensors->whereIn('sensor_class', ['temperature', 'voltage']);
        $values = parent::pollSensors($sensors->diff($floatSensors));

        if ($floatSensors->isEmpty()) {
            return $values;
        }

        $data = SnmpQuery::numeric()->get($floatSensors->pluck('sensor_oid')->unique()->values()->all())->throwIfConnectionError()->values();

        foreach ($floatSensors as $sensor) {
            $value = self::hexToFloat((string) ($data[$sensor->sensor_oid] ?? $data["$sensor->sensor_oid.0"] ?? ''), 2);
            if ($value !== null) {
                $values[$sensor->sensor_id] = $value;
            }
        }

        return $values;
    }

    /**
     * Convert a little-endian IEEE-754 float, sent as hex bytes or as 4 raw bytes, to a number with the given decimals.
     * Null when the input is not 4 bytes.
     */
    public static function hexToFloat(string $number, int $decimals): ?string
    {
        // only surrounding quotes, raw bytes can contain a quote
        if (strlen($number) !== 4 && strlen($number) >= 2 && $number[0] == '"' && $number[-1] == '"') {
            $number = substr($number, 1, -1);
        }

        $hex = str_replace(' ', '', $number);
        if (strlen($number) === 4) {
            $bytes = $number;
        } elseif (strlen($hex) === 8 && ctype_xdigit($hex)) {
            $bytes = (string) hex2bin($hex);
        } else {
            return null;
        }

        return number_format(unpack('g', $bytes)[1], $decimals, '.', '');
    }
}
