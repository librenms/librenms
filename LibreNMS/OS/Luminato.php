<?php

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use SnmpQuery;

class Luminato extends Generic
{
    protected function modifyPortData(array $rows): array
    {
        $connectors = SnmpQuery::enumStrings()->walk('IF-MIB::ifConnectorPresent')->throwIfFailed()->pluck();
        foreach ($rows as $index => &$row) {
            if (empty($row['ifOperStatus']) && isset($connectors[$index])) {
                $row['ifOperStatus'] = $connectors[$index] === 'true' ? 'up' : 'down';
            }
            if (isset($row['ifSpeed'])) {
                if ((int) $this->getDevice()->version >= 20) {
                    $row['ifHighSpeed'] = $row['ifSpeed'];
                } else {
                    unset($row['ifHighSpeed']);
                }
            }
        }

        return $rows;
    }

    /**
     * Bitrate of the output interfaces, the sensor type and limits depend on the module of the interface
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('output-bitrate', SensorType::Bitrate)]
    protected function discoverOutputBitrateSensors(): Collection
    {
        $sensors = new Collection;

        // the maximum is only reset automatically since version 10
        [$bitrate, $bitrateOid] = (int) $this->getDevice()->version < 10
            ? ['TELESTE-LUMINATO-MIB::transBitrate', '.1.3.6.1.4.1.3715.17.3.3.1.2']
            : ['TELESTE-LUMINATO-MIB::transBitrateMax', '.1.3.6.1.4.1.3715.17.3.3.1.4'];

        $interfaces = SnmpQuery::enumStrings()->walk([
            'TELESTE-LUMINATO-MIB::ifExtTable',
            $bitrate,
        ])->throwIfConnectionError()->valuesByIndex();
        $modules = SnmpQuery::walk('ENTITY-MIB::entPhysicalDescr')->throwIfConnectionError()->pluck();

        foreach ($interfaces as $index => $interface) {
            if (($interface['TELESTE-LUMINATO-MIB::ifExtDirection'] ?? null) !== 'output') {
                continue;
            }

            $slot = $interface['TELESTE-LUMINATO-MIB::ifExtModule'];
            $module = $modules[$slot] ?? 'unknown';
            // ASI and DVB modules, the others are QAM
            $maxBitrate = in_array($module, ['LAS-D', 'LCM-B', 'LRS-D', 'LRT-C']) ? 60000000 : 50000000;

            $sensors->push(new Sensor([
                'sensor_class' => 'bitrate',
                'sensor_oid' => "$bitrateOid.$index",
                'sensor_index' => $index,
                'sensor_type' => "Transfer_$module",
                'sensor_descr' => sprintf('%s output %02d.%02d.%02d', $module, $slot, $interface['TELESTE-LUMINATO-MIB::ifExtPhysInterface'], $interface['TELESTE-LUMINATO-MIB::ifExtLogiInterface']),
                'sensor_current' => $interface[$bitrate] ?? 0,
                'sensor_limit_low' => 0,
                'sensor_limit_low_warn' => $maxBitrate * 0.1,
                'sensor_limit_warn' => $maxBitrate * 0.8,
                'sensor_limit' => $maxBitrate,
                'group' => "Slot $slot",
            ]));
        }

        return $sensors;
    }
}
