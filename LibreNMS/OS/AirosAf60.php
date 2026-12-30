<?php

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessDistanceDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRateDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class AirosAf60 extends OS implements
    OSDiscovery,
    WirelessFrequencyDiscovery,
    WirelessDistanceDiscovery,
    WirelessRateDiscovery,
    WirelessRssiDiscovery,
    WirelessSnrDiscovery
{
    /**
     * Only the first station has sensors, their indexes do not identify a station.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('station', SensorType::State)]
    protected function discoverStationSensors(): Collection
    {
        $sensors = new Collection;
        $stations = SnmpQuery::numericIndex()->walk([
            'UI-AF60-MIB::af60StaTxMCS',
            'UI-AF60-MIB::af60StaRxMCS',
            'UI-AF60-MIB::af60StaActiveLink',
        ])->throwIfConnectionError()->valuesByIndex();

        $index = array_key_first($stations);
        if ($index === null) {
            return $sensors;
        }

        $station = $stations[$index];
        $mcsStates = [
            ['value' => 1, 'generic' => 2, 'descr' => '1X'],
            ['value' => 2, 'generic' => 2, 'descr' => '2X'],
            ['value' => 3, 'generic' => 1, 'descr' => '3X'],
            ['value' => 4, 'generic' => 1, 'descr' => '4X'],
            ['value' => 5, 'generic' => 0, 'descr' => '5X'],
            ['value' => 6, 'generic' => 0, 'descr' => '6X'],
            ['value' => 7, 'generic' => 0, 'descr' => '7X'],
            ['value' => 8, 'generic' => 0, 'descr' => '8X'],
            ['value' => 9, 'generic' => 0, 'descr' => '9X'],
        ];

        if (isset($station['UI-AF60-MIB::af60StaActiveLink'])) {
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.41112.1.11.1.3.1.2.$index",
                'sensor_index' => 1,
                'sensor_type' => 'af60StaActiveLink',
                'sensor_descr' => 'Active link',
                'sensor_current' => $station['UI-AF60-MIB::af60StaActiveLink'] === 'main' ? 1 : 2,
            ])->withStates([
                ['value' => 1, 'generic' => 0, 'descr' => 'Main'],
                ['value' => 2, 'generic' => 1, 'descr' => 'Backup'],
            ]));
        }

        if (isset($station['UI-AF60-MIB::af60StaTxMCS'])) {
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.41112.1.11.1.3.1.5.$index",
                'sensor_index' => 1,
                'sensor_type' => 'af60StaTxMCS',
                'sensor_descr' => 'TX MCS Rate',
                'sensor_current' => Number::cast($station['UI-AF60-MIB::af60StaTxMCS']),
            ])->withStates($mcsStates));
        }

        if (isset($station['UI-AF60-MIB::af60StaRxMCS'])) {
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.41112.1.11.1.3.1.6.$index",
                'sensor_index' => 2,
                'sensor_type' => 'af60StaRxMCS',
                'sensor_descr' => 'RX MCS Rate',
                'sensor_current' => Number::cast($station['UI-AF60-MIB::af60StaRxMCS']),
            ])->withStates($mcsStates));
        }

        return $sensors;
    }

    /**
     * Discover wireless frequency.  This is in GHz. Type is frequency.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[] Sensors
     */
    public function discoverWirelessFrequency(): array
    {
        $oid = '.1.3.6.1.4.1.41112.1.11.1.1.2.1'; // UI-AF60-MIB::af60Frequency.1

        return [
            new WirelessSensor(WirelessSensorType::Frequency, $this->getDeviceId(), $oid, 'airos-af60', 1, 'Radio Frequency'),
        ];
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessDistance(): array
    {
        $sensors = [];

        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'af60StaRemoteDistance', [], 'UI-AF60-MIB', 'ubnt', '-OteQUsb');

        foreach ($oids as $index => $entry) {
            $sensors[] = new WirelessSensor(WirelessSensorType::Distance, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.11.1.3.1.15.' . $index, 'airos-af60', 1, 'Distance', isset($entry['af60StaRemoteDistance']) ? $entry['af60StaRemoteDistance'] / 1000 : null, 1, 1000); //UI-AF60-MIB::af60StaRemoteDistance
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessRate(): array
    {
        $sensors = [];

        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'af60StaTxCapacity', [], 'UI-AF60-MIB', 'ubnt', '-OteQUsb');
        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'af60StaRxCapacity', $oids, 'UI-AF60-MIB', 'ubnt', '-OteQUsb');

        foreach ($oids as $index => $entry) {
            $sensors[] = new WirelessSensor(WirelessSensorType::Rate, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.11.1.3.1.7.' . $index, 'airos-af60-TX', 1, 'Tx Capacity', isset($entry['af60StaTxCapacity']) ? $entry['af60StaTxCapacity'] * 1000 : null, 1000); //UI-AF60-MIB::af60StaTxCapacity
            $sensors[] = new WirelessSensor(WirelessSensorType::Rate, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.11.1.3.1.8.' . $index, 'airos-af60-RX', 1, 'Rx Capacity', isset($entry['af60StaRxCapacity']) ? $entry['af60StaRxCapacity'] * 1000 : null, 1000); //UI-AF60-MIB::af60StaRxCapacity
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessRssi(): array
    {
        $sensors = [];

        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'af60StaRSSI', [], 'UI-AF60-MIB', 'ubnt', '-OteQUsb');
        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'af60StaRemoteRSSI', $oids, 'UI-AF60-MIB', 'ubnt', '-OteQUsb');

        foreach ($oids as $index => $entry) {
            $sensors[] = new WirelessSensor(WirelessSensorType::Rssi, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.11.1.3.1.3.' . $index, 'airos-af60-l', 1, 'Local RSSI', $entry['af60StaRSSI'], 1); //UI-AF60-MIB::af60StaRSSI
            $sensors[] = new WirelessSensor(WirelessSensorType::Rssi, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.11.1.3.1.18.' . $index, 'airos-af60-r', 1, 'Remote RSSI', $entry['af60StaRemoteRSSI'], 1); //UI-AF60-MIB::af60StaRemoteRSSI
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessSnr(): array
    {
        $sensors = [];

        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'af60StaSNR', [], 'UI-AF60-MIB', 'ubnt', '-OteQUsb');
        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'af60StaRemoteSNR', $oids, 'UI-AF60-MIB', 'ubnt', '-OteQUsb');

        foreach ($oids as $index => $entry) {
            $sensors[] = new WirelessSensor(WirelessSensorType::Snr, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.11.1.3.1.4.' . $index, 'airos-af60-l', 1, 'Local SNR', $entry['af60StaSNR'], 1); //UI-AF60-MIB::af60StaSNR
            $sensors[] = new WirelessSensor(WirelessSensorType::Snr, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.11.1.3.1.19.' . $index, 'airos-af60-r', 1, 'Remote SNR', $entry['af60StaRemoteSNR'], 1); //UI-AF60-MIB::af60StaRemoteSNR
        }

        return $sensors;
    }
}
