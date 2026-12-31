<?php

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessClientsDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessDistanceDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Albentiaaos extends OS implements
    WirelessClientsDiscovery,
    WirelessDistanceDiscovery,
    WirelessFrequencyDiscovery,
    WirelessPowerDiscovery
{
    /**
     * The first sector with a target RSSI stands for the device. In PHP because yaml would use the last one.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('albentia-target-rssi', SensorType::Dbm)]
    protected function discoverTargetRssi(): Collection
    {
        foreach (SnmpQuery::cache()->walk('ALBENTIA-AS-MIB::radioInfoTable')->throwIfConnectionError()->table(1) as $idx => $row) {
            $rssi = $row['ALBENTIA-AS-MIB::radioInfoTargetRSSI'] ?? null;
            if (! is_numeric($rssi)) {
                continue;
            }

            return new Collection([
                new Sensor([
                    'sensor_class' => SensorType::Dbm->value,
                    'sensor_oid' => '.1.3.6.1.4.1.28087.12.10.10.5.1.7.' . $this->encodeStringIndex((string) $idx),
                    'sensor_index' => 'radioInfoTargetRSSI',
                    'sensor_type' => 'albentiaaos',
                    'sensor_descr' => 'Target RSSI',
                    'sensor_current' => $rssi,
                    // null clears the old limits when the user resets custom limits
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                ]),
            ]);
        }

        return new Collection;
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
                '.1.3.6.1.4.1.28087.12.10.2.1.0',
                'albentiaaos',
                0,
                'Registered users'
            ),
        ];
    }

    public function encodeStringIndex(string $idx): string
    {
        $out = (string) strlen($idx);
        foreach (str_split($idx) as $ch) {
            $out .= '.' . ord($ch);
        }

        return $out;
    }

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessFrequency(): array
    {
        $sensors = [];
        foreach (SnmpQuery::cache()->walk('ALBENTIA-AS-MIB::radioInfoTable')->table(1) as $idx => $row) {
            $freq = $row['ALBENTIA-AS-MIB::radioInfoFreq'] ?? null;
            if ($freq === null) {
                continue;
            }
            $color = (string) $idx;
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Frequency,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.28087.12.10.10.5.1.13.' . $this->encodeStringIndex($color),
                'albentiaaos',
                $color,
                'Sector ' . $color,
                (int) $freq
            );
        }

        return $sensors;
    }

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessDistance(): array
    {
        foreach (SnmpQuery::cache()->walk('ALBENTIA-AS-MIB::radioInfoTable')->table(1) as $idx => $row) {
            $dist = $row['ALBENTIA-AS-MIB::radioInfoDistance'] ?? null;
            if ($dist === null) {
                continue;
            }

            return [
                new WirelessSensor(
                    WirelessSensorType::Distance,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.28087.12.10.10.5.1.12.' . $this->encodeStringIndex((string) $idx),
                    'albentiaaos',
                    0,
                    'Distance',
                    (int) $dist,
                    1,
                    1000
                ),
            ];
        }

        return [];
    }

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessPower(): array
    {
        foreach (SnmpQuery::cache()->walk('ALBENTIA-AS-MIB::radioInfoTable')->table(1) as $idx => $row) {
            $tx = $row['ALBENTIA-AS-MIB::radioInfoTxPow'] ?? null;
            if ($tx === null) {
                continue;
            }

            return [
                new WirelessSensor(
                    WirelessSensorType::Power,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.28087.12.10.10.5.1.6.' . $this->encodeStringIndex((string) $idx),
                    'albentiaaos',
                    0,
                    'TxPow',
                    (int) $tx
                ),
            ];
        }

        return [];
    }
}
