<?php

/**
 * Powerconnect.php
 *
 * Dell PowerConnect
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

use App\Facades\PortCache;
use App\Models\PortsNac;
use App\Models\Processor;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\ProcessorDiscovery;
use LibreNMS\Interfaces\Polling\NacPolling;
use LibreNMS\Interfaces\Polling\ProcessorPolling;
use LibreNMS\OS;
use LibreNMS\OS\Traits\VxworksProcessorUsage;
use LibreNMS\Util\Number;
use SnmpQuery;

class Powerconnect extends OS implements ProcessorDiscovery, ProcessorPolling, NacPolling
{
    // pull in VxWorks processor parsing, but allow us to extend it
    use VxworksProcessorUsage {
        VxworksProcessorUsage::discoverProcessors as discoverVxworksProcessors;
        VxworksProcessorUsage::pollProcessors as pollVxworksProcessors;
    }

    /**
     * Returns a Collection of Processor models that have been discovered
     *
     * @return Collection<Processor>
     */
    public function discoverProcessors(): Collection
    {
        $device = $this->getDeviceArray();
        if (Str::startsWith($device['sysObjectID'], [
            '.1.3.6.1.4.1.674.10895.3020',
            '.1.3.6.1.4.1.674.10895.3021',
            '.1.3.6.1.4.1.674.10895.3028',
            '.1.3.6.1.4.1.674.10895.3030',
            '.1.3.6.1.4.1.674.10895.3031',
        ])) {
            d_echo('Dell Powerconnect 55xx');
            $usage = SnmpQuery::get('.1.3.6.1.4.1.89.1.7.0')->value();
            $processors = new Collection;
            if (is_numeric($usage)) {
                $processors->push(new Processor([
                    'processor_type' => 'powerconnect-nv',
                    'processor_oid' => '.1.3.6.1.4.1.89.1.7.0',
                    'processor_index' => 0,
                    'processor_descr' => 'Processor',
                    'processor_precision' => 1,
                    'hrDeviceIndex' => null,
                    'processor_perc_warn' => null,
                    'processor_usage' => $usage,
                ]));
            }

            return $processors;
        }
        if (Str::startsWith($device['sysObjectID'], [
            '.1.3.6.1.4.1.674.10895.3024',
            '.1.3.6.1.4.1.674.10895.3042',
            '.1.3.6.1.4.1.674.10895.3053',
            '.1.3.6.1.4.1.674.10895.3054',
            '.1.3.6.1.4.1.674.10895.3056',
            '.1.3.6.1.4.1.674.10895.3058',
            '.1.3.6.1.4.1.674.10895.3065',
            '.1.3.6.1.4.1.674.10895.3046',
            '.1.3.6.1.4.1.674.10895.3063',
            '.1.3.6.1.4.1.674.10895.3064',
            '.1.3.6.1.4.1.674.10895.3065',
            '.1.3.6.1.4.1.674.10895.3066',
            '.1.3.6.1.4.1.674.10895.3078',
            '.1.3.6.1.4.1.674.10895.3079',
            '.1.3.6.1.4.1.674.10895.3080',
            '.1.3.6.1.4.1.674.10895.3081',
            '.1.3.6.1.4.1.674.10895.3082',
            '.1.3.6.1.4.1.674.10895.3083',
        ])) {
            return $this->discoverVxworksProcessors('.1.3.6.1.4.1.674.10895.5000.2.6132.1.1.1.1.4.9.0');
        }

        return $this->discoverVxworksProcessors('.1.3.6.1.4.1.674.10895.5000.2.6132.1.1.1.1.4.4.0');
    }

    /**
     * Poll processor data.  This can be implemented if custom polling is needed.
     *
     * @param  Collection<Processor>  $processors  Array of processor entries from the database that need to be polled
     * @return Collection<Processor> of polled data
     */
    public function pollProcessors(Collection $processors): Collection
    {
        foreach ($processors as $processor) {
            $value = SnmpQuery::get($processor->processor_oid)->value();
            if ($processor->processor_type == 'powerconnect-nv') {
                $processor->processor_usage = $value;
            } else {
                $processor->processor_usage = $this->parseCpuUsageString($value);
            }
        }

        return $processors;
    }

    /**
     * Rated for 0 to 45 C. There is no Dell MIB for this OID, the RADLAN MIBs differ in what it is.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('internal-temperature', SensorType::Temperature)]
    protected function discoverInternalTemperature(): Collection
    {
        $sensors = new Collection;
        if (! in_array($this->getDevice()->sysObjectID, [
            '.1.3.6.1.4.1.674.10895.3017', // PowerConnect 3548
            '.1.3.6.1.4.1.674.10895.3019', // PowerConnect 3548P
            '.1.3.6.1.4.1.674.10895.3028', // PowerConnect 2824, 2848
            '.1.3.6.1.4.1.674.10895.3031', // PowerConnect 5548
        ])) {
            return $sensors;
        }

        $temperature = SnmpQuery::get('.1.3.6.1.4.1.89.53.15.1.9.1')->throwIfConnectionError()->value();
        if (is_numeric($temperature)) {
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Temperature->value,
                'sensor_oid' => '.1.3.6.1.4.1.89.53.15.1.9.1',
                'sensor_index' => 0,
                'sensor_type' => 'powerconnect',
                'sensor_descr' => 'Internal Temperature',
                'sensor_current' => $temperature,
                'sensor_limit_low' => 0,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => 45,
            ]));
        }

        return $sensors;
    }

    /**
     * Newer firmware indexes boxServicesTempSensorsTable by unit and sensor, with the temperature in a column
     * that FASTPATH-BOXSERVICES-PRIVATE-MIB does not have. Sensor 1 of each unit is the CPU.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('cpu-temperature', SensorType::Temperature)]
    protected function discoverCpuTemperatures(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::numeric()->walk('.1.3.6.1.4.1.674.10895.5000.2.6132.1.1.43.1.8.1.5')->throwIfConnectionError()->values() as $oid => $temperature) {
            if (! str_ends_with($oid, '.1')) {
                continue;
            }

            $unit = Str::afterLast(Str::beforeLast($oid, '.'), '.');
            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Temperature->value,
                'sensor_oid' => $oid,
                'sensor_index' => $sensors->count() + 1,
                'sensor_type' => 'dnos',
                'sensor_descr' => "Unit $unit CPU temperature",
                'sensor_current' => Number::cast($temperature),
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
            ]));
        }

        return $sensors;
    }

    private static function decode_string(string $s): string
    {
        $s = str_replace("\n", ' ', $s);
        $characters = explode(' ', $s);

        $res = '';
        foreach ($characters as $char) {
            if (trim($char) === '') {
                continue;
            }

            if ($char === '00') {
                break;
            }
            $res .= chr(hexdec($char));
        }

        return $res;
    }

    public function pollNac(): Collection
    {
        $nac = new Collection();

        $authMgrEnabled = SnmpQuery::mibs(['DNOS-AUTHENTICATION-MANAGER-MIB'])->mibDir('dell')->hideMib()->enumStrings()->get('agentAuthMgrAdminMode.0')->value();
        if ($authMgrEnabled !== 'enable') {
            d_echo('AuthMgr not enabled.');

            return $nac;
        }

        $table = SnmpQuery::mibs(['DNOS-AUTHENTICATION-MANAGER-MIB'])->mibDir('dell')->hideMib()->enumStrings()->walk('agentAuthMgrClientStatusTable')->table(2);
        if (count($table) === 0) {
            d_echo('Client status table is empty, not processing NAC entries.');

            return $nac;
        }

        $hostmode = SnmpQuery::mibs(['DNOS-AUTHENTICATION-MANAGER-MIB'])->mibDir('dell')->hideMib()->enumStrings()->walk('agentAuthMgrPortHostMode')->valuesByIndex();
        foreach ($table as &$row) {
            if ($row['agentAuthMgrClientAuthState'] === 'success') {
                $row['agentAuthMgrClientAuthState'] = 'authcSuccess';
            } elseif ($row['agentAuthMgrClientAuthState'] === 'failed') {
                $row['agentAuthMgrClientAuthState'] = 'authcFailed';
            }

            $row['agentAuthMgrClientAuthstatus'] = match ($row['agentAuthMgrClientAuthstatus']) {
                'authorized' => 'authorizationSuccess',
                'unauthorized' => 'authorizationFailed',
                default => $row['agentAuthMgrClientAuthstatus']
            };

            $row['agentAuthMgrPortHostMode'] = $hostmode[$row['agentAuthMgrInterface']]['agentAuthMgrPortHostMode'] ?? '';
        }

        foreach ($table as $authIndex => $data) {
            $mac_address = $data['agentAuthMgrClientMacAddress'];

            $nac->put($mac_address, new PortsNac([
                'port_id' => (int) PortCache::getIdFromIfIndex($data['agentAuthMgrInterface'], $this->getDevice()),
                'mac_address' => $mac_address,
                'auth_id' => $authIndex,
                'domain' => '',
                'username' => self::decode_string($data['agentAuthMgrClientUserName']),
                'ip_address' => '',
                'host_mode' => $data['agentAuthMgrPortHostMode'],
                'authz_status' => $data['agentAuthMgrClientAuthstatus'],
                'authz_by' => $data['agentAuthMgrClientAuthVlanAssignedReason'] ?? 'unknown',
                'timeout' => $data['agentAuthMgrClientSessionTimeout'],
                'vlan' => $data['agentAuthMgrClientVlanAssigned'] ?? 'unknown',
                'authc_status' => $data['agentAuthMgrClientAuthState'],
                'method' => $data['agentAuthMgrClientAuthMethod'] ?? '',
                'time_elapsed' => $data['agentAuthMgrClientSessionTime'],
            ]));
        }

        return $nac;
    }
}
