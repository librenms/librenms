<?php

/**
 * Sgos.php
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
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use SnmpQuery;

class Sgos extends OS implements OSPolling
{
    /**
     * Rows 1-19 are temperatures and rows 21-38 are fans, the sensor index counts from 0 in each range
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('sgos', SensorType::Fanspeed, SensorType::Temperature)]
    protected function discoverSgosSensors(): Collection
    {
        $sensors = new Collection;
        $rows = SnmpQuery::enumStrings()->walk('BLUECOAT-SG-SENSOR-MIB::deviceSensorValueTable')->throwIfConnectionError()->valuesByIndex();

        foreach ($rows as $index => $row) {
            if (! is_numeric($row['BLUECOAT-SG-SENSOR-MIB::deviceSensorValue'] ?? null) || ($row['BLUECOAT-SG-SENSOR-MIB::deviceSensorCode'] ?? null) === 'notInstalled') {
                continue;
            }

            if ($index >= 1 && $index <= 19) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Temperature->value,
                    'sensor_oid' => ".1.3.6.1.4.1.3417.2.1.1.1.1.1.5.$index",
                    'sensor_index' => $index - 1,
                    'sensor_type' => 'sgos',
                    'sensor_descr' => $row['BLUECOAT-SG-SENSOR-MIB::deviceSensorName'] ?? '',
                    'sensor_current' => $row['BLUECOAT-SG-SENSOR-MIB::deviceSensorValue'],
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                ]));
            } elseif ($index >= 21 && $index <= 38) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Fanspeed->value,
                    'sensor_oid' => ".1.3.6.1.4.1.3417.2.1.1.1.1.1.5.$index",
                    'sensor_index' => $index - 21,
                    'sensor_type' => 'sgos',
                    'sensor_descr' => $row['BLUECOAT-SG-SENSOR-MIB::deviceSensorName'] ?? '',
                    'sensor_current' => $row['BLUECOAT-SG-SENSOR-MIB::deviceSensorValue'],
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                ]));
            }
        }

        return $sensors;
    }

    public function pollOS(DataStorageInterface $datastore): void
    {
        $oid_list = [
            'sgProxyHttpClientRequestRate.0',
            'sgProxyHttpClientConnections.0',
            'sgProxyHttpClientConnectionsActive.0',
            'sgProxyHttpClientConnectionsIdle.0',
            'sgProxyHttpServerConnections.0',
            'sgProxyHttpServerConnectionsActive.0',
            'sgProxyHttpServerConnectionsIdle.0',
        ];

        $sgos = snmp_get_multi($this->getDeviceArray(), $oid_list, '-OUQs', 'BLUECOAT-SG-PROXY-MIB');

        if (is_numeric($sgos[0]['sgProxyHttpClientRequestRate'] ?? null)) {
            $tags = [
                'rrd_def' => RrdDefinition::make()->addDataset('requests', 'GAUGE', 0),
            ];
            $fields = [
                'requests' => $sgos[0]['sgProxyHttpClientRequestRate'],
            ];

            $datastore->put($this->getDeviceArray(), 'sgos_average_requests', $tags, $fields);

            $this->enableGraph('sgos_average_requests');
            Log::info(' HTTP Req Rate');
        }

        if (is_numeric($sgos[0]['sgProxyHttpClientConnections'] ?? null)) {
            $tags = [
                'rrd_def' => RrdDefinition::make()->addDataset('client_conn', 'GAUGE', 0),
            ];
            $fields = [
                'client_conn' => $sgos[0]['sgProxyHttpClientConnections'],
            ];

            $datastore->put($this->getDeviceArray(), 'sgos_client_connections', $tags, $fields);

            $this->enableGraph('sgos_client_connections');
            Log::info(' Client Conn');
        }

        if (is_numeric($sgos[0]['sgProxyHttpServerConnections'] ?? null)) {
            $tags = [
                'rrd_def' => RrdDefinition::make()->addDataset('server_conn', 'GAUGE', 0),
            ];
            $fields = [
                'server_conn' => $sgos[0]['sgProxyHttpServerConnections'],
            ];

            $datastore->put($this->getDeviceArray(), 'sgos_server_connections', $tags, $fields);

            $this->enableGraph('sgos_server_connections');
            Log::info(' Server Conn');
        }

        if (is_numeric($sgos[0]['sgProxyHttpClientConnectionsActive'] ?? null)) {
            $tags = [
                'rrd_def' => RrdDefinition::make()->addDataset('client_conn_active', 'GAUGE', 0),
            ];
            $fields = [
                'client_conn_active' => $sgos[0]['sgProxyHttpClientConnectionsActive'],
            ];

            $datastore->put($this->getDeviceArray(), 'sgos_client_connections_active', $tags, $fields);

            $this->enableGraph('sgos_client_connections_active');
            Log::info(' Client Conn Active');
        }

        if (is_numeric($sgos[0]['sgProxyHttpServerConnectionsActive'] ?? null)) {
            $tags = [
                'rrd_def' => RrdDefinition::make()->addDataset('server_conn_active', 'GAUGE', 0),
            ];
            $fields = [
                'server_conn_active' => $sgos[0]['sgProxyHttpServerConnectionsActive'],
            ];

            $datastore->put($this->getDeviceArray(), 'sgos_server_connections_active', $tags, $fields);

            $this->enableGraph('sgos_server_connections_active');
            Log::info(' Server Conn Active');
        }

        if (is_numeric($sgos[0]['sgProxyHttpClientConnectionsIdle'] ?? null)) {
            $tags = [
                'rrd_def' => RrdDefinition::make()->addDataset('client_idle', 'GAUGE', 0),
            ];
            $fields = [
                'client_idle' => $sgos[0]['sgProxyHttpClientConnectionsIdle'],
            ];

            $datastore->put($this->getDeviceArray(), 'sgos_client_connections_idle', $tags, $fields);

            $this->enableGraph('sgos_client_connections_idle');
            Log::info(' Client Conne Idle');
        }

        if (is_numeric($sgos[0]['sgProxyHttpServerConnectionsIdle'] ?? null)) {
            $tags = [
                'rrd_def' => RrdDefinition::make()->addDataset('server_idle', 'GAUGE', 0),
            ];
            $fields = [
                'server_idle' => $sgos[0]['sgProxyHttpServerConnectionsIdle'],
            ];

            $datastore->put($this->getDeviceArray(), 'sgos_server_connections_idle', $tags, $fields);

            $this->enableGraph('sgos_server_connections_idle');
            Log::info(' Server Conn Idle');
        }
    }
}
