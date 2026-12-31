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
    /**
     * The model comes from the device ID, because the user can change the mDNS name.
     * The version comes from the ROM version, because the firmware description can hold only its first letter.
     *
     * Example values:
     * brieee1284id: MFG:Brother;CMD:HBP,PJL,PCL,PCLXL,POSTSCRIPT;MDL:MFC-8440;CLS:PRINTER;
     * brmDNSPrinterName: Brother HL-2070N series
     * brInfoSerialNumber: 000A5J431816
     * brInfoDeviceRomVersion: ZJ2606120536
     * brInfoDeviceSubRomVersion: 1.60
     * brpsFirmwareDescription: Firmware Ver.1.33 (06.07.21)
     */
    public function discoverOS(Device $device): void
    {
        $response = SnmpQuery::get([
            'BROTHER-MIB::brieee1284id.0',
            'BROTHER-MIB::brmDNSPrinterName.0',
            'BROTHER-MIB::brInfoSerialNumber.0',
            'BROTHER-MIB::brInfoDeviceRomVersion.0',
            'BROTHER-MIB::brInfoDeviceSubRomVersion.0',
            'BROTHER-MIB::brpsFirmwareDescription.0',
        ]);

        $device->serial = $response->value('BROTHER-MIB::brInfoSerialNumber.0') ?: null;

        $model = trim($this->parseDeviceId($response->value('BROTHER-MIB::brieee1284id.0'))['MDL'] ?? '')
            ?: $response->value('BROTHER-MIB::brmDNSPrinterName.0');
        $device->hardware = str_replace(['Brother ', ' series'], '', $model) ?: null;

        if (preg_match('/^([A-Z]+)\d{6,}/', $response->value('BROTHER-MIB::brInfoDeviceRomVersion.0'), $matches)) {
            $subVersion = trim($response->value('BROTHER-MIB::brInfoDeviceSubRomVersion.0'));
            $device->version = $subVersion === '' ? $matches[1] : "$matches[1] / $subVersion";
        } elseif (preg_match('/Ver\.([^ ]+)/', $response->value('BROTHER-MIB::brpsFirmwareDescription.0'), $matches)) {
            $device->version = $matches[1];
        }
    }
}
