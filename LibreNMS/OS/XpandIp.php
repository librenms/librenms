<?php

/**
 * XpandIp.php
 *
 * Nera Evolution Series XPAND IP microwave radios (enterprise 2378)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Maikel de Boer
 * @author     Maikel de Boer <mdb@tampnet.com>
 */

namespace LibreNMS\OS;

use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class XpandIp extends OS implements WirelessPowerDiscovery, WirelessSnrDiscovery
{
    /** @var array<int|string, array{name: string, entity: string, value: string|null}>|null */
    private ?array $measurements = null;

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessPower(): array
    {
        return $this->discoverMeasurements(WirelessSensorType::Power, [
            'RF INPUT LEVEL' => 'RX Main',
            'RF INPUT LEVEL SPACE' => 'RX Diversity',
            'RF OUTPUT LEVEL' => 'TX',
        ]);
    }

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessSnr(): array
    {
        return $this->discoverMeasurements(WirelessSensorType::Snr, [
            'SNR' => 'SNR',
        ]);
    }

    /**
     * @param  array<string, string>  $wanted
     * @return array<int, WirelessSensor>
     */
    private function discoverMeasurements(WirelessSensorType $type, array $wanted): array
    {
        $sensors = [];
        foreach ($this->measurements() as $index => $measurement) {
            $label = $wanted[$measurement['name']] ?? null;
            if ($label === null) {
                continue;
            }

            $sensors[] = new WirelessSensor(
                $type,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1.5.' . $index,
                'xpand-ip',
                $this->sensorIndex($measurement['entity'], $measurement['name']),
                trim($this->entityLabel($measurement['entity']) . ' ' . $label),
                is_numeric($measurement['value']) ? (float) $measurement['value'] : null
            );
        }

        return $sensors;
    }

    /**
     * @return array<int|string, array{name: string, entity: string, value: string|null}>
     */
    private function measurements(): array
    {
        if ($this->measurements === null) {
            $table = SnmpQuery::numeric()->walk('.1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1')->throwIfConnectionError();
            $names = $table->pluck('.1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1.3');
            $entities = $table->pluck('.1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1.2');
            $values = $table->pluck('.1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1.5');

            $this->measurements = [];
            foreach ($names as $index => $name) {
                $this->measurements[$index] = [
                    'name' => (string) $name,
                    'entity' => (string) ($entities[$index] ?? ''),
                    'value' => isset($values[$index]) ? (string) $values[$index] : null,
                ];
            }
        }

        return $this->measurements;
    }

    private function sensorIndex(string $entity, string $name): string
    {
        $path = preg_replace('#^/?ne/#', '', $entity);

        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower("$path $name")), '-');
    }

    private function entityLabel(string $entity): string
    {
        if (preg_match('#frame-\d+/slot-\d+#', $entity, $matches)) {
            return $matches[0];
        }

        if (preg_match('#slot-\d+#', $entity, $matches)) {
            return $matches[0];
        }

        return trim($entity);
    }
}
