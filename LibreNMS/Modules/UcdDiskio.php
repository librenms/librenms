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

    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    /**
     * @inheritDoc
     */
    public function discover(OS $os): void
    {
        $this->collectAndSyncDisks($os);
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

        foreach ($this->collectAndSyncDisks($os) as $sample) {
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
     * @return list<array{name: string, fields: array{read: ?string, written: ?string, reads: ?string, writes: ?string}}>
     */
    private function collectAndSyncDisks(OS $os): array
    {
        $oids = SnmpQuery::walk('UCD-DISKIO-MIB::diskIOTable')->table(1);
        $disks = new Collection;
        $samples = [];

        foreach ($oids as $diskData) {
            if (! isset($diskData['UCD-DISKIO-MIB::diskIOIndex'], $diskData['UCD-DISKIO-MIB::diskIODevice'])) {
                continue;
            }

            $bytesRead = $diskData['UCD-DISKIO-MIB::diskIONReadX'] ?? $diskData['UCD-DISKIO-MIB::diskIONRead'] ?? null;
            $bytesWritten = $diskData['UCD-DISKIO-MIB::diskIONWrittenX'] ?? $diskData['UCD-DISKIO-MIB::diskIONWritten'] ?? null;
            if (! $this->valid_disk($os, $diskData['UCD-DISKIO-MIB::diskIODevice']) || ($bytesRead <= 0 && $bytesWritten <= 0)) {
                Log::info('Skip Disk: ' . $diskData['UCD-DISKIO-MIB::diskIODevice']);

                continue;
            }

            $disks->push(new DiskIo([
                'diskio_index' => $diskData['UCD-DISKIO-MIB::diskIOIndex'],
                'diskio_descr' => $diskData['UCD-DISKIO-MIB::diskIODevice'],
            ]));

            $samples[] = [
                'name' => $diskData['UCD-DISKIO-MIB::diskIODevice'],
                'fields' => [
                    'read' => $bytesRead,
                    'written' => $bytesWritten,
                    'reads' => $diskData['UCD-DISKIO-MIB::diskIOReads'] ?? null,
                    'writes' => $diskData['UCD-DISKIO-MIB::diskIOWrites'] ?? null,
                ],
            ];
        }

        ModuleModelObserver::observe(DiskIo::class);
        $this->syncModels($os->getDevice(), 'diskIo', $disks);

        return $samples;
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

    private function valid_disk($os, $disk): bool
    {
        foreach (LibrenmsConfig::getCombined($os->getDevice()->os, 'bad_disk_regexp') as $bir) {
            if (preg_match($bir . 'i', (string) $disk)) {
                Log::debug('Ignored Disk: ' . $disk . ' (matched: ' . $bir . ')');

                return false;
            }
        }

        return true;
    }
}
