<?php

/*
 * Coriant.php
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
 * @package    LibreNMS
 * @link       https://www.librenms.org
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Eventlog;
use App\Models\MefInfo;
use App\Models\TnmsneInfo;
use App\Observers\ModuleModelObserver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Polling\OSPolling;
use SnmpQuery;

class Coriant extends \LibreNMS\OS implements OSPolling
{
    public function pollOS(DataStorageInterface $datastore): void
    {
        Log::info('TNMS-NBI-MIB: enmsNETable');

        /*
         * Coriant have done some SQL over SNMP, since we have to populate and update all the tables
         * before using it, we have to do ugly stuff
         */

        $c_list = [];
        ModuleModelObserver::observe(TnmsneInfo::class);

        $enmsNeTable = SnmpQuery::enumStrings()
            ->walk('TNMS-NBI-MIB::enmsNETable')
            ->throwIfConnectionError()
            ->valuesByIndex();

        foreach ($enmsNeTable as $index => $ne) {
            $ne = TnmsneInfo::firstOrNew(['device_id' => $this->getDeviceId(), 'neID' => $index], [
                'device_id' => $this->getDeviceId(),
                'neID' => $index,
                'neType' => $ne['TNMS-NBI-MIB::enmsNeType'] ?? '',
                'neName' => $ne['TNMS-NBI-MIB::enmsNeName'] ?? '',
                'neLocation' => $ne['TNMS-NBI-MIB::enmsNeLocation'] ?? '',
                'neAlarm' => $ne['TNMS-NBI-MIB::enmsNeAlarmSeverity'] ?? '',
                'neOpMode' => $ne['TNMS-NBI-MIB::enmsNeOperatingMode'] ?? '',
                'neOpState' => $ne['TNMS-NBI-MIB::enmsNeOpState'] ?? '',
            ]);

            if ($ne->isDirty()) {
                $ne->save();
                Eventlog::log("Coriant enmsNETable Hardware $ne->neType : $ne->neName ($index) at $ne->neLocation Discovered", $this->getDevice(), 'system');
            }
            $c_list[] = $index;
        }

        foreach (TnmsneInfo::where('device_id', $this->getDeviceId())->whereNotIn('neID', $c_list)->get() as $ne) {
            /** @var TnmsneInfo $ne */
            $ne->delete();
            Eventlog::log("Coriant enmsNETable Hardware $ne->neName at $ne->neLocation Removed", $this->getDevice(), 'system', Severity::Info, $ne->neID);
        }
    }

    /**
     * Coriant MEF-EVC is a bit strange: the MTU is sometimes set to 0
     */
    public function discoverMef(): ?Collection
    {
        return parent::discoverMef()?->each(fn (MefInfo $mef) => $mef->mefMTU = $mef->mefMTU === 0 ? 1600 : $mef->mefMTU);
    }

    public function pollMef(Collection $mefs): Collection
    {
        return parent::pollMef($mefs)->each(fn (MefInfo $mef) => $mef->mefMTU = $mef->mefMTU === 0 ? 1600 : $mef->mefMTU);
    }
}
