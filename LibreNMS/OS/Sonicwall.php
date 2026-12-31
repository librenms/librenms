<?php

/*
 * LibreNMS
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 *
 * @package    LibreNMS
 * @subpackage webui
 * @link       https://www.librenms.org
 * @copyright  2018 LibreNMS
 * @author     LibreNMS Contributors
*/

namespace LibreNMS\OS;

use App\Models\Processor;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\ProcessorDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class Sonicwall extends OS implements ProcessorDiscovery
{
    /**
     * Returns a Collection of Processor models that have been discovered
     *
     * @return Collection<Processor>
     */
    public function discoverProcessors(): Collection
    {
        $processors = new Collection;

        if (Str::startsWith($this->getDevice()->sysObjectID, '.1.3.6.1.4.1.8741.1')) {
            $usage = SnmpQuery::get('.1.3.6.1.4.1.8741.1.3.1.3.0')->value();
            if (is_numeric($usage)) {
                $processors->push(new Processor([
                    'processor_type' => 'sonicwall',
                    'processor_oid' => '.1.3.6.1.4.1.8741.1.3.1.3.0',
                    'processor_index' => 0,
                    'processor_descr' => 'CPU',
                    'processor_precision' => 1,
                    'hrDeviceIndex' => null,
                    'processor_perc_warn' => null,
                    'processor_usage' => $usage,
                ]));
            }
        } else {
            $oid = $this->getDevice()->sysObjectID . '.2.1.3.0';
            $usage = SnmpQuery::get($oid)->value();
            if (is_numeric($usage)) {
                $processors->push(new Processor([
                    'processor_type' => 'sonicwall',
                    'processor_oid' => $oid,
                    'processor_index' => 0,
                    'processor_descr' => 'CPU',
                    'processor_precision' => 1,
                    'hrDeviceIndex' => null,
                    'processor_perc_warn' => null,
                    'processor_usage' => $usage,
                ]));
            }
        }

        return $processors;
    }

    /**
     * SSL VPN users of SRA and SMA appliances, limited by the number of licensed users
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ssl-vpn', SensorType::Count)]
    protected function discoverSslVpnSensors(): Collection
    {
        if (! Str::startsWith($this->getDevice()->sysObjectID, '.1.3.6.1.4.1.8741.6')) {
            return new Collection;
        }

        $response = SnmpQuery::get([
            'SNWL-SSLVPN-MIB::activeUserLicense.0',
            'SNWL-SSLVPN-MIB::userLicense.0',
        ])->throwIfConnectionError();
        $activeUsers = $response->value('SNWL-SSLVPN-MIB::activeUserLicense.0');
        $licensedUsers = Number::extract($response->value('SNWL-SSLVPN-MIB::userLicense.0')); // a string like "125 Users"

        if (! is_numeric($activeUsers)) {
            return new Collection;
        }

        return new Collection([
            new Sensor([
                'sensor_class' => 'count',
                'sensor_oid' => '.1.3.6.1.4.1.8741.6.2.1.9.0',
                'sensor_index' => 0,
                'sensor_type' => 'sonicwall',
                'sensor_descr' => 'SSL VPN clients',
                'sensor_current' => $activeUsers,
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => 0,
                'sensor_limit_warn' => $licensedUsers > 10 ? $licensedUsers - 10 : null,
                'sensor_limit' => $licensedUsers ?: null,
            ]),
        ]);
    }
}
