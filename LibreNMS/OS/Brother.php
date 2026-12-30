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
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use SnmpQuery;

class Brother extends Shared\Printer implements OSDiscovery
{
    public function discoverOS(Device $device): void
    {
        $response = SnmpQuery::get([
            'BROTHER-MIB::brieee1284id.0', // MFG:Brother;CMD:HBP,PJL,PCL,PCLXL,POSTSCRIPT;MDL:MFC-8440;CLS:PRINTER;
            'BROTHER-MIB::brmDNSPrinterName.0', // Brother HL-2070N series, the user can change it
            'BROTHER-MIB::brInfoSerialNumber.0', // 000A5J431816
            'BROTHER-MIB::brInfoDeviceRomVersion.0', // ZJ2606120536
            'BROTHER-MIB::brpsFirmwareDescription.0', // Firmware Ver.1.33 (06.07.21)
        ]);

        $device->serial = $response->value('BROTHER-MIB::brInfoSerialNumber.0') ?: null;

        $model = $this->parseDeviceId($response->value('BROTHER-MIB::brieee1284id.0'))['MDL']
            ?? $response->value('BROTHER-MIB::brmDNSPrinterName.0');
        $device->hardware = str_replace(['Brother ', ' series'], '', $model) ?: null;

        // the firmware description can hold only the first letter of the version
        if (preg_match('/^([A-Z]+)\d{6,}/', $response->value('BROTHER-MIB::brInfoDeviceRomVersion.0'), $matches)
            || preg_match('/Ver\.([^ ]+)/', $response->value('BROTHER-MIB::brpsFirmwareDescription.0'), $matches)) {
            $device->version = $matches[1];
        }
    }
}
