<?php

/**
 * Ospfv3.php
 *
 * Poll OSPFV3-MIB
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
 * @copyright  2025 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Ospfv3Area;
use App\Models\Ospfv3Instance;
use App\Models\Ospfv3Nbr;
use App\Models\Ospfv3Port;
use App\Observers\ModuleModelObserver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Models\Keyable;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Traits\RequiresPollingMethod;
use LibreNMS\Util\IP;
use LibreNMS\Util\IPv4;
use SnmpQuery;

class Ospfv3 implements Module
{
    use SyncsModels;
    use RequiresPollingMethod;

    /**
     * @inheritDoc
     */
    public function dependencies(): array
    {
        return ['ports', 'vrf'];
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
        ModuleModelObserver::observe(Ospfv3Instance::class, 'Processes');
        $instances = new Collection;
        foreach ($os->getDevice()->getVrfContexts() as $context_name) {
            // Check for instance data
            $ospf_group = SnmpQuery::context($context_name)
                ->hideMib()->enumStrings()
                ->walk('OSPFV3-MIB::ospfv3GeneralGroup')->valuesByIndex()[0] ?? [];

            if (empty($ospf_group['ospfv3RouterId'])) {
                continue; // invalid data, try next vrf
            }

            // record instance data
            $ospf_group['router_id'] = IPv4::isValid($ospf_group['ospfv3RouterId']) ? $ospf_group['ospfv3RouterId'] : long2ip($ospf_group['ospfv3RouterId']);

            if ($ospf_group['router_id'] === '0.0.0.0') {
                continue; //rfc5340 says this should not be used as a router ID
            }

            $instances->push(Ospfv3Instance::updateOrCreate([
                'device_id' => $os->getDeviceId(),
                'context_name' => $context_name,
            ], $ospf_group));
        }

        if ($instances->isEmpty()) {
            return;
        }

        $this->syncVrfContextModels($os->getDevice(), 'ospfv3Instances', $instances);
        Log::info(' (Total processes: ' . $instances->count() . ')');

        ModuleModelObserver::observe(Ospfv3Area::class, 'Areas');
        $ospf_areas = $instances->map(fn (Ospfv3Instance $instance) => SnmpQuery::context($instance->context_name)
            ->hideMib()->enumStrings()
            ->walk('OSPFV3-MIB::ospfv3AreaTable')
            ->mapTable(fn ($ospf_area, $ospfv3AreaId): Ospfv3Area => $this->createArea($ospfv3AreaId, $instance, $ospf_area)))->flatten(); // flatten one level

        $ospf_areas = $this->syncVrfContextModels($os->getDevice(), 'ospfv3Areas', $ospf_areas);
        Log::info(' (Total areas: ' . $ospf_areas->count() . ')');

        ModuleModelObserver::observe(Ospfv3Port::class, 'Ports');
        $ospf_ports = $instances->map(fn (Ospfv3Instance $instance) => SnmpQuery::context($instance->context_name)
            ->hideMib()->enumStrings()
            ->walk('OSPFV3-MIB::ospfv3IfTable')
            ->mapTable(fn ($ospf_port, $ospfv3IfIndex, $ospfv3IfInstId): Ospfv3Port => $this->createPort($ospfv3IfIndex, $ospfv3IfInstId, $instance, $ospf_areas, $ospf_port)))->flatten(); // flatten one level

        $this->syncVrfContextModels($os->getDevice(), 'ospfv3Ports', $ospf_ports);
        Log::info(' (Total ports: ' . $ospf_ports->count() . ')');

        ModuleModelObserver::observe(Ospfv3Nbr::class, 'Neighbors');
        $ospf_neighbors = $instances->map(fn (Ospfv3Instance $instance) => SnmpQuery::context($instance->context_name)
            ->hideMib()->enumStrings()
            ->walk('OSPFV3-MIB::ospfv3NbrTable')
            ->mapTable(fn ($ospf_nbr, $ospfv3NbrIfIndex, $ospfv3NbrIfInstId, $ospfv3NbrRtrId): Ospfv3Nbr => $this->createNeighbor($ospfv3NbrIfIndex, $ospfv3NbrIfInstId, $ospfv3NbrRtrId, $instance, $ospf_nbr)))->flatten(); // flatten one level

        $this->syncVrfContextModels($os->getDevice(), 'ospfv3Nbrs', $ospf_neighbors);
        Log::info(' (Total neighbors: ' . $ospf_neighbors->count() . ')');
    }

    /**
     * @inheritDoc
     */
    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        $device = $os->getDevice();
        $instances = $device->ospfv3Instances->whereIn('context_name', $device->getVrfContexts());

        if ($instances->isEmpty()) {
            return;
        }

        // go through each instance (unique context) and fetch values displayed in ui
        ModuleModelObserver::observe(Ospfv3Instance::class, 'Instances');
        $instances->each(function (Ospfv3Instance $instance): void {
            $instanceValues = SnmpQuery::context($instance->context_name)->enumStrings()->get([
                'OSPFV3-MIB::ospfv3AdminStatus.0',
                'OSPFV3-MIB::ospfv3AreaBdrRtrStatus.0',
                'OSPFV3-MIB::ospfv3ASBdrRtrStatus.0',
            ]);
            $instance->ospfv3AdminStatus = $instanceValues->value('OSPFV3-MIB::ospfv3AdminStatus');
            $instance->ospfv3AreaBdrRtrStatus = $instanceValues->value('OSPFV3-MIB::ospfv3AreaBdrRtrStatus');
            $instance->ospfv3ASBdrRtrStatus = $instanceValues->value('OSPFV3-MIB::ospfv3ASBdrRtrStatus');
            $instance->save();
        });
        ModuleModelObserver::done();

        // Areas
        ModuleModelObserver::observe(Ospfv3Area::class, 'Areas');
        $ospf_areas = $instances->map(fn (Ospfv3Instance $instance) => SnmpQuery::context($instance->context_name)
            ->hideMib()->walk([
                'OSPFV3-MIB::ospfv3AreaScopeLsaCount',
            ])->mapTable(fn ($ospf_area, $ospfv3AreaId): Ospfv3Area =>
                // create new without full data
                $this->createArea($ospfv3AreaId, $instance, $ospf_area)))->flatten();

        // fill data in new areas
        $this->fillNew($device->ospfv3Areas, $ospf_areas, $this->fetchAndFillArea(...));
        $ospf_areas = $this->syncVrfContextModels($device, 'ospfv3Areas', $ospf_areas);
        ModuleModelObserver::done();

        // Ports
        ModuleModelObserver::observe(Ospfv3Port::class, 'Ports');
        $ospf_ports = $instances->map(fn (Ospfv3Instance $instance) => SnmpQuery::context($instance->context_name)
            ->hideMib()->enumStrings()
            ->walk([
                'OSPFV3-MIB::ospfv3IfAdminStatus',
                'OSPFV3-MIB::ospfv3IfState',
                'OSPFV3-MIB::ospfv3IfType',
                'OSPFV3-MIB::ospfv3IfMetricValue',
                'OSPFV3-MIB::ospfv3IfAreaId',
            ])->mapTable(fn ($ospf_port, $ospfv3IfIndex, $ospfv3IfInstId): Ospfv3Port => $this->createPort($ospfv3IfIndex, $ospfv3IfInstId, $instance, $ospf_areas, $ospf_port)))->flatten();

        $this->fillNew($device->ospfv3Ports, $ospf_ports, $this->fetchAndFillPort(...));
        $this->syncVrfContextModels($device, 'ospfv3Ports', $ospf_ports);
        ModuleModelObserver::done();

        // Neighbors
        ModuleModelObserver::observe(Ospfv3Nbr::class, 'Neighbors');
        $ospf_neighbors = $instances->map(fn (Ospfv3Instance $instance) => SnmpQuery::context($instance->context_name)
            ->hideMib()->enumStrings()
            ->walk([
                'OSPFV3-MIB::ospfv3NbrState',
                'OSPFV3-MIB::ospfv3NbrAddress',
            ])->mapTable(fn ($ospf_nbr, $ospfv3NbrIfIndex, $ospfv3NbrIfInstId, $ospfv3NbrRtrId): Ospfv3Nbr => $this->createNeighbor($ospfv3NbrIfIndex, $ospfv3NbrIfInstId, $ospfv3NbrRtrId, $instance, $ospf_nbr)))->flatten();

        $this->fillNew($device->ospfv3Nbrs, $ospf_neighbors, $this->fetchAndFillNeighbor(...));
        $this->syncVrfContextModels($device, 'ospfv3Nbrs', $ospf_neighbors);
        ModuleModelObserver::done();

        // Create device-wide statistics RRD
        $rrd_def = RrdDefinition::make()
            ->addDataset('instances', 'GAUGE', 0, 1000000)
            ->addDataset('areas', 'GAUGE', 0, 1000000)
            ->addDataset('ports', 'GAUGE', 0, 1000000)
            ->addDataset('neighbours', 'GAUGE', 0, 1000000);

        $fields = [
            'instances' => $instances->count(),
            'areas' => $ospf_areas->count(),
            'ports' => $ospf_ports->count(),
            'neighbours' => $ospf_neighbors->count(),
        ];

        $datastore->put($os->getDeviceArray(), 'ospfv3-statistics', ['rrd_def' => $rrd_def], $fields);
    }

    public function dataExists(Device $device): bool
    {
        return $device->ospfv3Ports()->exists()
            || $device->ospfv3Nbrs()->exists()
            || $device->ospfv3Areas()->exists()
            || $device->ospfv3Instances()->exists();
    }

    /**
     * @inheritDoc
     */
    public function cleanup(Device $device): int
    {
        $deleted = $device->ospfv3Ports()->delete();
        $deleted += $device->ospfv3Nbrs()->delete();
        $deleted += $device->ospfv3Areas()->delete();
        $deleted += $device->ospfv3Instances()->delete();

        return $deleted;
    }

    /**
     * @inheritDoc
     */
    public function dump(Device $device, string $type): ?array
    {
        return [
            'ospfv3_ports' => $device->ospfv3Ports()
                ->leftJoin('ports', 'ospfv3_ports.port_id', 'ports.port_id')
                ->select(['ospfv3_ports.*', 'ifIndex'])
                ->orderBy('ospfv3IfInstId')->orderBy('ospfv3IfIndex')->orderBy('context_name')
                ->get()->map->makeHidden(['id', 'device_id', 'port_id', 'ospfv3_instance_id', 'ospfv3_area_id']),
            'ospfv3_instances' => $device->ospfv3Instances()
                ->orderBy('context_name')
                ->get()->map->makeHidden(['id', 'device_id']),
            'ospfv3_areas' => $device->ospfv3Areas()
                ->orderBy('ospfv3AreaId')->orderBy('context_name')
                ->get()->map->makeHidden(['id', 'device_id', 'ospfv3_instance_id']),
            'ospfv3_nbrs' => $device->ospfv3Nbrs()
                ->orderBy('ospfv3NbrIfIndex')->orderBy('ospfv3NbrIfInstId')
                ->orderBy('ospfv3NbrRtrId')->orderBy('context_name')
                ->get()->map->makeHidden(['id', 'device_id', 'ospfv3_instance_id', 'port_id']),
        ];
    }

    /**
     * @param  array<string, mixed>  $ospf_nbr
     */
    protected function parseNeighborAddress(array $ospf_nbr): IP|string
    {
        if (empty($ospf_nbr['ospfv3NbrAddress'])) {
            return '';
        }

        $ip_raw = $ospf_nbr['ospfv3NbrAddress'];

        return IP::fromHexString($ip_raw, true)
            ?? IP::parse($ip_raw, true)
            ?? $ip_raw;
    }

    /**
     * Fill full data only for models that do not exist in the database yet
     *
     * @template T of Keyable
     *
     * @param  Collection<int, T>  $existing
     * @param  Collection<int, T>  $models
     * @param  callable(T): void  $fill
     */
    private function fillNew(Collection $existing, Collection $models, callable $fill): void
    {
        $existing_keys = $existing->map(fn (Keyable $model): int|string => $model->getCompositeKey())->flip();

        $models->reject(fn (Keyable $model) => $existing_keys->has($model->getCompositeKey()))
            ->each(fn ($model) => $fill($model));
    }

    /**
     * create a new area model if $data is null fetch values with individual gets
     */
    private function createArea(int $ospfv3AreaId, Ospfv3Instance $instance, array $data): Ospfv3Area
    {
        $ospf_area = new Ospfv3Area($data);
        $ospf_area->device_id = $instance->device_id;
        $ospf_area->ospfv3_instance_id = $instance->id;
        $ospf_area->context_name = $instance->context_name;
        $ospf_area->ospfv3AreaId = $ospfv3AreaId;

        return $ospf_area;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createPort(int $ospfv3IfIndex, int $ospfv3IfInstId, Ospfv3Instance $instance, Collection $ospf_areas, array $data): Ospfv3Port
    {
        $ospf_port = new Ospfv3Port($data);
        $ospf_port->ospfv3IfIndex = $ospfv3IfIndex;
        $ospf_port->ospfv3IfInstId = $ospfv3IfInstId;
        $ospf_port->ospfv3_instance_id = $instance->id;
        $ospf_port->device_id = $instance->device_id;
        $ospf_port->context_name = $instance->context_name;

        // only search for port during discovery
        if (count($data) > 5) {
            $ospf_port->port_id = (int) PortCache::getIdFromIfIndex($ospfv3IfIndex, $instance->device_id);
        }

        if (array_key_exists('ospfv3IfDesignatedRouter', $data)) {
            $ospf_port->ospfv3IfDesignatedRouter = long2ip($data['ospfv3IfDesignatedRouter']);
        }
        if (array_key_exists('ospfv3IfBackupDesignatedRouter', $data)) {
            $ospf_port->ospfv3IfBackupDesignatedRouter = long2ip($data['ospfv3IfBackupDesignatedRouter']);
        }

        $ospf_port->ospfv3_area_id = $ospf_areas
            ->firstWhere(fn (Ospfv3Area $area): bool => $area->context_name == $ospf_port->context_name
                && $area->ospfv3AreaId == $ospf_port->ospfv3IfAreaId)?->id;

        return $ospf_port;
    }

    private function createNeighbor(int $ospfv3NbrIfIndex, int $ospfv3NbrIfInstId, int $ospfv3NbrRtrId, Ospfv3Instance $instance, array $data): Ospfv3Nbr
    {
        $ospf_nbr = new Ospfv3Nbr($data);
        $ospf_nbr->device_id = $instance->device_id;
        $ospf_nbr->context_name = $instance->context_name;
        $ospf_nbr->ospfv3NbrIfIndex = $ospfv3NbrIfIndex;
        $ospf_nbr->ospfv3NbrIfInstId = $ospfv3NbrIfInstId;
        $ospf_nbr->ospfv3NbrRtrId = $ospfv3NbrRtrId;
        $ospf_nbr->router_id = long2ip($ospfv3NbrRtrId);
        $ospf_nbr->ospfv3_instance_id = $instance->id;

        $ospfv3NbrAddress = $this->parseNeighborAddress($data);
        // only search for port during discovery
        if (count($data) > 2) {
            // Needs searching by Link-Local addressing, but those do not appear to be indexed.
            $ospf_nbr->port_id = PortCache::getIdFromIp($ospfv3NbrAddress, $instance->context_name); // search all devices
        }
        $ospf_nbr->ospfv3NbrAddress = (string) $ospfv3NbrAddress;

        return $ospf_nbr;
    }

    public function fetchAndFillArea(Ospfv3Area $area): void
    {
        $ospf_area = SnmpQuery::context($area->context_name)
            ->hideMib()->enumStrings()->get([
                'OSPFV3-MIB::ospfv3AreaImportAsExtern.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaSpfRuns.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaBdrRtrCount.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaAsBdrRtrCount.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaScopeLsaCount.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaScopeLsaCksumSum.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaSummary.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaStubMetric.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaStubMetricType.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaNssaTranslatorRole.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaNssaTranslatorState.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaNssaTranslatorStabInterval.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaNssaTranslatorEvents.' . $area->ospfv3AreaId,
                'OSPFV3-MIB::ospfv3AreaTEEnabled.' . $area->ospfv3AreaId,
            ])->valuesByIndex()["$area->ospfv3AreaId"] ?? [];

        $ospf_area['ospfv3AreaScopeLsaCksumSum'] ??= 0;

        $area->fill($ospf_area);
    }

    public function fetchAndFillPort(Ospfv3Port $port): void
    {
        $ospf_port = SnmpQuery::context($port->context_name)
            ->hideMib()->enumStrings()->get([
                "OSPFV3-MIB::ospfv3IfRtrPriority.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfTransitDelay.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfRetransInterval.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfHelloInterval.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfRtrDeadInterval.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfPollInterval.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfDesignatedRouter.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfBackupDesignatedRouter.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfEvents.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfDemand.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfLinkScopeLsaCount.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfLinkLsaCksumSum.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfLinkLSASuppression.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfDemandNbrProbe.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfDemandNbrProbeRetransLimit.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfDemandNbrProbeInterval.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
                "OSPFV3-MIB::ospfv3IfTEDisabled.$port->ospfv3IfIndex.$port->ospfv3IfInstId",
            ])->valuesByIndex()["$port->ospfv3IfIndex.$port->ospfv3IfInstId"] ?? [];

        // Missing on some devices
        $ospf_port['ospfv3IfRtrPriority'] ??= 1;
        $ospf_port['ospfv3IfDesignatedRouter'] ??= '';
        $ospf_port['ospfv3IfDemand'] ??= '';
        $ospf_port['ospfv3IfBackupDesignatedRouter'] ??= '';

        $port->fill($ospf_port);
        $port->port_id = (int) PortCache::getIdFromIfIndex($port->ospfv3IfIndex, $port->device_id); // this was skipped in initial poll
    }

    public function fetchAndFillNeighbor(Ospfv3Nbr $nbr): void
    {
        $ospf_nbr = SnmpQuery::context($nbr->context_name)
            ->hideMib()->enumStrings()->get([
                "OSPFV3-MIB::ospfv3NbrAddressType.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
                "OSPFV3-MIB::ospfv3NbrOptions.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
                "OSPFV3-MIB::ospfv3NbrPriority.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
                "OSPFV3-MIB::ospfv3NbrEvents.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
                "OSPFV3-MIB::ospfv3NbrLsRetransQLen.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
                "OSPFV3-MIB::ospfv3NbrHelloSuppressed.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
                "OSPFV3-MIB::ospfv3NbrIfId.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
                "OSPFV3-MIB::ospfv3NbrRestartHelperStatus.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
                "OSPFV3-MIB::ospfv3NbrRestartHelperAge.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
                "OSPFV3-MIB::ospfv3NbrRestartHelperExitReason.$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId",
            ])->valuesByIndex()["$nbr->ospfv3NbrIfIndex.$nbr->ospfv3NbrIfInstId.$nbr->ospfv3NbrRtrId"] ?? [];

        // Missing on some devices
        $ospf_nbr['ospfv3NbrHelloSuppressed'] ??= '';

        $nbr->fill($ospf_nbr);
        $nbr->port_id = PortCache::getIdFromIp($nbr->ospfv3NbrAddress, $nbr->context_name); // this was skipped in initial poll
    }
}
