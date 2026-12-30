<?php

/*
 * Transceivers.php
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
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 * @package    LibreNMS
 * @link       http://librenms.org
 * @copyright  2024 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Modules;

use App\Models\Device;
use App\Models\Sensor;
use App\Models\Transceiver;
use App\Observers\ModuleModelObserver;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\Traits\RequiresPollingMethod;

class Transceivers implements Module
{
    use SyncsModels;
    use RequiresPollingMethod;

    public function dependencies(): array
    {
        return ['ports'];
    }

    /**
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    public function shouldDiscover(OS $os): bool
    {
        return $this->hasAvailableMethod($os) && $os instanceof TransceiverDiscovery;
    }

    public function shouldPoll(OS $os): bool
    {
        return false;
    }

    public function discover(OS $os): void
    {
        if ($os instanceof TransceiverDiscovery) {
            $discoveredTransceivers = $os->discoverTransceivers();

            // save transceivers
            ModuleModelObserver::observe(Transceiver::class);
            $replaced = $this->syncModels($os->getDevice(), 'transceivers', $discoveredTransceivers)
                ->filter(fn (Transceiver $transceiver): bool => $transceiver->wasChanged('serial') && $transceiver->serial && $transceiver->getPrevious()['serial'])
                ->map(fn (Transceiver $transceiver): string => (string) $transceiver->entity_physical_index)
                ->filter();

            // a replacement optic may not report all limits, do not keep the limits and value of the previous optic
            if ($replaced->isNotEmpty()) {
                $os->getDevice()->sensors()
                    ->where('group', 'transceiver')
                    ->whereIn('entPhysicalIndex', $replaced)
                    ->where('sensor_custom', 'No') // keep limits set by users
                    ->update(['sensor_custom' => 'Reset', 'sensor_current' => null] + array_fill_keys(Sensor::LIMITS, null));
                $os->getDevice()->unsetRelation('sensors');
            }
        }
    }

    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        // no polling
    }

    public function dataExists(Device $device): bool
    {
        return $device->transceivers()->exists();
    }

    public function cleanup(Device $device): int
    {
        return $device->transceivers()->delete();
    }

    public function dump(Device $device, string $type): ?array
    {
        if ($type === 'poller') {
            return null;
        }

        return [
            'transceivers' => $device->transceivers()->orderBy('index')
                ->leftJoin('ports', 'transceivers.port_id', 'ports.port_id')
                ->select(['transceivers.*', 'ifIndex'])
                    ->get()->map->makeHidden(['id', 'created_at', 'updated_at', 'device_id', 'port_id']),
        ];
    }
}
