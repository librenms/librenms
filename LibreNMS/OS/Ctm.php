<?php

declare(strict_types=1);

/**
 * Ctm.php
 *
 * CTM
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
 */

namespace LibreNMS\OS;

use App\Models\Sensor;
use App\Models\StateTranslation;
use Illuminate\Database\Eloquent\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\OS;
use SnmpQuery;

class Ctm extends OS
{
    /**
     * In PHP because one value holds the states of all ports, see pollSensors()
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ctm-port-state', SensorType::State)]
    protected function discoverPortStateSensors(): Collection
    {
        $response = SnmpQuery::get([
            'CTMMIBCUSTOM::portOnM.0',
            'CTMMIBCUSTOM::portSyncM.0',
            'CTMMIBCUSTOM::portOnS.0',
            'CTMMIBCUSTOM::portSyncS.0',
        ])->throwIfConnectionError();

        $sensors = new Collection;

        foreach (array_filter(explode(',', $response->value('CTMMIBCUSTOM::portOnM.0')), is_numeric(...)) as $index => $state) {
            $port = $index + 1;
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => '.1.3.6.1.4.1.25868.1.12.0',
                'sensor_index' => $port,
                'sensor_type' => 'portOnM',
                'sensor_descr' => "Master Port Enabled $port",
                'sensor_current' => $state,
                'entPhysicalIndex' => $port,
            ])->withStates([
                StateTranslation::define('Power On', 1, Severity::Ok),
                StateTranslation::define('Power Off', 0, Severity::Warning),
            ]));
        }

        foreach (array_filter(explode(',', $response->value('CTMMIBCUSTOM::portSyncM.0')), is_numeric(...)) as $index => $state) {
            $port = $index + 1;
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => '.1.3.6.1.4.1.25868.1.13.0',
                'sensor_index' => $port,
                'sensor_type' => 'portSyncM',
                'sensor_descr' => "Master Port Sync Status $port",
                'sensor_current' => $state,
                'entPhysicalIndex' => $port,
            ])->withStates([
                StateTranslation::define('Sync Enabled', 1, Severity::Ok),
                StateTranslation::define('Sync Off', 0, Severity::Warning),
            ]));
        }

        foreach (array_filter(explode(',', $response->value('CTMMIBCUSTOM::portOnS.0')), is_numeric(...)) as $index => $state) {
            $port = $index + 1;
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => '.1.3.6.1.4.1.25868.1.29.0',
                'sensor_index' => $port,
                'sensor_type' => 'portOnS',
                'sensor_descr' => "Slave Port Enabled $port",
                'sensor_current' => $state,
                'entPhysicalIndex' => $port,
            ])->withStates([
                StateTranslation::define('Power On', 1, Severity::Ok),
                StateTranslation::define('Power Off', 0, Severity::Warning),
            ]));
        }

        foreach (array_filter(explode(',', $response->value('CTMMIBCUSTOM::portSyncS.0')), is_numeric(...)) as $index => $state) {
            $port = $index + 1;
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => '.1.3.6.1.4.1.25868.1.30.0',
                'sensor_index' => $port,
                'sensor_type' => 'portSyncS',
                'sensor_descr' => "Slave Port Sync Status $port",
                'sensor_current' => $state,
                'entPhysicalIndex' => $port,
            ])->withStates([
                StateTranslation::define('Sync Enabled', 1, Severity::Ok),
                StateTranslation::define('Sync Off', 0, Severity::Warning),
            ]));
        }

        return $sensors;
    }

    /**
     * Port states are a comma separated list, the sensor index is the port
     */
    public function pollSensors(Collection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        foreach ($sensors->where('sensor_class', 'state')->whereIn('sensor_type', ['portOnM', 'portSyncM', 'portSyncS', 'portOnS']) as $sensor) {
            if (isset($values[$sensor->sensor_id])) {
                $values[$sensor->sensor_id] = explode(',', (string) $values[$sensor->sensor_id])[(int) $sensor->sensor_index - 1] ?? null;
            }
        }

        return array_filter($values, fn ($value): bool => $value !== null);
    }
}
