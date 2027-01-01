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

declare(strict_types=1);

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

        // codes from newer versions of ISM-STORAGE-SVC-MIB and provider/constants/storage_maps.go of github.com/Huawei/csm
        $device->hardware = match (SnmpQuery::get('ISM-STORAGE-SVC-MIB::deviceType.0')->value()) {
            '61' => 'OceanStor 6800 V3',
            '62' => 'OceanStor 6900 V3',
            '63' => 'OceanStor 5600 V3',
            '64' => 'OceanStor 5800 V3',
            '68' => 'OceanStor 5500 V3',
            '69' => 'OceanStor 2600 V3',
            '70' => 'OceanStor 5300 V3',
            '71' => 'OceanStor 2800 V3',
            '72' => 'OceanStor 18500 V3',
            '73' => 'OceanStor 18800 V3',
            '78' => 'OceanStor 2200 V3',
            '79' => 'OceanStor 5100 V3',
            '84' => 'OceanStor 2600F V3',
            '85' => 'OceanStor 5500F V3',
            '86' => 'OceanStor 5600F V3',
            '87' => 'OceanStor 5800F V3',
            '88' => 'OceanStor 6800F V3',
            '89' => 'OceanStor 18500F V3',
            '90' => 'OceanStor 18800F V3',
            '92' => 'OceanStor 2800 V5',
            '93' => 'OceanStor 5300 V5',
            '94' => 'OceanStor 5300F V5',
            '95' => 'OceanStor 5500 V5',
            '96' => 'OceanStor 5500F V5',
            '97' => 'OceanStor 5600 V5',
            '98' => 'OceanStor 5600F V5',
            '99' => 'OceanStor 5800 V5',
            '100' => 'OceanStor 5800F V5',
            '101' => 'OceanStor 6800 V5',
            '102' => 'OceanStor 6800F V5',
            '103' => 'OceanStor 18500 V5',
            '104' => 'OceanStor 18500F V5',
            '105' => 'OceanStor 18800 V5',
            '106' => 'OceanStor 18800F V5',
            '107' => 'OceanStor 5500 V5 Elite',
            '108' => 'OceanStor 2100 V3',
            '112' => 'OceanStor 2200 V3 Enhanced',
            '113' => 'OceanStor 2600 V3 Enhanced',
            '114' => 'OceanStor 2600F V3 Enhanced',
            '115' => 'OceanStor 5300 V5 Enhanced',
            '116' => 'OceanStor 5110 V5',
            '117' => 'OceanStor 5110F V5',
            '118' => 'OceanStor 5210 V5',
            '119' => 'OceanStor 5210F V5',
            '120' => 'OceanStor 5310 V5',
            '121' => 'OceanStor 5310F V5',
            '122' => 'OceanStor 5510 V5',
            '123' => 'OceanStor 5510F V5',
            '124' => 'OceanStor 5610 V5',
            '125' => 'OceanStor 5610F V5',
            '126' => 'OceanStor 5810 V5',
            '127' => 'OceanStor 5810F V5',
            '128' => 'OceanStor 6810 V5',
            '129' => 'OceanStor 6810F V5',
            '130' => 'OceanStor 18510 V5',
            '131' => 'OceanStor 18510F V5',
            '132' => 'OceanStor 18810 V5',
            '133' => 'OceanStor 18810F V5',
            '134' => 'OceanStor 5210 V5 Enhanced',
            '135' => 'OceanStor 5210F V5 Enhanced',
            '139' => 'OceanStor 5110 V5 Enhanced',
            '140' => 'OceanStor 5110F V5 Enhanced',
            '141' => 'OceanStor 2600 V5',
            '805' => 'OceanStor Dorado 5000 V3',
            '806' => 'OceanStor Dorado 6000 V3',
            '807' => 'OceanStor Dorado 18000 V3',
            '810' => 'OceanStor Dorado 3000 V3',
            '811', '812', '821' => 'OceanStor Dorado 5000 V6',
            '813', '814', '822' => 'OceanStor Dorado 6000 V6',
            '815', '816', '823' => 'OceanStor Dorado 8000 V6',
            '817', '818', '824' => 'OceanStor Dorado 18000 V6',
            '819' => 'OceanStor Dorado 3000 V6',
            '825' => 'OceanStor Dorado 5300 V6',
            '826' => 'OceanStor Dorado 5500 V6',
            '827' => 'OceanStor Dorado 5600 V6',
            '828' => 'OceanStor Dorado 5800 V6',
            '829' => 'OceanStor Dorado 6800 V6',
            '830' => 'OceanStor Dorado 18500 V6',
            '831' => 'OceanStor Dorado 18800 V6',
            '832' => 'OceanStor Dorado 18800K V6',
            '1205' => 'OceanProtect X6000',
            default => null,
        };
    }
}
