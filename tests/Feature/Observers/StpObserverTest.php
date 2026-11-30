<?php

/**
 * StpObserverTest.php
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
 * @copyright  2026 INODE64
 * @author     INODE64 <ffelix@inode64.com>
 */

namespace LibreNMS\Tests\Feature\Observers;

use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Stp;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;

final class StpObserverTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testDecreasingTimerWithoutTopChangeDoesNotLog(): void
    {
        $device = Device::factory()->create();
        /** @var Stp $stp */
        $stp = Stp::factory()->create([
            'device_id' => $device->device_id,
            'timeSinceTopologyChange' => '2145200',
            'topChanges' => 3,
        ]);

        // Agents such as FS/Ruijie FSOS implement dot1dStpTimeSinceTopologyChange as a countdown:
        // the timer keeps decreasing on every poll while the topology is stable (topChanges unchanged).
        $stp->update(['timeSinceTopologyChange' => '2144900']);

        $this->assertFalse(
            Eventlog::where('device_id', $device->device_id)->where('type', 'stp')->exists(),
            'A decreasing topology timer must not log a topology change when topChanges is unchanged.'
        );
    }

    public function testIncreasingTopChangesLogsTopologyChange(): void
    {
        $device = Device::factory()->create();
        /** @var Stp $stp */
        $stp = Stp::factory()->create([
            'device_id' => $device->device_id,
            'timeSinceTopologyChange' => '2145200',
            'topChanges' => 3,
        ]);

        $stp->update([
            'timeSinceTopologyChange' => '50',
            'topChanges' => 4,
        ]);

        $this->assertTrue(
            Eventlog::where('device_id', $device->device_id)
                ->where('type', 'stp')
                ->where('message', 'like', 'STP topology changed after:%')
                ->exists(),
            'An increase in topChanges must log a topology change.'
        );
    }

    public function testPollWithoutTopChangesKeepsTheStoredCounter(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        /** @var Stp $stp */
        $stp = Stp::factory()->create([
            'device_id' => $device->device_id,
            'timeSinceTopologyChange' => '2145200',
            'topChanges' => 3,
        ]);
        $deviceArray = $device->toArray();
        $os = OS::make($deviceArray);

        // One poll where the agent omits the counter, then one where it returns it unchanged.
        foreach ([[], ['BRIDGE-MIB::dot1dStpTopChanges.0' => '3']] as $counter) {
            $this->fakeStpPoll(['BRIDGE-MIB::dot1dStpTimeSinceTopologyChange.0' => '214550000'] + $counter);
            $os->pollStpInstances(collect([$stp]))->each->save();
            $this->assertSame(3, (int) $stp->fresh()->topChanges);
        }

        $this->assertFalse(
            Eventlog::where('device_id', $device->device_id)
                ->where('type', 'stp')
                ->where('message', 'like', 'STP topology changed after:%')
                ->exists(),
            'A poll that omits dot1dStpTopChanges must not make the next poll log a topology change.'
        );
    }

    /**
     * @param  array<string, string>  $values
     */
    private function fakeStpPoll(array $values): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('context', 'enumStrings')->andReturnSelf();
        $query->shouldReceive('get')->andReturn(new SnmpResponse($values));
        $this->app->instance(SnmpQueryBuilder::class, $query);
    }
}
