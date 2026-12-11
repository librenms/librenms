<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessErrorsDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRateDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\OS;
use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class HorizonQuantum extends OS implements
    WirelessSnrDiscovery,
    WirelessPowerDiscovery,
    WirelessRssiDiscovery,
    WirelessErrorsDiscovery,
    WirelessRateDiscovery
{
    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessSnr(): array
    {
        $index = snmpwalk_group($this->getDeviceArray(), 'hzQtmModemIndex', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        $data = snmpwalk_group($this->getDeviceArray(), 'hzQtmModemSNR', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        $sensors = [];
        foreach ($data as $oid => $snr_value) {
            if ($snr_value['hzQtmModemSNR'] != '-99') {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Snr,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.7262.2.4.5.2.1.1.8.' . $index[$oid]['hzQtmModemIndex'],
                    'horizon-quantum',
                    $oid,
                    $oid . ' SNR',
                    null,
                    1,
                    10
                );
            }
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessPower(): array
    {
        $index = snmpwalk_group($this->getDeviceArray(), 'hzQtmRadioIndex', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        $data = snmpwalk_group($this->getDeviceArray(), 'hzQtmRadioActualTransmitPowerdBm', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        $sensors = [];
        foreach ($data as $oid => $power_value) {
            if ($power_value['hzQtmRadioActualTransmitPowerdBm'] != '-99') {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Power,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.7262.2.4.5.4.1.1.19.' . $index[$oid]['hzQtmRadioIndex'],
                    'horizon-quantum-tx',
                    $oid,
                    $oid . ' TX Power',
                    null,
                    1,
                    10
                );
            }
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessRssi(): array
    {
        $index = snmpwalk_group($this->getDeviceArray(), 'hzQtmModemIndex', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        $data = snmpwalk_group($this->getDeviceArray(), 'hzQtmModemChannelizedRSL', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        $sensors = [];
        foreach ($data as $oid => $rssi_value) {
            if ($rssi_value['hzQtmModemChannelizedRSL'] != '-99') {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Rssi,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.7262.2.4.5.2.1.1.3.' . $index[$oid]['hzQtmModemIndex'],
                    'horizon-quantum',
                    $oid,
                    $oid . ' RSSI',
                    null,
                    1,
                    10
                );
            }
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessErrors(): array
    {
        $index = snmpwalk_group($this->getDeviceArray(), 'hzQtmWirelessEnetPortIndex', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        $data = snmpwalk_group($this->getDeviceArray(), 'hzQtmWirelessEnetPortRxFramesErrors', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        $sensors = [];
        foreach ($data as $oid => $errors_value) {
            if ($errors_value['hzQtmWirelessEnetPortRxFramesErrors'] != '-99') {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Errors,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.7262.2.4.5.2.3.1.4.' . $index[$oid]['hzQtmWirelessEnetPortIndex'],
                    'horizon-quantum-rx',
                    $oid,
                    $oid . ' Rx Errors'
                );
            }
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessRate(): array
    {
        $sensors = [];
        $index = snmpwalk_group($this->getDeviceArray(), 'hzQtmModemIndex', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');

        $data = snmpwalk_group($this->getDeviceArray(), 'hzQtmModemRxSpeed', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        foreach ($data as $oid => $rate_value) {
            if ($rate_value['hzQtmModemRxSpeed'] != '-99') {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Rate,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.7262.2.4.5.2.1.1.6.' . $index[$oid]['hzQtmModemIndex'],
                    'horizon-quantum-rx',
                    $oid,
                    $oid . ' Rx Rate',
                    null,
                    1,
                    10
                );
            }
        }

        $data = snmpwalk_group($this->getDeviceArray(), 'hzQtmModemTxSpeed', 'DRAGONWAVE-HORIZON-QUANTUM-MIB');
        foreach ($data as $oid => $rate_value) {
            if ($rate_value['hzQtmModemTxSpeed'] != '-99') {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Rate,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.7262.2.4.5.2.1.1.7.' . $index[$oid]['hzQtmModemIndex'],
                    'horizon-quantum-tx',
                    $oid,
                    $oid . ' Tx Rate',
                    null,
                    1,
                    10
                );
            }
        }

        return $sensors;
    }

    protected function discoverPortRows(): array
    {
        $rows = parent::discoverPortRows();
        $ethernet = SnmpQuery::walk(['DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortConfigTable', 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortStatusTable'])->throwIfFailed()->valuesByIndex();

        return $this->withEthernetPorts($rows, $ethernet);
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $rows = parent::pollPortRows($ports, $selected);
        $ethernet = SnmpQuery::walk(['DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortConfigTable', 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortStatusTable', 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortStatsTable'])->throwIfFailed()->valuesByIndex();

        return $this->withEthernetPorts($rows, $ethernet);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<array-key, array<string, mixed>>  $ethernet
     * @return array<int, array<string, mixed>>
     */
    private function withEthernetPorts(array $rows, array $ethernet): array
    {
        foreach ($ethernet as $row) {
            if (! isset($row['DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortIndex'])) {
                continue;
            }
            $index = (int) $row['DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortIndex'];
            $rows[$index] = IfMibRow::map($row, [
                'ifName' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortName',
                'ifDescr' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortName',
                'ifMtu' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortMaxFrameSize',
                'ifInOctets' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortRxBytes',
                'ifOutOctets' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortTxBytes',
                'ifInUcastPkts' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortRxUcastPkts',
                'ifOutUcastPkts' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortTxUcastPkts',
                'ifInNUcastPkts' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortRxNUcastPkts',
                'ifOutNUcastPkts' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortTxNUcastPkts',
                'ifInErrors' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortRxErrors',
                'ifOutErrors' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortTxErrors',
                'ifInDiscards' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortRxDiscards',
                'ifOutDiscards' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortTxDiscards',
                'ifInUnknownProtos' => 'DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortRxUnknownProtos',
            ]) + [
                'ifOperStatus' => ($row['DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortLinkStatus'] ?? 0) == 2 ? 'up' : 'down',
                'ifAdminStatus' => ($row['DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortAdminState'] ?? 0) == 1 ? 'up' : 'down',
                'ifHighSpeed' => [1 => 10, 100, 1000, 1000][$row['DRAGONWAVE-HORIZON-QUANTUM-MIB::hzQtmEnetPortSpeed'] ?? 0] ?? null,
            ] + ($rows[$index] ?? []);
        }

        return $rows;
    }
}
