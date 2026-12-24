<?php

/**
 * Oceanstor.php
 *
 * Huawei OceanStor / OceanStor Dorado storage arrays
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

namespace LibreNMS\OS;

use App\Models\Device;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Oceanstor extends OS implements OSDiscovery
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device);

        $type = SnmpQuery::get('ISM-STORAGE-SVC-MIB::deviceType.0')->value();
        if (! is_numeric($type)) {
            return;
        }

        $model = $this->modelName((int) $type);
        if ($model === null) {
            $device->hardware = "Huawei storage (type $type)";
        } elseif (str_starts_with($model, 'OceanProtect')) {
            $device->hardware = $model;
        } else {
            $device->hardware = "OceanStor $model";
        }
    }

    private function modelName(int $type): ?string
    {
        return match ($type) {
            0 => 'V1500',
            1 => 'V1800',
            2 => 'S2100',
            3 => 'S2300',
            4 => 'S5100',
            5 => 'S5300',
            6 => 'S5500',
            7 => 'S5600',
            8 => 'VIS',
            9 => 'S2600',
            10 => 'S6800E',
            11 => 'V1500N',
            12 => 'S2300E',
            13 => 'COMMON',
            15 => 'N8000',
            16 => 'S6900',
            17 => 'S3900',
            18 => 'S5500T',
            19 => 'S5600T',
            20 => 'S6800T',
            21 => 'S6900-M100',
            22 => 'S3900-M200',
            23 => 'S3900-M300',
            24 => 'S5900-M100',
            25 => 'S8100',
            26 => 'S5800T',
            27 => 'V1600N',
            28 => 'S5900-M200',
            29 => 'N8001',
            30 => 'S2600T',
            31 => 'S8000-I',
            32 => 'Dorado5100',
            33 => 'T3200',
            34 => 'T3500',
            35 => 'N8000-R710',
            36 => 'N8000-C2',
            40 => '8000-C2-SYMC',
            41 => 'VTL',
            42 => 'S2900',
            43 => 'S2200T',
            44 => 'Dorado2100_G2',
            45 => 'VIS 6000',
            46 => 'HVS85T',
            47 => 'HVS88T',
            48 => '9000',
            49 => 'T3200 G2',
            50 => 'T3500 G2',
            51 => 'T3200 G3',
            52 => 'T3500 G3',
            53 => 'S5700',
            54 => 'CE6800',
            55 => 'CE12800',
            56 => '18800F',
            57 => '18500',
            58 => '18800',
            60 => 'Dorado2100',
            61 => '6800 V3',
            62 => '6900 V3',
            63 => '5600 V3',
            64 => '5800 V3',
            65 => 'T3200 G3',
            66 => 'WUSHAN_SQL',
            67 => 'WUSHAN_HD',
            68 => '5500 V3',
            69 => '2600 V3',
            70 => '5300 V3',
            71 => '2800 V3',
            72 => '18500 V3',
            73 => '18800 V3',
            74 => 'High-Density Controller Enclosure',
            78 => '2200 V3',
            79 => '5100 V3',
            82 => '2600 V3 for Video',
            84 => '2600F V3',
            85 => '5500F V3',
            86 => '5600F V3',
            87 => '5800F V3',
            88 => '6800F V3',
            89 => '18500F V3',
            90 => '18800F V3',
            92 => '2800 V5',
            93 => '5300 V5',
            94 => '5300F V5',
            95 => '5500 V5',
            96 => '5500F V5',
            97 => '5600 V5',
            98 => '5600F V5',
            99 => '5800 V5',
            100 => '5800F V5',
            101 => '6800 V5',
            102 => '6800F V5',
            103 => '18500 V5',
            104 => '18500F V5',
            105 => '18800 V5',
            106 => '18800F V5',
            107 => '5500 V5 Elite',
            108 => '2100 V3',
            112 => '2200V3 Enhanced',
            113 => '2600V3 Enhanced',
            114 => '2600FV3 Enhanced',
            115 => '5300V5 Enhanced',
            116 => '5110 V5',
            117 => '5110F V5',
            118 => '5210 V5',
            119 => '5210F V5',
            120 => '5310 V5',
            121 => '5310F V5',
            122 => '5510 V5',
            123 => '5510F V5',
            124 => '5610 V5',
            125 => '5610F V5',
            126 => '5810 V5',
            127 => '5810F V5',
            128 => '6810 V5',
            129 => '6810F V5',
            130 => '18510 V5',
            131 => '18510F V5',
            132 => '18810 V5',
            133 => '18810F V5',
            134 => '5210 V5 Enhanced',
            135 => '5210F V5 Enhanced',
            139 => '5110 V5 Enhanced',
            140 => '5110F V5 Enhanced',
            141 => '2600 V5',
            401 => 'N5000',
            800 => 'VIS8200',
            801 => 'VIS8400',
            802 => 'VIS8600',
            803 => 'VIS8800',
            804 => 'Cloud Protector',
            805 => 'Dorado 5000',
            806 => 'Dorado 6000',
            807 => 'Dorado 18000',
            // Not in the vendor list, read from devices
            819 => 'Dorado 3000 V6',
            1205 => 'OceanProtect X6000',
            default => null,
        };
    }
}
