<?php

/**
 * Ospf.php
 *
 * Poll OSPF-MIB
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
 * @copyright  2021 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\OspfArea;
use App\Models\OspfInstance;
use App\Models\OspfNbr;
use App\Models\OspfPort;
use App\Observers\ModuleModelObserver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\Interfaces\OspfContext;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Traits\RequiresPollingMethod;
use SnmpQuery;

class Ospf implements Module
{
    use RequiresPollingMethod;

    /**
     * @inheritDoc
     */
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
        return false;
    }

    /**
     * @inheritDoc
     */
    public function discover(OS $os): void
    {
        // no discovery
    }

    /**
     * @inheritDoc
     */
    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        foreach ($os->getDevice()->getVrfContexts() as $context_name) {
            $snmp_contexts = $context_name === '' && $os instanceof OspfContext ? $os->getOspfContexts() : [$context_name];

            ModuleModelObserver::observe(OspfInstance::class, 'Processes');

            // Pull data from device
            $snmp_context = $context_name;
            $ospf_instances_poll = [];
            foreach ($snmp_contexts as $snmp_context) {
                $response = SnmpQuery::context($snmp_context)
                    ->enumStrings()
                    ->walk('OSPF-MIB::ospfGeneralGroup');
                if ($snmp_context !== $context_name && $response->hasConnectionError()) {
                    ModuleModelObserver::done();

                    continue 2; // keep the saved data when an optional context does not answer
                }
                $ospf_instances_poll = $response->valuesByIndex();

                if (! empty($ospf_instances_poll)) {
                    break;
                }
            }

            $ospf_instances = new Collection();
            foreach ($ospf_instances_poll as $ospf_instance_id => $ospf_entry) {
                if (empty($ospf_entry['OSPF-MIB::ospfRouterId'])) {
                    continue; // skip invalid data
                }
                foreach (['OSPF-MIB::ospfRxNewLsas', 'OSPF-MIB::ospfOriginateNewLsas', 'OSPF-MIB::ospfAreaBdrRtrStatus', 'OSPF-MIB::ospfTOSSupport', 'OSPF-MIB::ospfExternLsaCksumSum', 'OSPF-MIB::ospfExternLsaCount', 'OSPF-MIB::ospfASBdrRtrStatus', 'OSPF-MIB::ospfVersionNumber', 'OSPF-MIB::ospfAdminStat'] as $column) {
                    if (! array_key_exists($column, $ospf_entry) || is_null($ospf_entry[$column])) {
                        continue 2; // This column must exist and not be null
                    }
                }

                $instance = OspfInstance::updateOrCreate([
                    'device_id' => $os->getDeviceId(),
                    'ospf_instance_id' => $ospf_instance_id,
                    'context_name' => $context_name,
                ], [
                    'ospfRouterId' => $ospf_entry['OSPF-MIB::ospfRouterId'],
                    'ospfAdminStat' => $ospf_entry['OSPF-MIB::ospfAdminStat'],
                    'ospfVersionNumber' => $ospf_entry['OSPF-MIB::ospfVersionNumber'],
                    'ospfAreaBdrRtrStatus' => $ospf_entry['OSPF-MIB::ospfAreaBdrRtrStatus'],
                    'ospfASBdrRtrStatus' => $ospf_entry['OSPF-MIB::ospfASBdrRtrStatus'],
                    'ospfExternLsaCount' => $ospf_entry['OSPF-MIB::ospfExternLsaCount'],
                    'ospfExternLsaCksumSum' => $ospf_entry['OSPF-MIB::ospfExternLsaCksumSum'],
                    'ospfTOSSupport' => $ospf_entry['OSPF-MIB::ospfTOSSupport'],
                    'ospfOriginateNewLsas' => $ospf_entry['OSPF-MIB::ospfOriginateNewLsas'],
                    'ospfRxNewLsas' => $ospf_entry['OSPF-MIB::ospfRxNewLsas'],
                    'ospfExtLsdbLimit' => $ospf_entry['OSPF-MIB::ospfExtLsdbLimit'] ?? null,
                    'ospfMulticastExtensions' => $ospf_entry['OSPF-MIB::ospfMulticastExtensions'] ?? null,
                    'ospfExitOverflowInterval' => $ospf_entry['OSPF-MIB::ospfExitOverflowInterval'] ?? null,
                    'ospfDemandExtensions' => $ospf_entry['OSPF-MIB::ospfDemandExtensions'] ?? null,
                ]);

                $ospf_instances->push($instance);
            }

            // cleanup
            $os->getDevice()->ospfInstances()
                ->where('context_name', $context_name)
                ->whereNotIn('id', $ospf_instances->pluck('id'))->delete();

            ModuleModelObserver::done();
            $instance_count = $ospf_instances->count();
            Log::info("Total processes: $instance_count");
            if ($instance_count === 0) {
                // if there are no instances, don't check for areas, neighbors, and ports
                continue;
            }

            ModuleModelObserver::observe(OspfArea::class, 'Areas');

            // Pull data from device
            $ospf_areas = SnmpQuery::context($snmp_context)
                ->hideMib()->enumStrings()
                ->walk('OSPF-MIB::ospfAreaTable')
                ->mapTable(fn ($ospf_area, $ospf_area_id) => OspfArea::updateOrCreate([
                    'device_id' => $os->getDeviceId(),
                    'ospfAreaId' => $ospf_area_id,
                    'context_name' => $context_name,
                ], $ospf_area));

            // cleanup
            $os->getDevice()->ospfAreas()
                ->where('context_name', $context_name)
                ->whereNotIn('id', $ospf_areas->pluck('id'))->delete();

            ModuleModelObserver::done();
            Log::info('Total areas: ' . $ospf_areas->count());

            ModuleModelObserver::observe(OspfPort::class, 'Ports');

            // Pull data from device
            $ospf_ports = SnmpQuery::context($snmp_context)
                ->hideMib()->enumStrings()
                ->walk('OSPF-MIB::ospfIfTable')
                ->mapTable(function ($ospf_port, $ip, $ifIndex) use ($context_name, $os) {
                    // find port_id
                    $ospf_port['port_id'] = (int) PortCache::getIdFromIfIndex($ifIndex, $os->getDevice());
                    if ($ospf_port['port_id'] == 0) {
                        $ospf_port['port_id'] = (int) PortCache::getIdFromIp($ip, $context_name, $os->getDevice());
                    }

                    return OspfPort::updateOrCreate([
                        'device_id' => $os->getDeviceId(),
                        'ospf_port_id' => "$ip.$ifIndex",
                        'context_name' => $context_name,
                    ], $ospf_port);
                });

            // cleanup
            $os->getDevice()->ospfPorts()
                ->where('context_name', $context_name)
                ->whereNotIn('id', $ospf_ports->pluck('id'))->delete();

            ModuleModelObserver::done();
            Log::info('Total Ports: ' . $ospf_ports->count());

            ModuleModelObserver::observe(OspfNbr::class, 'Neighbours');

            // Pull data from device
            $ospf_neighbours = SnmpQuery::context($snmp_context)
                ->hideMib()->enumStrings()
                ->walk('OSPF-MIB::ospfNbrTable')
                ->mapTable(function ($ospf_nbr, $ip, $ifIndex) use ($context_name, $os) {
                    // get neighbor port_id
                    $ospf_nbr['port_id'] = PortCache::getIdFromIp($ip, $context_name); // search all devices

                    return OspfNbr::updateOrCreate([
                        'device_id' => $os->getDeviceId(),
                        'ospf_nbr_id' => "$ip.$ifIndex",
                        'context_name' => $context_name,
                    ], $ospf_nbr);
                });

            // cleanup
            $os->getDevice()->ospfNbrs()
                ->where('context_name', $context_name)
                ->whereNotIn('id', $ospf_neighbours->pluck('id'))->delete();

            ModuleModelObserver::done();
            Log::info('Total neighbors: ' . $ospf_neighbours->count());

            Log::info('TOS Metrics: ');

            // Pull data from device
            $ospf_ports_by_ip = $ospf_ports->keyBy('ospfIfIpAddress');
            $ospf_tos_metrics = SnmpQuery::context($snmp_context)
                ->hideMib()->enumStrings()
                ->walk('OSPF-MIB::ospfIfMetricTable')
                ->mapTable(function ($ospf_tos, $ip) use ($ospf_ports_by_ip) {
                    $port = $ospf_ports_by_ip->get($ip);

                    if (! $port) {
                        // didn't find port by IP, try harder
                        $port = $ospf_ports_by_ip->where(fn ($p): bool => str_starts_with((string) $p->ospf_port_id, $ip))->first();
                    }

                    if ($port) {
                        $port->fill($ospf_tos)->save();
                    } else {
                        \Log::error("No port found when fetching metrics for $ip");
                    }

                    return $port;
                });

            Log::info('Total TOS metrics: ' . $ospf_tos_metrics->count());

            // Create device-wide statistics RRD
            $rrd_def = RrdDefinition::make()
                ->addDataset('instances', 'GAUGE', 0, 1000000)
                ->addDataset('areas', 'GAUGE', 0, 1000000)
                ->addDataset('ports', 'GAUGE', 0, 1000000)
                ->addDataset('neighbours', 'GAUGE', 0, 1000000);

            $fields = [
                'instances' => $instance_count,
                'areas' => $ospf_areas->count(),
                'ports' => $ospf_ports->count(),
                'neighbours' => $ospf_neighbours->count(),
            ];

            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($os->getDeviceArray(), 'ospf-statistics', $tags, $fields);
        }

        // contexts that are not walked keep their data until their VRF is gone
        $device = $os->getDevice();
        $contexts = [...$device->getVrfContexts(), ...$device->getSkippedVrfContexts()];
        foreach (['ospfInstances', 'ospfAreas', 'ospfPorts', 'ospfNbrs'] as $relationship) {
            $device->$relationship()->whereNotIn('context_name', $contexts)->delete();
        }
    }

    public function dataExists(Device $device): bool
    {
        return $device->ospfPorts()->exists()
            || $device->ospfNbrs()->exists()
            || $device->ospfAreas()->exists()
            || $device->ospfInstances()->exists();
    }

    /**
     * @inheritDoc
     */
    public function cleanup(Device $device): int
    {
        $deleted = $device->ospfPorts()->delete();
        $deleted += $device->ospfNbrs()->delete();
        $deleted += $device->ospfAreas()->delete();
        $deleted += $device->ospfInstances()->delete();

        return $deleted;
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
            'ospf_ports' => $device->ospfPorts()
                ->leftJoin('ports', 'ospf_ports.port_id', 'ports.port_id')
                ->select(['ospf_ports.*', 'ifIndex'])
                ->orderBy('ospf_port_id')->orderBy('context_name')
                ->get()->map->makeHidden(['id', 'device_id', 'port_id']),
            'ospf_instances' => $device->ospfInstances()
                ->orderBy('ospf_instance_id')->orderBy('context_name')
                ->get()->map->makeHidden(['id', 'device_id']),
            'ospf_areas' => $device->ospfAreas()
                ->orderBy('ospfAreaId')->orderBy('context_name')
                ->get()->map->makeHidden(['id', 'device_id']),
            'ospf_nbrs' => $device->ospfNbrs()
                ->orderBy('ospf_nbr_id')->orderBy('context_name')
                ->get()->map->makeHidden(['id', 'device_id']),
        ];
    }
}
