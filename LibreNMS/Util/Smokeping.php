<?php

/**
 * Smokeping.php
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
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Util;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use Illuminate\Support\Str;
use LibreNMS\Exceptions\RrdNotFoundException;

class Smokeping
{
    private $files;

    public function __construct(private readonly Device $device)
    {
    }

    public static function make(Device $device): static
    {
        return new static($device);
    }

    public function getFiles()
    {
        if (is_null($this->files) && LibrenmsConfig::has('smokeping.dir')) {
            $dir = $this->generateFileName();
            if (is_dir($dir) && is_readable($dir)) {
                foreach (array_diff(scandir($dir), ['.', '..']) as $file) {
                    if (stripos($file, '.rrd') !== false) {
                        if (str_contains($file, '~')) {
                            [$target, $slave] = explode('~', (string) $this->filenameToHostname($file));
                            $this->files['in'][$target][$slave] = $file;
                            $this->files['out'][$slave][$target] = $file;
                        } else {
                            $target = $this->filenameToHostname($file);
                            $this->files['in'][$target][LibrenmsConfig::get('own_hostname')] = $file;
                            $this->files['out'][LibrenmsConfig::get('own_hostname')][$target] = $file;
                        }
                    }
                }
            }
        }

        return $this->files;
    }

    public function findFiles()
    {
        $this->files = null;

        return $this->getFiles();
    }

    public function generateFileName($file = ''): string
    {
        if (LibrenmsConfig::get('smokeping.integration') === true) {
            return LibrenmsConfig::get('smokeping.dir') . '/' . ($this->device->type ?: 'Ungrouped') . '/' . $file;
        } else {
            return LibrenmsConfig::get('smokeping.dir') . '/' . $file;
        }
    }

    /**
     * Path to pass to rrdtool. When rrdcached is in use and the smokeping dir
     * is inside rrd_dir, the path is made relative because a remote rrdcached
     * daemon rejects absolute paths.
     */
    public function rrdFileName(string $file = ''): string
    {
        $path = $this->generateFileName($file);
        $rrd_dir = Str::finish(LibrenmsConfig::get('rrd_dir'), '/');

        if (LibrenmsConfig::get('rrdcached') && str_starts_with($path, '/') && ! str_starts_with($path, $rrd_dir)) {
            throw new RrdNotFoundException('Smokeping data directory must sit within the librenms rrd_dir where using rrdcached.  See https://docs.librenms.org/Extensions/Smokeping/#share-rrdcached-with-librenms for instructions on how to fix.');
        }

        return str_starts_with($path, $rrd_dir) ? substr($path, strlen($rrd_dir)) : $path;
    }

    public function otherGraphs($direction): array
    {
        $remote = $direction == 'in' ? 'src' : 'dest';
        $data = [];
        foreach ($this->getFiles()[$direction][$this->device->hostname] as $remote_host => $file) {
            if (Str::contains($file, '~')) {
                $device = \DeviceCache::getByHostname($remote_host);
                if (empty($device->device_id)) {
                    \Log::debug('Could not find smokeping slave device in LibreNMS', ['slave' => $remote_host]);
                    continue;
                }

                $data[] = [
                    'device' => $device,
                    'graph' => [
                        'type' => 'smokeping_' . $direction,
                        'device' => $this->device,
                        $remote => $device->device_id,
                    ],
                ];
            }
        }

        return $data;
    }

    public function hasGraphs(): bool
    {
        return $this->hasInGraph() || $this->hasOutGraph();
    }

    public function hasInGraph(): bool
    {
        return ! empty($this->getFiles()['in'][$this->device->hostname]);
    }

    public function hasOutGraph(): bool
    {
        return ! empty($this->getFiles()['out'][$this->device->hostname]);
    }

    private function filenameToHostname($name)
    {
        if (LibrenmsConfig::get('smokeping.integration') === true) {
            $name = str_replace('_', '.', $name);
        }

        return str_replace('.rrd', '', $name);
    }
}
