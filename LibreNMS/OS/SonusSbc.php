<?php

/**
 * SonusSbc.php
 *
 * Sonus SBC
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
 * @copyright  2026 Sofia El Khalifi
 * @author     Sofia El Khalifi <sofiaelkhalifi@netsf.fr>
 */

namespace LibreNMS\OS;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\Mempool;
use Illuminate\Support\Collection;
use App\Models\Processor;
use LibreNMS\Interfaces\Discovery\ProcessorDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\Oid;
use SnmpQuery;

class SonusSbc extends OS implements ProcessorDiscovery
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device);
        $this->discoverMempools();
    }

    /**
     * @return Collection<int, Mempool>
     */
    public function discoverMempools(): Collection
    {
        $deviceModel = DeviceCache::get($this->getDeviceId());
        /** @var Collection<int, Mempool> $mempools */
        $mempools = new Collection;
        $mempools_array = SnmpQuery::device($deviceModel)->walk('SONUS-SYSTEM-MIB::sonusSystemMemoryUtilCurrentStatisticsAverage')->table(1);
        $perc_base = SnmpQuery::device($deviceModel)->numeric()->translate('SONUS-SYSTEM-MIB::sonusSystemMemoryUtilCurrentStatisticsAverage');
        $size = 100;

        foreach ($mempools_array as $device_text => $data) {
            $value = $data['SONUS-SYSTEM-MIB::sonusSystemMemoryUtilCurrentStatisticsAverage'];

            if ($value != 0) {
                $mempools->push((new Mempool([
                    'mempool_index' => $device_text,
                    'mempool_type' => 'sonus-sbc',
                    'mempool_class' => 'system',
                    'mempool_descr' => 'Memory Utilization - ' . $device_text,
                    'mempool_perc_oid' => $perc_base . '.' . Oid::encodeString((string) $device_text),
                    'mempool_perc_warn' => 90,
                ]))->fillUsage(null, $size, null, $value));
            }
        }

        // Models without the Sonus memory table still report their memory through HOST-RESOURCES-MIB
        return $mempools->isNotEmpty() ? $mempools : parent::discoverMempools();
    }

    /**
     * @return Collection<int, Processor>
     */
    public function discoverProcessors(): Collection
    {
        $deviceModel = DeviceCache::get($this->getDeviceId());
        $data = SnmpQuery::device($deviceModel)->walk('SONUS-SYSTEM-MIB::sonusSystemCpuUtilCurrentStatisticsAverage')->table(2);
        $proc_base = SnmpQuery::device($deviceModel)->numeric()->translate('SONUS-SYSTEM-MIB::sonusSystemCpuUtilCurrentStatisticsAverage');
        /** @var Collection<int, Processor> $processors */
        $processors = new Collection;

        foreach ($data as $device_text => $cpus) {
            foreach ($cpus as $cpu => $values) {
                $processor_descr = 'CPU ' . $cpu . ' - ' . $device_text;
                $processor_type = 'sonus-fixed';

                $processors->push(new Processor([
                    'processor_type' => $processor_type,
                    'processor_oid' => $proc_base . '.' . Oid::encodeString((string) $device_text) . '.' . $cpu,
                    'processor_index' => $device_text . '.' . $cpu,
                    'processor_descr' => $processor_descr,
                    'processor_precision' => 1,
                    'processor_usage' => $values['SONUS-SYSTEM-MIB::sonusSystemCpuUtilCurrentStatisticsAverage'],
                ]));
            }
        }

        // Models without the Sonus CPU table still report their CPU through HOST-RESOURCES-MIB
        return $processors->isNotEmpty() ? $processors : parent::discoverProcessors();
    }
}
