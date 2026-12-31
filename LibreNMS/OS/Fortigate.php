<?php

/*
 * Fortigate.php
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

use App\Data\TimeSeries\MetricCollector;
use App\Models\Device;
use App\Models\Location;
use App\Models\Sensor;
use App\Models\VpnTunnel;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessApCountDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessClientsDiscovery;
use LibreNMS\Interfaces\Discovery\VpnTunnelDiscovery;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\Interfaces\Polling\Sensors\WirelessApCountPolling;
use LibreNMS\Interfaces\Polling\Sensors\WirelessClientsPolling;
use LibreNMS\Interfaces\Polling\VpnTunnelPolling;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\Bgp;
use LibreNMS\Util\IP;
use SnmpQuery;

class Fortigate extends OS implements
    OSPolling,
    VpnTunnelDiscovery,
    VpnTunnelPolling,
    WirelessApCountDiscovery,
    WirelessApCountPolling,
    WirelessClientsDiscovery,
    WirelessClientsPolling
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device); // yaml
    }

    /**
     * With append-index enabled (config system snmp sysinfo, FortiOS 7.2.8+ and 7.4.4+),
     * bgpLocalAs is returned at the VDOM snmp-index instead of .0
     */
    public function discoverBgpLocalAs(): ?int
    {
        return $this->bgpLocalAsFallback(parent::discoverBgpLocalAs(), 'BGP4-MIB::bgpLocalAs');
    }

    /**
     * With append-index enabled, FortiOS appends the VDOM snmp-index to bgpPeerTable indexes
     * instead of using SNMP contexts. Multi VDOM units need it enabled to return peers from every VDOM.
     * The extra index is dropped, so the same peer address in two VDOMs is seen as one session.
     *
     * @param  string[]  $parts
     */
    protected function bgp4MibPeerAddress(array $parts): ?IP
    {
        return Bgp::shiftIp($parts, count($parts) === 5 ? 1 : 0);
    }

    public function pollOS(DataStorageInterface $datastore): void
    {
        $sessions = snmp_get($this->getDeviceArray(), 'FORTINET-FORTIGATE-MIB::fgSysSesCount.0', '-Ovq');
        if (is_numeric($sessions)) {
            $rrd_def = RrdDefinition::make()->addDataset('sessions', 'GAUGE', 0, 3000000);

            Log::info("Sessions: $sessions");
            $fields = [
                'sessions' => $sessions,
            ];

            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($this->getDeviceArray(), 'fortigate_sessions', $tags, $fields);
            $this->enableGraph('fortigate_sessions');
        }

        $cpu_usage = snmp_get($this->getDeviceArray(), 'FORTINET-FORTIGATE-MIB::fgSysCpuUsage.0', '-Ovq');
        if (is_numeric($cpu_usage)) {
            $rrd_def = RrdDefinition::make()->addDataset('LOAD', 'GAUGE', -1, 100);

            Log::info("CPU: $cpu_usage%");
            $fields = [
                'LOAD' => $cpu_usage,
            ];

            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($this->getDeviceArray(), 'fortigate_cpu', $tags, $fields);
            $this->enableGraph('fortigate_cpu');
        }
    }

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessClients(): array
    {
        return [
            new WirelessSensor(
                WirelessSensorType::Clients,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.12356.101.14.2.7.0',
                'fortigate',
                1,
                'Clients: Total',
                $this->countWirelessClients()
            ),
        ];
    }

    /**
     * @param  array<int, \App\Models\WirelessSensor>  $sensors
     * @return array<int, int>
     */
    public function pollWirelessClients(array $sensors): array
    {
        return $this->fillSensors($sensors, $this->countWirelessClients());
    }

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessApCount(): array
    {
        return [
            new WirelessSensor(
                WirelessSensorType::ApCount,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.12356.101.14.2.5.0',
                'fortigate',
                1,
                'Connected APs',
                $this->countConnectedAps()
            ),
        ];
    }

    /**
     * @param  array<int, \App\Models\WirelessSensor>  $sensors
     * @return array<int, int>
     */
    public function pollWirelessApCount(array $sensors): array
    {
        return $this->fillSensors($sensors, $this->countConnectedAps());
    }

    private function countConnectedAps(): ?int
    {
        $scalar = $this->wirelessScalar('FORTINET-FORTIGATE-MIB::fgWcInfoWtpSessions.0');
        $response = SnmpQuery::enumStrings()->walk('FORTINET-FORTIGATE-MIB::fgWcWtpSessionConnectionState');

        if ($response->hasConnectionError()) {
            return $scalar;
        }

        $states = $response->values();
        $sessions = empty($states)
            ? $this->wtpStationCounts()
            : array_filter($states, fn ($state): bool => $state !== 'offLine');

        if (empty($states) && $sessions === []) {
            return $scalar;
        }

        return max(count($sessions), (int) $scalar);
    }

    private function countWirelessClients(): ?int
    {
        $scalar = $this->wirelessScalar('FORTINET-FORTIGATE-MIB::fgWcInfoStationCount.0');
        $stations = $this->wtpStationCounts();

        if ($stations === []) {
            return $scalar;
        }

        return max((int) array_sum($stations), (int) $scalar);
    }

    /**
     * @return array<string, mixed>
     */
    private function wtpStationCounts(): array
    {
        $response = SnmpQuery::walk('FORTINET-FORTIGATE-MIB::fgWcWtpSessionWtpStationCount');

        return $response->hasConnectionError() ? [] : $response->values();
    }

    private function wirelessScalar(string $oid): ?int
    {
        $value = SnmpQuery::get($oid)->value();

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param  array<int, \App\Models\WirelessSensor>  $sensors
     * @return array<int, int>
     */
    private function fillSensors(array $sensors, ?int $value): array
    {
        if ($value === null) {
            return [];
        }

        $data = [];
        foreach ($sensors as $sensor) {
            $data[$sensor->sensor_id] = $value;
        }

        return $data;
    }

    public function fetchLocation(): Location
    {
        $location = parent::fetchLocation();

        $lat = SnmpQuery::get('FORTINET-FORTIGATE-MIB::fgLatitude.1')->value();
        $lng = SnmpQuery::get('FORTINET-FORTIGATE-MIB::fgLongitude.1')->value();

        if (preg_match('/^([\d.]+)\s+([NS])$/', (string) $lat, $m)) {
            $location->lat = (float) $m[1] * ($m[2] === 'S' ? -1 : 1);
        }

        if (preg_match('/^([\d.]+)\s+([EW])$/', (string) $lng, $m)) {
            $location->lng = (float) $m[1] * ($m[2] === 'W' ? -1 : 1);
        }

        return $location;
    }

    /**
     * The number of members of an HA cluster
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ha-cluster', SensorType::Count)]
    protected function discoverClusterMembers(): Collection
    {
        if (! in_array(SnmpQuery::enumStrings()->get('FORTINET-FORTIGATE-MIB::fgHaSystemMode.0')->throwIfConnectionError()->value(), ['activeActive', 'activePassive'])) {
            return new Collection;
        }

        return new Collection([
            new Sensor([
                'sensor_class' => 'count',
                'sensor_oid' => '.1.3.6.1.4.1.12356.101.13.2.1.1.1',
                'sensor_index' => 'fgHaStatsIndex',
                'sensor_type' => 'clusterState',
                'sensor_descr' => 'Cluster State',
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
                'sensor_current' => $this->countClusterMembers(),
            ]),
        ]);
    }

    /**
     * The cluster state is the number of cluster members
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        foreach ($sensors->where('sensor_type', 'clusterState') as $sensor) {
            $values[$sensor->sensor_id] = $this->countClusterMembers();
        }

        return $values;
    }

    /**
     * @return Collection<int, VpnTunnel>
     */
    public function discoverVpnTunnels(): Collection
    {
        return collect($this->ipsecTunnels())->map(fn (array $rows, string $index): VpnTunnel => new VpnTunnel([
            'tunnel_index' => $index,
            'tunnel_name' => implode(' / ', array_unique(array_filter([$rows[0]['Phase1Name'], $rows[0]['Phase2Name'] ?? '']))),
            'tunnel_status' => $this->ipsecTunnelStatus($rows),
            'local_addr' => IP::fromHexString($rows[0]['LocGwyIp'] ?? '', true)?->compressed(),
            'local_port' => ($rows[0]['LocGwyPort'] ?? null) ?: null,
            'peer_addr' => IP::fromHexString($rows[0]['RemGwyIp'] ?? '', true)?->compressed(),
            'peer_port' => ($rows[0]['RemGwyPort'] ?? null) ?: null,
        ]))->values();
    }

    /**
     * @param  Collection<string, VpnTunnel>  $tunnels
     * @param  MetricCollector<VpnTunnel>  $metrics
     * @return Collection<string, VpnTunnelStatus>
     */
    public function pollVpnTunnels(Collection $tunnels, MetricCollector $metrics): Collection
    {
        $polled = collect($this->ipsecTunnels());

        foreach ($polled->intersectByKeys($tunnels) as $index => $rows) {
            $metrics->record($tunnels[$index], 'vpn_tunnel', [
                'TunInOctets' => (int) array_sum(array_column($rows, 'InOctets')),
                'TunOutOctets' => (int) array_sum(array_column($rows, 'OutOctets')),
            ]);
        }

        return $polled->map($this->ipsecTunnelStatus(...));
    }

    /**
     * Phase 2 tunnels by vdom and names, their snmp indexes change with the configuration.
     * Rows with the same names are one tunnel. Older firmware only has the IPv4 table.
     *
     * @return array<string, list<array<string, string>>>
     */
    private function ipsecTunnels(): array
    {
        foreach (['fgVpn2Tun', 'fgVpnTunEnt'] as $prefix) {
            $rows = SnmpQuery::hideMib()->walk(array_map(fn (string $column): string => "FORTINET-FORTIGATE-MIB::$prefix$column", [
                'Phase1Name',
                'Phase2Name',
                'RemGwyIp',
                'RemGwyPort',
                'LocGwyIp',
                'LocGwyPort',
                'InOctets',
                'OutOctets',
                'Status',
                'Vdom',
            ]))->throwIfConnectionError()->valuesByIndex();

            $tunnels = [];
            foreach ($rows as $row) {
                $row = Arr::mapWithKeys($row, fn (string $value, string $column): array => [Str::after($column, $prefix) => $value]);

                if (isset($row['Phase1Name'])) {
                    $index = implode('.', [$row['Vdom'] ?? '', $row['Phase1Name'], $row['Phase2Name'] ?? '']);
                    $tunnels[$index][] = $row;
                }
            }

            if ($tunnels) {
                return $tunnels;
            }
        }

        return [];
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    private function ipsecTunnelStatus(array $rows): VpnTunnelStatus
    {
        $states = array_column($rows, 'Status');

        if (in_array('2', $states, true)) {
            return VpnTunnelStatus::Active;
        }

        return in_array('1', $states, true) ? VpnTunnelStatus::Down : VpnTunnelStatus::Unknown;
    }

    private function countClusterMembers(): int
    {
        return count(SnmpQuery::walk('FORTINET-FORTIGATE-MIB::fgHaStatsIndex')->table(1));
    }

    /**
     * Days until a date like "Sat Jul 26 01:00:00 2025" (for yaml user_func)
     */
    public static function daysUntil(int|float $value, ?string $date): ?float
    {
        $timestamp = strtotime((string) $date);

        return $timestamp === false ? null : round(($timestamp - time()) / 86400);
    }
}
