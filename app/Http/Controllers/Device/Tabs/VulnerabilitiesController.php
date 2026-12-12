<?php

/**
 * VulnerabilitiesController.php
 *
 * Device tab listing the known CVEs affecting the device's software version.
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
 * @copyright  2026 LibreNMS Contributors
 */

namespace App\Http\Controllers\Device\Tabs;

use App\Models\Cve;
use App\Models\Device;
use App\Services\Nvd\DeviceVulnerabilityScanner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\UI\DeviceTab;

class VulnerabilitiesController implements DeviceTab
{
    public function visible(Device $device): bool
    {
        // Require the vulnerability permission (admins and global-read get it automatically).
        if (Gate::denies('vulnerability.view')) {
            return false;
        }

        // Show the tab when the OS can be CVE-scanned, or findings already exist.
        return DeviceVulnerabilityScanner::cpeForDevice($device) !== null
            || $device->cves()->exists();
    }

    public function slug(): string
    {
        return 'vulnerabilities';
    }

    public function icon(): string
    {
        return 'fa-shield';
    }

    public function name(): string
    {
        return __('Vulnerabilities');
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Device $device, Request $request): array
    {
        // Device access is enforced by the device page; also require the vulnerability permission.
        abort_if(Gate::denies('vulnerability.view'), 403);

        $request->validate(Cve::filterValidationRules());

        return [
            'filterFields' => Cve::filterFieldDefinitions(),
            'filter' => $request->array('filter'),
            'has_mapping' => DeviceVulnerabilityScanner::cpeForDevice($device) !== null,
        ];
    }
}
