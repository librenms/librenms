<?php

/*
 * Dhcpatriot.php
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

use App\Models\Device;
use App\Models\Sensor;
use App\Models\StateTranslation;
use DateTime;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\Util\Number;
use SnmpQuery;

class Dhcpatriot extends Shared\Unix
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device); // yaml
        $license = snmp_get($this->getDeviceArray(), '.1.3.6.1.4.1.2021.51.12.4.1.2.7.76.73.67.69.78.83.69.1', '-Oqv');

        if (! empty($license)) {
            if ($license === 'FULL:0') {
                $device->features = 'Non-Expiry License';
            } elseif (Str::contains($license, 'LIMITED:')) {
                $ft_epoch = str_replace('LIMITED:', '', $license);
                $ft_dt = new DateTime("@$ft_epoch");
                $device->features = 'License Expires ' . $ft_dt->format('Y-m-d');
            }
        }
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('services', SensorType::State)]
    protected function discoverServiceSensors(): Collection
    {
        $services = [
            '.1.3.6.1.4.1.2021.51.9.4.1.2.6.72.69.65.76.84.72.1' => 'System Software Health',
            '.1.3.6.1.4.1.2021.52.6.4.1.2.4.68.72.67.80.1' => 'DHCPv4',
            '.1.3.6.1.4.1.2021.52.9.4.1.2.5.68.72.67.80.54.1' => 'DHCPv6',
            '.1.3.6.1.4.1.2021.52.1.4.1.2.3.68.78.83.1' => 'DNS',
            '.1.3.6.1.4.1.2021.52.2.4.1.2.4.72.84.84.80.1' => 'HTTP',
            '.1.3.6.1.4.1.2021.52.3.4.1.2.5.72.84.84.80.83.1' => 'HTTPS',
            '.1.3.6.1.4.1.2021.52.4.4.1.2.3.78.84.80.1' => 'NTP',
            '.1.3.6.1.4.1.2021.52.5.4.1.2.3.83.83.72.1' => 'SSH',
            '.1.3.6.1.4.1.2021.51.2.4.1.2.5.77.89.83.81.76.1' => 'Database Status',
            '.1.3.6.1.4.1.2021.51.3.4.1.2.16.77.89.83.81.76.82.69.80.76.73.67.65.84.73.79.78.1' => 'Database Sync Status',
        ];
        $oids = array_keys($services);
        $values = SnmpQuery::numeric()->get($oids)->throwIfConnectionError()->values();
        $sensors = new Collection;

        foreach ($oids as $index => $oid) {
            $status = isset($values[$oid]) ? $this->serviceStatus($values[$oid]) : 0;
            if ($status === 0) {
                continue;
            }

            $sensors->push(new Sensor([
                'poller_type' => 'snmp',
                'sensor_class' => 'state',
                'sensor_oid' => $oid,
                'sensor_index' => $index,
                'sensor_type' => 'dhcpatriotServiceStatus',
                'sensor_descr' => $services[$oid],
                'sensor_current' => $status,
            ])->withStates([
                StateTranslation::define('serviceUp', 1, Severity::Ok),
                StateTranslation::define('serviceNotUpdatedWithinLast5Min', 2, Severity::Error),
                StateTranslation::define('serviceDown', 3, Severity::Error),
            ]));
        }

        return $sensors;
    }

    /**
     * Licenses are "LIMITED:timestamp", or "FULL:0" when they do not expire.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('license', SensorType::Count)]
    protected function discoverLicenseSensor(): Collection
    {
        $oid = '.1.3.6.1.4.1.2021.51.12.4.1.2.7.76.73.67.69.78.83.69.1';
        $license = SnmpQuery::numeric()->get($oid)->throwIfConnectionError()->value();

        if (! str_starts_with($license, 'LIMITED:')) {
            return new Collection;
        }

        return new Collection([new Sensor([
            'poller_type' => 'snmp',
            'sensor_class' => 'count',
            'sensor_oid' => $oid,
            'sensor_index' => 4,
            'sensor_type' => 'dhcpatriotLicenseExpiration',
            'sensor_descr' => 'License Expiration Days Remaining',
            'sensor_current' => $this->licenseDaysRemaining($license),
            'sensor_limit_low' => null,
            'sensor_limit_low_warn' => null,
            'sensor_limit_warn' => null,
            'sensor_limit' => null,
        ])]);
    }

    /**
     * Used and total addresses of the dhcp networks, which are named like "name[id]".
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('dhcp-pools', SensorType::Load)]
    protected function discoverPoolSensors(): Collection
    {
        // walked separately, the agent ends each list with an oid that is not increasing
        $networks = SnmpQuery::numeric()->walk([
            '.1.3.6.1.4.1.2021.50.110.1',
            '.1.3.6.1.4.1.2021.50.110.2',
        ])->throwIfConnectionError()->values();

        $pools = [];
        foreach ($networks as $oid => $name) {
            $usageOid = str_replace('.1.3.6.1.4.1.2021.50.110', '.1.3.6.1.4.1.2021.50.120', $oid);
            $pools[$usageOid] = explode('[', $name)[0];
        }

        $sensors = new Collection;
        if ($pools === []) {
            return $sensors;
        }

        $usageOids = array_keys($pools);
        $values = SnmpQuery::numeric()->get([...$usageOids, ...array_map($this->poolSizeOid(...), $usageOids)])->throwIfConnectionError()->values();

        foreach ($pools as $oid => $name) {
            $used = $values[$oid] ?? null;
            $size = $values[$this->poolSizeOid($oid)] ?? null;
            if (! is_numeric($used) || ! is_numeric($size)) {
                continue;
            }

            [$type, $id] = array_slice(explode('.', $oid), -2);
            $sensors->push(new Sensor([
                'poller_type' => 'snmp',
                'sensor_class' => 'load',
                'sensor_oid' => $oid,
                'sensor_index' => $id,
                'sensor_type' => $type === '1' ? 'dhcpatriotAuthDHCP' : 'dhcpatriotStandardDHCP',
                'sensor_descr' => "$name ($used/$size)",
                'sensor_divisor' => $size,
                'sensor_multiplier' => 100,
                'sensor_current' => Number::calculatePercent($used, $size),
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => 95,
                'sensor_limit' => 100,
                'group' => $type === '1' ? 'Authenticated DHCP' : 'Standard DHCP',
            ]));
        }

        return $sensors;
    }

    /**
     * Values are "timestamp:value" strings, load divisors (pool sizes) change.
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        foreach ($sensors as $sensor) {
            $value = $values[$sensor->sensor_id] ?? null;
            if ($value === null) {
                continue;
            }

            if ($sensor->sensor_class == 'count' && $sensor->sensor_type === 'dhcpatriotLicenseExpiration') {
                $values[$sensor->sensor_id] = $this->licenseDaysRemaining($value);
            } elseif ($sensor->sensor_class == 'state' && $sensor->sensor_type === 'dhcpatriotServiceStatus') {
                $values[$sensor->sensor_id] = $this->serviceStatus($value);
            }
        }

        $load = $sensors->where('sensor_class', 'load');
        if ($load->isNotEmpty()) {
            $sizes = SnmpQuery::numeric()->get($load->map(fn ($sensor): string => $this->poolSizeOid($sensor->sensor_oid))->unique()->values()->all())->values();

            foreach ($load as $sensor) {
                $size = $sizes[$this->poolSizeOid($sensor->sensor_oid)] ?? null;
                if (is_numeric($size) && isset($values[$sensor->sensor_id])) {
                    $sensor->sensor_divisor = (int) $size;
                    $sensor->sensor_descr = explode('(', (string) $sensor->sensor_descr)[0] . "({$values[$sensor->sensor_id]}/$size)";
                }
            }
        }

        return $values;
    }

    private function licenseDaysRemaining(string $license): float
    {
        return round(((int) (explode(':', $license)[1] ?? 0) - time()) / 86400);
    }

    /**
     * Stale (over 5 minutes) is 2, down is 3
     */
    private function serviceStatus(string $value): int
    {
        [$timestamp, $status] = array_pad(explode(':', $value), 2, '');

        return $status === '999' ? 3 : (abs((int) $timestamp - time()) > 300 ? 2 : (int) $status);
    }

    private function poolSizeOid(string $oid): string
    {
        return str_replace('.1.3.6.1.4.1.2021.50.120', '.1.3.6.1.4.1.2021.50.130', $oid);
    }
}
