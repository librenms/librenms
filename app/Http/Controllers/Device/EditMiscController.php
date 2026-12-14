<?php

/**
 * EditMiscController.php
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Http\Controllers\Device;

use App\Facades\LibrenmsConfig;
use App\Http\Requests\UpdateDeviceMiscRequest;
use App\Models\Device;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;

class EditMiscController
{
    use AuthorizesRequests;

    public function index(Device $device): View
    {
        $this->authorize('update', $device);

        return view('device.edit.misc', [
            'device' => $device,
            'override_Oxidized_disable' => $device->getAttrib('override_Oxidized_disable'),
            'override_fdb_neighbors' => $device->getAttrib('override_fdb_neighbors'),
            'global_fdb_neighbors' => (bool) LibrenmsConfig::get('discovery.fdb_neighbors', true),
            'override_device_ssh_port' => $device->getAttrib('override_device_ssh_port'),
            'override_device_telnet_port' => $device->getAttrib('override_device_telnet_port'),
            'override_device_http_port' => $device->getAttrib('override_device_http_port'),
        ]);
    }

    public function update(UpdateDeviceMiscRequest $request, Device $device): RedirectResponse
    {
        $this->authorize('update', $device);

        $this->updateAttribute($device, 'override_Oxidized_disable', $request->validated('override_Oxidized_disable'));
        $fdbNeighbors = $request->validated('fdb_neighbors');
        if ($fdbNeighbors === 'clear') {
            $device->forgetAttrib('override_fdb_neighbors');
        } else {
            $device->setAttrib('override_fdb_neighbors', $fdbNeighbors);
        }
        $this->updateAttribute($device, 'override_device_ssh_port', $request->validated('override_device_ssh_port'));
        $this->updateAttribute($device, 'override_device_telnet_port', $request->validated('override_device_telnet_port'));
        $this->updateAttribute($device, 'override_device_http_port', $request->validated('override_device_http_port'));

        toast()->success(__('Device record updated'));

        return response()->redirectToRoute('device.edit.misc', ['device' => $device->device_id]);
    }

    private function updateAttribute(Device $device, string $attrib, mixed $value): void
    {
        if ($value === true) {
            $device->setAttrib($attrib, 'true');
        } elseif ($value === null || $value === '' || $value === false) {
            $device->forgetAttrib($attrib);
        } else {
            $device->setAttrib($attrib, (string) $value);
        }
    }
}
