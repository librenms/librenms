<?php

/**
 * Availability.php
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
 * @copyright  2023 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Modules;

use App\Actions\Device\DeviceMtuTest;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\Time;

class Availability implements Module
{
    /**
     * @inheritDoc
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * The methods of the device that affect availability, only they are checked for it.
     *
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return array_values(array_filter(
            PollingMethodType::cases(),
            fn (PollingMethodType $type): bool => (bool) $device->pollingMethod($type)?->affects_availability,
        ));
    }

    public function shouldDiscover(OS $os): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function discover(OS $os): void
    {
    }

    /**
     * @inheritDoc
     */
    public function shouldPoll(OS $os): bool
    {
        return $os->getDevice()->polling()->hasAvailabilityCheck();
    }

    /**
     * @inheritDoc
     */
    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        if ($os->getMethodResults()->isAvailable(PollingMethodType::Icmp)) {
            $os->getDevice()->mtu_status = app(DeviceMtuTest::class)->execute($os->getDevice());
        }

        $os->enableGraph('availability');

        $device = $os->getDevice();
        $durations = LibrenmsConfig::get('graphing.availability');
        $percentages = \LibreNMS\Device\Availability::availabilities($device, $durations);
        $existing = $device->availability()->get()->keyBy('duration');

        foreach ($percentages as $duration => $percentage) {
            // update database with current calculation, only write rows that changed
            $avail = $existing->pull($duration) ?? new \App\Models\Availability(['device_id' => $device->device_id, 'duration' => $duration]);
            if (! $avail->exists || (float) $avail->availability_perc !== (float) $percentage) {
                $avail->availability_perc = $percentage;
                $avail->save();
            }

            // update rrd
            $datastore->put($os->getDeviceArray(), 'availability', [
                'name' => $duration,
                'rrd_def' => RrdDefinition::make()->addDataset('availability', 'GAUGE', 0, 100),
                'rrd_name' => ['availability', $duration],
            ], [
                'availability' => $percentage,
            ]);

            // output info
            $human_duration = Time::formatInterval($duration, parts: 1);
            \Log::info(str_pad($human_duration, 7) . ' : ' . $percentage . '%');
        }

        // cleanup durations no longer graphed
        if ($existing->isNotEmpty()) {
            $device->availability()->whereIn('availability_id', $existing->pluck('availability_id'))->delete();
        }
    }

    public function dataExists(Device $device): bool
    {
        return $device->availability()->exists();
    }

    /**
     * @inheritDoc
     */
    public function cleanup(Device $device): int
    {
        return $device->availability()->delete();
    }

    /**
     * @inheritDoc
     */
    public function dump(Device $device, string $type): ?array
    {
        if ($type === 'discovery') {
            return null;
        }

        return [
            'availability' => $device->availability()->orderBy('duration')
                ->get()->map->makeHidden(['availability_id', 'device_id']),
        ];
    }
}
