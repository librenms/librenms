<?php

namespace LibreNMS\OS;

use App\Models\Sensor;
use App\Models\StateTranslation;
use Illuminate\Support\Collection;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessDistanceDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessQualityDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRateDiscovery;
use LibreNMS\OS;
use LibreNMS\Ports\IfMibParser;
use SnmpQuery;

class AirosAfLtu extends OS implements
    OSDiscovery,
    WirelessDistanceDiscovery,
    WirelessFrequencyDiscovery,
    WirelessPowerDiscovery,
    WirelessQualityDiscovery,
    WirelessRateDiscovery
{
    /**
     * Discover wireless frequency.  This is in Hz. Type is frequency.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[] Sensors
     */
    public function discoverWirelessFrequency(): array
    {
        $oid = '.1.3.6.1.4.1.41112.1.10.1.2.2.0'; //UBNT-AFLTU-MIB::afLTUFrequency.1

        return [
            new WirelessSensor(WirelessSensorType::Frequency, $this->getDeviceId(), $oid, 'airos-af-ltu', 1, 'Radio Frequency'),
        ];
    }

    /**
     * Discover wireless distance.  This is in kilometers. Type is distance.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return array Sensors
     */
    public function discoverWirelessDistance(): array
    {
        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'afLTUStaRemoteDistance', [], 'UBNT-AFLTU-MIB', null, '-OteQUsb');

        foreach ($oids as $index => $entry) {
            return [
                new WirelessSensor(WirelessSensorType::Distance, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.10.1.4.1.23.' . $index, 'airos-af-ltu', 1, 'Distance', isset($entry['afLTUStaRemoteDistance']) ? $entry['afLTUStaRemoteDistance'] / 1000 : null, 1, 1000), //UBNT-AFLTU-MIB::afLTUStaRemoteDistance
            ];
        }

        return [];
    }

    /**
     * Discover wireless tx or rx power. This is in dBm. Type is power.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     */
    public function discoverWirelessPower(): array
    {
        $sensors = [];

        $tx_eirp_oid = '.1.3.6.1.4.1.41112.1.10.1.2.6.0'; //UBNT-AFLTU-MIB::afLTUTxEIRP

        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'afLTUStaRxPower0', [], 'UBNT-AFLTU-MIB', null, '-OteQUsb');
        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'afLTUStaRxPower1', $oids, 'UBNT-AFLTU-MIB', null, '-OteQUsb');
        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'afLTUStaIdealRxPower0', $oids, 'UBNT-AFLTU-MIB', null, '-OteQUsb');
        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'afLTUStaIdealRxPower1', $oids, 'UBNT-AFLTU-MIB', null, '-OteQUsb');

        foreach ($oids as $index => $entry) {
            $sensors[] = new WirelessSensor(WirelessSensorType::Power, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.10.1.4.1.5.' . $index, 'airos-af-ltu-rx-chain-0', 1, 'RX Power Chain 0', $entry['afLTUStaRxPower0']); //UBNT-AFLTU-MIB::afLTUStaRxPower0
            $sensors[] = new WirelessSensor(WirelessSensorType::Power, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.10.1.4.1.6.' . $index, 'airos-af-ltu-rx-chain-1', 1, 'RX Power Chain 1', $entry['afLTUStaRxPower1']); //UBNT-AFLTU-MIB::afLTUStaRxPower1
            $sensors[] = new WirelessSensor(WirelessSensorType::Power, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.10.1.4.1.7.' . $index, 'airos-af-ltu-ideal-rx-chain-0', 1, 'RX Ideal Power Chain 0', $entry['afLTUStaIdealRxPower0']); //UBNT-AFLTU-MIB::afLTUStaIdealRxPower0
            $sensors[] = new WirelessSensor(WirelessSensorType::Power, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.10.1.4.1.8.' . $index, 'airos-af-ltu-ideal-rx-chain-1', 1, 'RX Ideal Power Chain 1', $entry['afLTUStaIdealRxPower1']); //UBNT-AFLTU-MIB::afLTUStaIdealRxPower1
            break;
        }

        $sensors[] = new WirelessSensor(WirelessSensorType::Power, $this->getDeviceId(), $tx_eirp_oid, 'airos-af-ltu-tx-eirp', 1, 'TX EIRP');

        return $sensors;
    }

    /**
     * Discover wireless quality. This is a percent. Type is quality.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[] Sensors
     */
    public function discoverWirelessQuality(): array
    {
        $sensors = [];

        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'afLTUStaRxPowerLevel0', [], 'UBNT-AFLTU-MIB', null, '-OteQUsb');
        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'afLTUStaRxPowerLevel1', $oids, 'UBNT-AFLTU-MIB', null, '-OteQUsb');

        foreach ($oids as $index => $entry) {
            $sensors[] = new WirelessSensor(WirelessSensorType::Quality, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.10.1.4.1.9.' . $index, 'airos-af-ltu-level-rx-chain-0', 1, 'Signal Level Chain 0', $entry['afLTUStaRxPowerLevel0']); //UBNT-AFLTU-MIB::afLTUStaRxPowerLevel0
            $sensors[] = new WirelessSensor(WirelessSensorType::Quality, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.10.1.4.1.10.' . $index, 'airos-af-ltu-level-rx-chain-1', 1, 'Signal Level Chain 1', $entry['afLTUStaRxPowerLevel1']); //UBNT-AFLTU-MIB::afLTUStaRxPowerLevel1
            break;
        }

        return $sensors;
    }

    /**
     * Discover wireless rate. This is in bps. Type is rate.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessRate(): array
    {
        $sensors = [];

        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'afLTUStaTxCapacity', [], 'UBNT-AFLTU-MIB', null, '-OteQUsb');
        $oids = snmpwalk_cache_oid($this->getDeviceArray(), 'afLTUStaRxCapacity', $oids, 'UBNT-AFLTU-MIB', null, '-OteQUsb');

        foreach ($oids as $index => $entry) {
            $sensors[] = new WirelessSensor(WirelessSensorType::Rate, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.10.1.4.1.3.' . $index, 'airos-af-ltu-tx', 1, 'TX Rate', isset($entry['afLTUStaTxCapacity']) ? $entry['afLTUStaTxCapacity'] * 1000 : null, 1000); //UBNT-AFLTU-MIB::afLTUStaTxCapacity
            $sensors[] = new WirelessSensor(WirelessSensorType::Rate, $this->getDeviceId(), '.1.3.6.1.4.1.41112.1.10.1.4.1.4.' . $index, 'airos-af-ltu-rx', 1, 'RX Rate', isset($entry['afLTUStaRxCapacity']) ? $entry['afLTUStaRxCapacity'] * 1000 : null, 1000); //UBNT-AFLTU-MIB::afLTUStaRxCapacity
            break;
        }

        return $sensors;
    }

    /**
     * In PHP because only the first connected station is used, like for the wireless sensors.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('modulation-rates', SensorType::State)]
    protected function discoverModulationRateSensors(): Collection
    {
        $sensors = new Collection;
        $stations = SnmpQuery::numericIndex()->walk([
            'UBNT-AFLTU-MIB::afLTUStaTxRate',
            'UBNT-AFLTU-MIB::afLTUStaRxRate',
        ])->throwIfConnectionError()->valuesByIndex();

        $index = array_key_first($stations);
        if ($index === null) {
            return $sensors;
        }

        $station = $stations[$index];

        if (isset($station['UBNT-AFLTU-MIB::afLTUStaTxRate'])) {
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.41112.1.10.1.4.1.1.$index",
                'sensor_index' => 1,
                'sensor_type' => 'afLTUStaTxRate',
                'sensor_descr' => 'TX Modulation Rate',
                'sensor_current' => $station['UBNT-AFLTU-MIB::afLTUStaTxRate'],
            ])->withStates([
                StateTranslation::define('1X (QPSK+SFBC)', 1, Severity::Error),
                StateTranslation::define('2X (QPSK)', 2, Severity::Error),
                StateTranslation::define('4X (16QAM)', 4, Severity::Warning),
                StateTranslation::define('6X (64QAM)', 6, Severity::Warning),
                StateTranslation::define('8X (256QAM)', 8, Severity::Ok),
                StateTranslation::define('10X (1024QAM)', 10, Severity::Ok),
                StateTranslation::define('12X (4096QAM)', 12, Severity::Ok),
            ]));
        }

        if (isset($station['UBNT-AFLTU-MIB::afLTUStaRxRate'])) {
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.41112.1.10.1.4.1.2.$index",
                'sensor_index' => 2,
                'sensor_type' => 'afLTUStaRxRate',
                'sensor_descr' => 'RX Modulation Rate',
                'sensor_current' => $station['UBNT-AFLTU-MIB::afLTUStaRxRate'],
            ])->withStates([
                StateTranslation::define('1X (QPSK+SFBC)', 1, Severity::Error),
                StateTranslation::define('2X (QPSK)', 2, Severity::Error),
                StateTranslation::define('4X (16QAM)', 4, Severity::Warning),
                StateTranslation::define('6X (64QAM)', 6, Severity::Warning),
                StateTranslation::define('8X (256QAM)', 8, Severity::Ok),
                StateTranslation::define('10X (1024QAM)', 10, Severity::Ok),
                StateTranslation::define('12X (4096QAM)', 12, Severity::Ok),
            ]));
        }

        return $sensors;
    }

    protected function modifyPortData(array $rows): array
    {
        $oids = ['UBNT-AFLTU-MIB::afLTUethConnected.0'];
        if ($this->getDevice()->polling()->snmp()->version !== 'v1') {
            $oids[] = 'UBNT-AFLTU-MIB::afLTUethRxBytes.0';
            $oids[] = 'UBNT-AFLTU-MIB::afLTUethTxBytes.0';
        }
        $ethernet = SnmpQuery::enumStrings()->get($oids)->throwIfConnectionError()->valuesByIndex()[0] ?? [];
        foreach ($rows as $index => $row) {
            if (($row['ifDescr'] ?? '') !== 'eth0') {
                continue;
            }
            if (! isset($ethernet['UBNT-AFLTU-MIB::afLTUethConnected'])) {
                unset($rows[$index]);
                continue;
            }
            $rows[$index] = [
                'ifOperStatus' => $ethernet['UBNT-AFLTU-MIB::afLTUethConnected'] === 'connected' ? 'up' : 'down',
                'ifHighSpeed' => 1000,
            ] + IfMibParser::map($ethernet, [
                'ifHCInOctets' => 'UBNT-AFLTU-MIB::afLTUethRxBytes', 'ifHCOutOctets' => 'UBNT-AFLTU-MIB::afLTUethTxBytes',
            ]) + $row;
            break;
        }

        return $rows;
    }
}
