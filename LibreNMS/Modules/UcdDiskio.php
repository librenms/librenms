<?php

/*
 * UcdDiskio.php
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
 * @copyright  2025 Peca Nesovanovic
 * @author     Peca Nesovanovic <peca.nesovanovic@sattrakt.com>
 */

namespace LibreNMS\Modules;

use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DiskIo;
use App\Observers\ModuleModelObserver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Traits\RequiresPollingMethod;
use SnmpQuery;

class UcdDiskio implements Module
{
    use SyncsModels;
    use RequiresPollingMethod;

    /**
     * @inheritDoc
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    /**
     * @inheritDoc
     */
    public function discover(OS $os): void
    {
        $this->collectAndSyncDisks($os->getDevice());
    }

    /**
     * @inheritDoc
     */
    public function poll(OS $os, WriteInterface $datastore): void
    {
        $device = $os->getDevice();
        $rrdDefinition = RrdDefinition::make()
            ->addDataset('read', 'DERIVE', 0, 125000000000)
            ->addDataset('written', 'DERIVE', 0, 125000000000)
            ->addDataset('reads', 'DERIVE', 0, 125000000000)
            ->addDataset('writes', 'DERIVE', 0, 125000000000);

        foreach ($this->collectAndSyncDisks($device) as $sample) {
            $metric = new MetricIdentity('ucd_diskio', [
                'hostname' => $device->hostname,
                'descr' => $sample['name'],
            ]);

            $datastore->write($metric->measurement, $sample['fields'], $metric->tags, [
                'metric' => $metric,
                'rrd_def' => $rrdDefinition,
                'device' => $device,
            ]);
        }
    }

    /**
     * @inheritDoc
     */
    public function dataExists(Device $device): bool
    {
        return $device->diskIo()->exists();
    }

    /**
     * @inheritDoc
     */
    public function cleanup(Device $device): int
    {
        return $device->diskIo()->delete();
    }

    /**
     * @inheritDoc
     */
    public function dump(Device $device, string $type): ?array
    {
        return [
            'disks' => $device->diskIo()
                ->orderBy('diskio_descr')
                ->get()->map->makeHidden(['diskio_id', 'device_id']),
        ];
    }

    /**
     * @return list<array{name: string, fields: array{read: ?string, written: ?string, reads: ?string, writes: ?string}}>
     */
    private function collectAndSyncDisks(Device $device): array
    {
        $rows = SnmpQuery::walk('UCD-DISKIO-MIB::diskIOTable')->table(1);
        $ignoredDiskPatterns = LibrenmsConfig::getCombined($device->os, 'bad_disk_regexp');
        $disks = new Collection;
        $samples = [];

        foreach ($rows as $row) {
            if (! isset($row['UCD-DISKIO-MIB::diskIOIndex'], $row['UCD-DISKIO-MIB::diskIODevice'])) {
                continue;
            }

            $bytesRead = $row['UCD-DISKIO-MIB::diskIONReadX']
                ?? $row['UCD-DISKIO-MIB::diskIONRead']
                ?? null;
            $bytesWritten = $row['UCD-DISKIO-MIB::diskIONWrittenX']
                ?? $row['UCD-DISKIO-MIB::diskIONWritten']
                ?? null;
            if ($this->isDiskIgnored($row['UCD-DISKIO-MIB::diskIODevice'], $ignoredDiskPatterns)
                || ($bytesRead <= 0 && $bytesWritten <= 0)) {
                Log::info('Skip Disk: ' . $row['UCD-DISKIO-MIB::diskIODevice']);

                continue;
            }

            $disks->push(new DiskIo([
                'diskio_index' => $row['UCD-DISKIO-MIB::diskIOIndex'],
                'diskio_descr' => $row['UCD-DISKIO-MIB::diskIODevice'],
            ]));

            $samples[] = [
                'name' => $row['UCD-DISKIO-MIB::diskIODevice'],
                'fields' => [
                    'read' => $bytesRead,
                    'written' => $bytesWritten,
                    'reads' => $row['UCD-DISKIO-MIB::diskIOReads'] ?? null,
                    'writes' => $row['UCD-DISKIO-MIB::diskIOWrites'] ?? null,
                ],
            ];
        }

        ModuleModelObserver::observe(DiskIo::class);
        $this->syncModels($device, 'diskIo', $disks);

        return $samples;
    }

    /**
     * @param  array<array-key, string>  $patterns
     */
    private function isDiskIgnored(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern . 'i', $name)) {
                Log::debug("Ignored Disk: $name (matched: $pattern)");

                return true;
            }
        }

        return false;
    }
}
