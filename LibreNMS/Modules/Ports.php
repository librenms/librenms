<?php

/**
 * Ports.php
 *
 * Interface discovery and polling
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

use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use App\Models\PortGroup;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\DataSourceUnavailable;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\Interfaces\Polling\PortDataSource;
use LibreNMS\OS;
use LibreNMS\Polling\Method\PollingMethodRegistry;
use LibreNMS\Ports\PortFilter;
use LibreNMS\Ports\PortMatcher;
use LibreNMS\Ports\PortRecorder;
use LibreNMS\Ports\PortSample;
use LibreNMS\RRD\PortRrd;
use LibreNMS\RRD\RrdNaming;
use LibreNMS\Traits\RequiresPollingMethod;

class Ports implements Module
{
    use RequiresPollingMethod;
    use SyncsModels;

    /**
     * @return string[]
     */
    public function dependencies(): array
    {
        return [];
    }

    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp, ...app(PollingMethodRegistry::class)->providing(PortDataSource::class)];
    }

    public function discover(OS $os): void
    {
        $source = $this->portDataSource($os);
        if (! $source instanceof PortDataSource) {
            return;
        }

        try {
            $discovered = $source->discoverPorts();
        } catch (DataSourceUnavailable $dataSourceUnavailable) {
            Log::warning('Device did not answer, ports were not updated: ' . $dataSourceUnavailable->getMessage());

            return;
        }
        $this->syncPorts($os->getDevice(), $discovered);
    }

    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        $device = $os->getDevice();
        $ports = $device->ports()->isValid()->with('statistics')->get()->keyBy('ifIndex');
        if ($ports->isEmpty()) {
            return;
        }

        $time = now()->timestamp;
        try {
            $samples = $this->portDataSource($os)?->pollPorts($ports) ?? [];
        } catch (DataSourceUnavailable $dataSourceUnavailable) {
            Log::warning('Device did not answer, ports were not polled: ' . $dataSourceUnavailable->getMessage());

            return;
        }
        $matcher = new PortMatcher($device, $ports);
        // Wait for discovery to associate an interface that replaced a port.
        $samples = array_filter(
            array_intersect_key($samples, $ports->all()),
            fn (PortSample $sample, int $index): bool => $matcher->matchesPort($ports[$index], $sample),
            ARRAY_FILTER_USE_BOTH,
        );
        foreach ($samples as $index => $sample) {
            $sample->ifSpeed = $this->portSpeed($device, $ports[$index]->ifName ?? '', $sample->ifSpeed);
        }
        foreach (new PortRecorder($device, $datastore)->record($ports, $samples, $time) as $port) {
            $this->tunePortRrd($device, $port);
        }
    }

    public function dataExists(Device $device): bool
    {
        return $device->ports()->isNotDeleted()->exists();
    }

    public function cleanup(Device $device): int
    {
        return $device->ports()->isNotDeleted()->update(['deleted' => true]);
    }

    /** @return array<string, mixed> */
    public function dump(Device $device, string $type): array
    {
        $ports = $device->ports()->toBase()
            ->leftJoin('ports_statistics', 'ports_statistics.port_id', '=', 'ports.port_id')
            ->orderBy('ports.ifIndex')->orderBy('ports.ifDescr')->orderBy('ports.ifName')
            ->get()
            ->map(fn ($row) => Arr::except((array) $row, ['device_id', 'port_id', 'poll_time', 'poll_period', 'ifVrf']));

        return $ports->isEmpty() ? [] : ['ports' => $ports->all()];
    }

    /** @param Collection<array-key, Port> $discovered */
    private function syncPorts(Device $device, Collection $discovered): void
    {
        [$named, $unnamed] = $discovered->keyBy('ifIndex')->partition(PortMatcher::hasName(...));
        if ($named->isEmpty()) {
            return;
        }

        $faster = DB::transaction(function () use ($device, $named, $unnamed): array {
            Device::whereKey($device->device_id)->lockForUpdate()->firstOrFail(['device_id']);
            // Live ports last, so the matcher prefers them.
            $existing = $device->ports()->orderByDesc('deleted')->orderBy('port_id')->get();
            $filter = new PortFilter($device->os);
            $matcher = new PortMatcher($device, $existing);
            $interfaces = $named->filter($filter->accepts(...))->map($matcher->resolveNames(...))->all();

            $models = new Collection;
            foreach ($matcher->match($interfaces) as $index => $match) {
                $names = $interfaces[$index];
                if (! $match && $filter->excludeUnmappable && ! $matcher->canAssociate($names)) {
                    continue;
                }
                $port = $named[$index]->fill($names);
                $speed = $this->portSpeed($device, $names['ifName'], $port->ifSpeed);
                if ($speed !== null) {
                    $port->ifSpeed = $speed;
                }
                if ($match) {
                    // Polling owns the link status of known ports.
                    unset($port->ifOperStatus, $port->ifAdminStatus);
                    // deleted is a 0/1 column; ints keep it out of the dirty check when unchanged.
                    $port->fill(['port_id' => $match->port_id, 'deleted' => 0]);
                }
                $models->push($port);
            }
            // Retire the other live ports, except those at the index of an interface that reported no name.
            $kept = $existing->keyBy('ifIndex')->intersectByKeys($unnamed)->concat($models)->pluck('port_id')->filter();
            foreach ($existing->where('deleted', false)->except($kept->all()) as $port) {
                $models->push(new Port(['port_id' => $port->port_id, 'deleted' => 1]));
            }

            // Every stored port given to the sync has a model, so none is deleted.
            $synced = $this->syncModels($device, 'ports', $models, $existing->whereIn('port_id', $models->pluck('port_id')));

            return $this->finalizePorts($device, $synced);
        });

        foreach ($faster as $port) {
            $this->tunePortRrd($device, $port);
        }
    }

    /**
     * Log link changes, describe the ports and add new ones to the default group.
     *
     * @param  Collection<array-key, Port>  $ports
     * @return list<Port> The ports that became faster
     */
    private function finalizePorts(Device $device, Collection $ports): array
    {
        $groupId = LibrenmsConfig::get('ports.default_group');
        $group = $groupId ? PortGroup::find($groupId) : null;
        $root = realpath(LibrenmsConfig::get('install_dir'));
        $file = (string) realpath("$root/" . LibrenmsConfig::get('ports.description_parser'));
        $parser = str_starts_with($file, "$root/includes/") && str_ends_with($file, '.php') ? include $file : null;
        $faster = [];
        foreach ($ports as $port) {
            if ($port->deleted) {
                continue;
            }
            if ($port->wasRecentlyCreated) {
                $group?->ports()->attach($port->port_id);
            } else {
                $previous = $port->getPrevious();
                foreach (['ifSpeed', 'ifDuplex'] as $field) {
                    if ($port->wasChanged($field)) {
                        Eventlog::log("$field: " . ($previous[$field] ?? 'NULL') . ' -> ' . $port->getRawOriginal($field), $device, 'interface', Severity::Notice, $port->port_id);
                    }
                }
                if ($port->wasChanged('ifSpeed') && $port->ifSpeed > ($previous['ifSpeed'] ?? 0)) {
                    $faster[] = $port;
                }
            }
            // Custom parsers can read the assigned port ID.
            $this->parsePortDescription($device, $port, $parser);
            $port->save();
        }

        return $faster;
    }

    private function parsePortDescription(Device $device, Port $port, mixed $parser): void
    {
        if (is_callable($parser)) {
            $parsed = app()->call($parser, [
                'ifAlias' => $port->ifAlias ?? '', 'ifAlias_override' => $device->getAttrib("ifName:$port->ifName"),
                'ifIndex' => $port->ifIndex, 'ifName' => $port->ifName,
                'port_id' => $port->port_id, 'device' => $device,
            ]);
            foreach (['type', 'descr', 'circuit', 'speed', 'notes'] as $key) {
                $port->{"port_descr_$key"} = $parsed[$key] ?? null;
            }
        }
        $port->port_descr_speed = $device->getAttrib("port_descr_speed:$port->ifName", $port->port_descr_speed);
    }

    /** The link speed in bits per second, honoring a configured override. */
    private function portSpeed(Device $device, string $ifName, ?int $speed): ?int
    {
        $speed = $device->getAttrib("ifSpeed:$ifName", $speed);

        return is_numeric($speed) ? (int) $speed : null;
    }

    /** Cap the port RRD at the link speed to drop counter spikes. */
    private function tunePortRrd(Device $device, Port $port): void
    {
        $setting = $device->getAttrib('ifName_tune:' . $port->ifName)
            ?? $device->getAttrib('override_rrdtool_tune') ?? LibrenmsConfig::get('ports.rrd_tune');
        if (filter_var($setting, FILTER_VALIDATE_BOOL)) {
            Rrd::tune(RrdNaming::name($device->hostname, RrdNaming::portName($port->port_id)), PortRrd::tuneLimits((int) $port->ifSpeed));
        }
    }

    private function portDataSource(OS $os): ?PortDataSource
    {
        $device = $os->getDevice();
        // Use the same configured method for inventory and counters, even when its probe fails.
        foreach ($this->pollingMethods($device) as $method) {
            if ($device->polling()->isEnabled($method)) {
                return $os->dataSource($method, PortDataSource::class);
            }
        }

        return null;
    }
}
