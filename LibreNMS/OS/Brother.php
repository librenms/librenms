<?php

/**
 * Brother.php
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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use SnmpQuery;

class Brother extends Shared\Printer implements OSDiscovery
{
    private const string MAINTENANCE_OID = '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.8.0';

    /**
     * Codes of the brInfoMaintenance records with the remaining life of a consumable, in hundredths of a percent.
     * Laser printers use 6f-72 or a1-a4 for the toner, inkjets for the ink.
     */
    private const array MAINTENANCE_LIFE = [
        '6f' => 'Black %s',
        '70' => 'Cyan %s',
        '71' => 'Magenta %s',
        '72' => 'Yellow %s',
        'a1' => 'Black %s',
        'a2' => 'Cyan %s',
        'a3' => 'Magenta %s',
        'a4' => 'Yellow %s',
        '41' => 'Drum Unit',
        '80' => 'Black Drum Unit',
        '79' => 'Cyan Drum Unit',
        '7a' => 'Magenta Drum Unit',
        '7b' => 'Yellow Drum Unit',
        '69' => 'Belt Unit',
        '6a' => 'Fuser Unit',
        '6b' => 'Laser Unit',
        '6c' => 'Paper Feeding Kit MP',
        '6d' => 'Paper Feeding Kit 1',
    ];

    public function discoverOS(Device $device): void
    {
        $data = snmp_get_multi($this->getDeviceArray(), [
            'brmDNSPrinterName.0', // Brother HL-2070N series
            'brInfoSerialNumber.0', // 000A5J431816
            'brpsFirmwareDescription.0', // Firmware Ver.1.33 (06.07.21)
            'brieee1284id.0', // MFG:Brother;CMD:HBP,PJL,PCL,PCLXL,POSTSCRIPT;MDL:MFC-8440;CLS:PRINTER;
        ], '-OQUs', 'BROTHER-MIB');

        $device->serial = $data[0]['brInfoSerialNumber'] ?? null;

        if (isset($data[0]['brmDNSPrinterName'])) {
            $device->hardware = str_replace(['Brother ', ' series'], '', $data[0]['brmDNSPrinterName']);
        } elseif (isset($data[0]['brieee1284id'])) {
            preg_match('/MDL:([^;]+)/', $data[0]['brieee1284id'], $matches);
            $device->hardware = $matches[1] ?? null;
        }

        if (isset($data[0]['brpsFirmwareDescription'])) {
            preg_match('/Ver\.([^ ]+)/', $data[0]['brpsFirmwareDescription'], $matches);
            $device->version = $matches[1] ?? null;
        }
    }

    /**
     * Remaining life of the consumables. Printer-MIB reports most of them as -3, some remaining.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Percent)]
    protected function discoverMaintenanceSensors(): Collection
    {
        $sensors = new Collection;
        $values = self::maintenanceValues(SnmpQuery::get('BROTHER-MIB::brInfoMaintenance.0')->throwIfConnectionError()->value());
        if (empty($values)) {
            return $sensors;
        }

        // prtMarkerMarkTech inkjetAqueous(12), inkjetSolid(13), inkjetOther(14)
        $supply = in_array(SnmpQuery::get('Printer-MIB::prtMarkerMarkTech.1.1')->value(), ['12', '13', '14']) ? 'Ink' : 'Toner';

        foreach (self::MAINTENANCE_LIFE as $code => $descr) {
            $descr = sprintf($descr, $supply);
            // a1-a4 hold the same values as 6f-72 on other models, keep one of each colour
            if (! isset($values[$code]) || $sensors->contains('sensor_descr', $descr)) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Percent->value,
                'sensor_oid' => self::MAINTENANCE_OID,
                'sensor_index' => $code,
                'sensor_type' => 'brother',
                'sensor_descr' => $descr,
                'sensor_divisor' => 100,
                'sensor_current' => $values[$code] / 100,
                'sensor_limit_low' => 5,
                'sensor_limit_low_warn' => 10,
            ]));
        }

        return $sensors;
    }

    /**
     * The values of the brInfoMaintenance sensors are records of the same binary string,
     * which the generic polling reads as ascii.
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        $maintenance = $sensors->where('sensor_oid', self::MAINTENANCE_OID);
        $values = parent::pollSensors($sensors->where('sensor_oid', '!=', self::MAINTENANCE_OID));

        if ($maintenance->isNotEmpty()) {
            $records = self::maintenanceValues(SnmpQuery::get('BROTHER-MIB::brInfoMaintenance.0')->throwIfConnectionError()->value());
            foreach ($maintenance as $sensor) {
                if (isset($records[$sensor->sensor_index])) {
                    $values[$sensor->sensor_id] = $records[$sensor->sensor_index];
                }
            }
        }

        return $values;
    }

    /**
     * brInfoMaintenance is a list of records: a code, 0x01, the length of the value and the value, ended by 0xff.
     * Only 4 byte values are read, older models use 2 bytes with another meaning.
     *
     * @return array<string, int>
     */
    private static function maintenanceValues(?string $raw): array
    {
        $raw = (string) $raw;
        // net-snmp prints the string in hex, as it is not printable
        $hex = strtolower(preg_match('/^[\da-f\s]+$/i', $raw) ? (string) preg_replace('/\s+/', '', $raw) : bin2hex($raw));

        $values = [];
        $offset = 0;
        while (strlen($hex) >= $offset + 6) {
            $code = substr($hex, $offset, 2);
            $length = (int) hexdec(substr($hex, $offset + 4, 2));
            $value = substr($hex, $offset + 6, $length * 2);
            if ($code == 'ff' || strlen($value) != $length * 2) {
                break;
            }

            if ($length == 4) {
                $values[$code] = (int) hexdec($value);
            }
            $offset += 6 + $length * 2;
        }

        return $values;
    }
}
