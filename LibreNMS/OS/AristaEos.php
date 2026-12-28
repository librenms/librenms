<?php

/**
 * AristaEos.php
 *
 * Arista EOS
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 * @copyright  2026 Dr. Walter Snyder
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Port;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Util\UserFuncHelper;
use SnmpQuery;

class AristaEos extends Shared\Arista implements TransceiverDiscovery
{
    /**
     * @return Collection<int, Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        $entPhysical = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalTable');
        if (! $entPhysical->isValid(true)) {
            return new Collection;
        }

        $sensorValues = SnmpQuery::cache()
            ->walk('ENTITY-SENSOR-MIB::entPhySensorValue')
            ->pluck();

        $ddmIfIndexes = $entPhysical->mapTable(function (array $ent, int|string $index) use ($sensorValues): ?int {
            $descr = (string) ($ent['ENTITY-MIB::entPhysicalDescr'] ?? '');
            if (
                ! str_starts_with($descr, 'DOM ')
                || (! empty($sensorValues) && in_array((string) ($sensorValues[$index] ?? '-1000000000'), ['-1000000000', '-2147483648', '0'], true))
                || ! preg_match('/for\s+([^\s:]+)/i', $descr, $m)
            ) {
                return null;
            }

            return $this->findPort($m[1])?->ifIndex;
        })->filter()->keyBy(fn ($ifIndex) => $ifIndex);

        return $entPhysical->mapTable(function (array $ent, int|string $index) use ($ddmIfIndexes): ?Transceiver {
            $descr = (string) ($ent['ENTITY-MIB::entPhysicalDescr'] ?? '');
            if (empty($ent['ENTITY-MIB::entPhysicalModelName']) || ! str_starts_with($descr, 'Xcvr for ')) {
                return null;
            }

            $candidates = array_filter(array_unique([
                ! empty($ent['ENTITY-MIB::entPhysicalAlias']) ? (string) $ent['ENTITY-MIB::entPhysicalAlias'] : null,
                (string) preg_replace('/^Xcvr for ([^:\s]+).*$/', '$1', $descr),
            ]));

            $port = null;
            foreach ($candidates as $alias) {
                $port = $this->findPort($alias);
                if ($port instanceof Port) {
                    break;
                }
            }

            if (! $port instanceof Port) {
                return null;
            }

            $type = $ent['ENTITY-MIB::entPhysicalModelName'] ?? null;
            $cable = null;
            if (preg_match('/^Xcvr for ([^:]+): .* type (\S+) media (.+)$/', $descr, $m)) {
                $type = $m[3] !== 'Unknown' ? "{$m[2]} {$m[3]}" : $m[2];
                if (preg_match('/-CR\d*$/', $m[3])) {
                    $cable = 'Copper';
                }
            }

            return new Transceiver([
                'port_id' => (int) $port->port_id,
                'index' => (string) $index,
                'type' => $type,
                'vendor' => $ent['ENTITY-MIB::entPhysicalMfgName'] ?? null,
                'revision' => $ent['ENTITY-MIB::entPhysicalHardwareRev'] ?? null,
                'model' => $ent['ENTITY-MIB::entPhysicalModelName'] ?? null,
                'serial' => $ent['ENTITY-MIB::entPhysicalSerialNum'] ?? null,
                'cable' => $cable,
                'ddm' => $ddmIfIndexes->has($port->ifIndex),
                'entity_physical_index' => $port->ifIndex,
            ]);
        })->filter();
    }

    /**
     * Unnamed entities get a name from their description and the unit they belong to
     */
    protected function entitySensorDescr(int $index, array $entities): string
    {
        $descr = parent::entitySensorDescr($index, $entities);
        if ($descr !== '') {
            return $this->laneSensorDescr($descr, $entities);
        }

        $descr = $entities[$index]['entPhysicalDescr'] ?? '';
        if (preg_match('/(Input|Output) (voltage|current) sensor/i', $descr) || preg_match('/^(Power Supply|Hotspot|Inlet|Board)/i', $descr)) {
            $unit = $entities[substr_replace((string) $index, '000', -3)]['entPhysicalDescr'] ?? '';
            $descr = ucwords($unit) . ' ' . preg_replace('/(Voltage|Current|Power Supply) Sensor$/i', '', ucwords($descr));
        }

        return $this->laneSensorDescr(preg_replace('/(temp|temperature) sensor$/i', '', $descr), $entities);
    }

    /**
     * EOS names DOM sensors after the optical lane, Ethernet25/2 is lane 2 of the transceiver in Ethernet25.
     * That is not always a port: 4x 100G is Ethernet25/1, /3, /5 and /7 and without a breakout there is only Ethernet25/1.
     * The lanes are spread evenly over the ports, so name the sensor after the port that uses the lane.
     *
     * @param  array<int|string, array<string, string>>  $entities
     */
    private function laneSensorDescr(string $descr, array $entities): string
    {
        if (! preg_match('#^(DOM [\w -]+ for )([\w/]+)/(\d+)$#i', $descr, $matches)) {
            return $descr;
        }

        [, $sensor, $transceiver, $lane] = $matches;
        $names = array_column($entities, 'entPhysicalDescr');
        if (! in_array("Lane 0 for Xcvr for $transceiver", $names, true)) {
            return $descr; // Ethernet3/2 is port 2 of line card 3
        }

        $lanes = count(preg_grep("#^$sensor$transceiver/\d+$#i", $names));
        $ports = array_values(array_filter(
            array_map(fn (int $number): string => "$transceiver/$number", range(1, 12)),
            fn (string $name): bool => PortCache::getByIfName($name, $this->getDevice()) !== null,
        ));
        if ($ports === [] || $lanes < $lane || $lanes % count($ports) !== 0) {
            return $descr;
        }

        $port = $ports[intdiv(($lane - 1) * count($ports), $lanes)];

        return $port === "$transceiver/$lane" ? $descr : "$sensor$port lane $lane";
    }

    /**
     * DOM power is converted to dBm, limits come from ARISTA-ENTITY-SENSOR-MIB and sensors are grouped
     */
    protected function entitySensor(Sensor $sensor, array $entry): ?Sensor
    {
        // DOM power is reported in 0.1 µW, polling converts it the same way
        $toDbm = fn ($value): mixed => UserFuncHelper::apply('uw_to_dbm', $value / 10);
        $limitDbm = fn ($value): ?float => is_numeric($dbmValue = $toDbm($value)) ? round($dbmValue, 2) : null;
        $dbm = $sensor->sensor_class == 'power' && preg_match('/DOM [RT]x Power/i', $sensor->sensor_descr);

        if ($dbm) {
            $sensor->fill([
                'sensor_class' => 'dbm',
                'sensor_current' => $toDbm($entry['entPhySensorValue'] ?? 0),
                'sensor_divisor' => 10,
                'sensor_multiplier' => 1,
                'user_func' => 'uw_to_dbm',
            ]);
        }

        $thresholds = SnmpQuery::cache()->hideMib()->walk('ARISTA-ENTITY-SENSOR-MIB::aristaEntSensorThresholdTable')->table(1)[$sensor->sensor_index] ?? [];
        foreach ([
            'sensor_limit_low_warn' => 'aristaEntSensorThresholdLowWarning',
            'sensor_limit_low' => 'aristaEntSensorThresholdLowCritical',
            'sensor_limit_warn' => 'aristaEntSensorThresholdHighWarning',
            'sensor_limit' => 'aristaEntSensorThresholdHighCritical',
        ] as $limit => $oid) {
            $value = $thresholds[$oid] ?? null;
            if (is_numeric($value) && abs($value) != 1000000000) {
                $sensor->{$limit} = $dbm ? $limitDbm($value) : $value * $sensor->sensor_multiplier / $sensor->sensor_divisor;
            }
        }

        $descr = $sensor->sensor_descr;
        if (preg_match('/DOM /i', $descr)) {
            $sensor->group = 'SFPs';
            if (preg_match('/for\s+([^\s:]+)/i', $descr, $m)) {
                $port = $this->findPort($m[1]);
                if ($port instanceof Port) {
                    $sensor->entPhysicalIndex = (string) $port->ifIndex;
                    $sensor->entPhysicalIndex_measured = 'ports';
                    $sensor->group = 'transceiver';
                }
            }
        } elseif (preg_match('/PwrCon/', $descr)) {
            $unit = explode(' ', $descr)[0];
            $sensor->group = preg_match('/PwrCon[0-9]/', $unit) ? $unit : preg_replace('/PwrCon/i', '', $unit);
            $sensor->sensor_descr = preg_replace('/^.*?(PwrCon)[0-9]*/i', '', $descr);
        } elseif (preg_match('/^(Trident.*|Jericho[0-9]|FM6000)/i', $descr)) {
            $sensor->group = 'Platform';
        } elseif (preg_match('/^(Power|PSU)/i', $descr)) {
            $sensor->group = 'PSUs';
        } else {
            $sensor->group = 'System';
            $sensor->sensor_descr = Str::replaceLast('temp sensor', '', $descr);
        }

        return $sensor;
    }

    /**
     * Resolve an Arista port by ifName, falling back to /1 for channelized QSFP ports.
     */
    private function findPort(string $name): ?Port
    {
        return PortCache::getByIfName($name, $this->getDevice())
            ?? PortCache::getByIfName("$name/1", $this->getDevice());
    }
}
