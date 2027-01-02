<?php

/**
 * Cisco.php
 *
 * Base Cisco OS for Cisco based devices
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
 * @copyright  2018 Jose Augusto Cardoso
 * @copyright  2025 Peca Nesovanovic
 * @copyright  2025 Tony Murray
 * @author     Peca Nesovanovic <peca.nesovanovic@sattrakt.com>
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS\Shared;

use App\Facades\LibrenmsConfig;
use App\Facades\PortCache;
use App\Models\BgpPeer;
use App\Models\BgpPeerCbgp;
use App\Models\Component;
use App\Models\Device;
use App\Models\EntPhysical;
use App\Models\MacAccounting;
use App\Models\Mempool;
use App\Models\PortsFdb;
use App\Models\PortsNac;
use App\Models\PortVlan;
use App\Models\Processor;
use App\Models\Qos;
use App\Models\Sensor;
use App\Models\Sla;
use App\Models\Storage;
use App\Models\Transceiver;
use App\Models\Vlan;
use App\Models\Vrf;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Discovery\BgpAddressFamilyDiscovery;
use LibreNMS\Interfaces\Discovery\MacAccountingDiscovery;
use LibreNMS\Interfaces\Discovery\MempoolsDiscovery;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\ProcessorDiscovery;
use LibreNMS\Interfaces\Discovery\QosDiscovery;
use LibreNMS\Interfaces\Discovery\SlaDiscovery;
use LibreNMS\Interfaces\Discovery\StorageDiscovery;
use LibreNMS\Interfaces\Discovery\StpInstanceDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Interfaces\Discovery\VlanDiscovery;
use LibreNMS\Interfaces\Discovery\VlanPortDiscovery;
use LibreNMS\Interfaces\Discovery\VpnTunnelDiscovery;
use LibreNMS\Interfaces\Polling\MacAccountingPolling;
use LibreNMS\Interfaces\Polling\NacPolling;
use LibreNMS\Interfaces\Polling\QosPolling;
use LibreNMS\Interfaces\Polling\SlaPolling;
use LibreNMS\Interfaces\Polling\VpnTunnelPolling;
use LibreNMS\OS;
use LibreNMS\OS\Traits\CiscoCdpMib;
use LibreNMS\OS\Traits\CiscoEntitySensorMib;
use LibreNMS\OS\Traits\CiscoVpnTunnels;
use LibreNMS\OS\Traits\YamlOSDiscovery;
use LibreNMS\Ports\IfMibParser;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\Bgp;
use LibreNMS\Util\IP;
use LibreNMS\Util\Mac;
use LibreNMS\Util\Oid;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class Cisco extends OS implements
    BgpAddressFamilyDiscovery,
    OSDiscovery,
    SlaDiscovery,
    StpInstanceDiscovery,
    ProcessorDiscovery,
    QosDiscovery,
    MacAccountingDiscovery,
    MacAccountingPolling,
    MempoolsDiscovery,
    NacPolling,
    QosPolling,
    SlaPolling,
    StorageDiscovery,
    TransceiverDiscovery,
    VlanDiscovery,
    VlanPortDiscovery,
    VpnTunnelDiscovery,
    VpnTunnelPolling
{
    use CiscoCdpMib;
    use CiscoEntitySensorMib;
    use CiscoVpnTunnels;
    use YamlOSDiscovery {
        YamlOSDiscovery::discoverOS as discoverYamlOS;
    }
    use OS\Traits\EntityMib {
        OS\Traits\EntityMib::discoverEntityPhysical as discoverBaseEntityPhysical;
    }

    private Collection $qosIdxToParent;
    protected ?string $entityVendorTypeMib = 'CISCO-ENTITY-VENDORTYPE-OID-MIB';

    public function discoverOS(Device $device): void
    {
        // yaml discovery overrides this
        if ($this->hasYamlDiscovery('os')) {
            $this->discoverYamlOS($device);

            return;
        }

        $device->serial = $this->getMainSerial();
        $hardware = null;

        if (preg_match('/^Cisco IOS Software, .+? Software \([^\-]+-([^\-]+)-\w\),.+?Version ([^, ]+)/', $device->sysDescr, $regexp_result)) {
            $device->features = $regexp_result[1];
            $device->version = $regexp_result[2];
        } elseif (preg_match('/Cisco Internetwork Operating System Software\s+IOS \(tm\) [^ ]+ Software \([^\-]+-([^\-]+)-\w\),.+?Version ([^, ]+)/', $device->sysDescr, $regexp_result)) {
            $device->features = $regexp_result[1];
            $device->version = $regexp_result[2];
        } elseif (preg_match('/^Cisco IOS Software \[([^\]]+)\],.+Software \(([^\)]+)\), Version ([^, ]+)/', $device->sysDescr, $regexp_result)) {
            $device->features = $regexp_result[1];
            $device->version = $regexp_result[2] . ' ' . $regexp_result[3];
        } elseif (preg_match('/^Cisco IOS Software.*?, .+? Software(\, )?([\s\w\d]+)? \([^\-]+-([\w\d]+)-\w\), Version ([^,]+)/', $device->sysDescr, $regexp_result)) {
            $device->features = $regexp_result[3];
            $device->version = $regexp_result[4];
            $hardware = $regexp_result[2];
            $tmp = preg_split('/\\r\\n|\\r|\\n/', $device->version);
            if (! empty($tmp[0])) {
                $device->version = $tmp[0];
            }
        }

        $oids = [
            'entPhysicalModelName.1',
            'entPhysicalContainedIn.1',
            'entPhysicalName.1',
            'entPhysicalSoftwareRev.1',
            'entPhysicalModelName.1000',
            'entPhysicalModelName.1001',
            'entPhysicalContainedIn.1000',
            'entPhysicalContainedIn.1001',
        ];

        $data = SnmpQuery::mibs(['ENTITY-MIB', 'OLD-CISCO-CHASSIS-MIB'])->hideMib()->get($oids)->valuesByIndex();

        if (isset($data[1]['entPhysicalContainedIn']) && $data[1]['entPhysicalContainedIn'] == '0') {
            if (! empty($data[1]['entPhysicalSoftwareRev'])) {
                $device->version = $data[1]['entPhysicalSoftwareRev'];
            }
            if (! empty($data[1]['entPhysicalName'])) {
                $hardware = $data[1]['entPhysicalName'];
            }
            if (! empty($data[1]['entPhysicalModelName'])) {
                $hardware = $data[1]['entPhysicalModelName'];
            }
        }

        if ((empty($hardware) || preg_match('/Switch System/', (string) $hardware) || preg_match('/MIDPLANE/', (string) $hardware)) && ! empty($data[1000]['entPhysicalModelName'])) {
            $hardware = $data[1000]['entPhysicalModelName'];
        } elseif ((empty($hardware) || preg_match('/Virtual Stack/', (string) $hardware)) && ! empty($data[1000]['entPhysicalModelName'])) {
            $hardware = $data[1000]['entPhysicalModelName'];
        } elseif ((empty($hardware) || preg_match('/Virtual Stack/', (string) $hardware)) && ! empty($data[1000]['entPhysicalModelName'])) {
            $hardware = $data[1000]['entPhysicalModelName'];
        } elseif (empty($hardware) && isset($data[1000]['entPhysicalContainedIn'])) {
            $hardware = $data[$data[1000]['entPhysicalContainedIn']]['entPhysicalName'] ?? null;
        } elseif ((preg_match('/stack/i', $hardware ?? '') || empty($hardware)) && ! empty($data[1001]['entPhysicalModelName'])) {
            $hardware = $data[1001]['entPhysicalModelName'];
        } elseif (empty($hardware) && isset($data[1001]['entPhysicalContainedIn'])) {
            $hardware = $data[$data[1001]['entPhysicalContainedIn']]['entPhysicalName'] ?? null;
        }

        $device->hardware = $hardware;
        if (empty($device->hardware) && $device->sysObjectID) {
            $device->hardware = SnmpQuery::mibDir('cisco')->mibs(['SNMPv2-MIB', 'CISCO-PRODUCTS-MIB'])->hideMib()->translate($device->sysObjectID);
        }
    }

    public function discoverMempools()
    {
        if ($this->hasYamlDiscovery('mempools')) {
            return parent::discoverMempools(); // yaml
        }

        /** @var Collection<Mempool> $mempools */
        $mempools = new Collection();
        $cemp = SnmpQuery::walk('CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolTable')->valuesByIndex();
        $entPhysicalName = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalName')->pluck();

        foreach ($cemp as $index => $entry) {
            if (is_numeric($entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolUsed'] ?? null) && ($entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolValid'] ?? null) == 1) {
                [$entPhysicalIndex] = explode('.', (string) $index);
                $descr = ucwords((isset($entPhysicalName[$entPhysicalIndex]) ? "{$entPhysicalName[$entPhysicalIndex]} - " : '') . ($entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolName'] ?? ''));
                $descr = trim(str_replace(['Cisco ', 'Network Processing Engine'], '', $descr), ' -');

                $mempools->push(new Mempool([
                    'mempool_index' => $index,
                    'entPhysicalIndex' => $entPhysicalIndex,
                    'mempool_type' => 'cemp',
                    'mempool_class' => 'system',
                    'mempool_precision' => 1,
                    'mempool_descr' => $descr,
                    'mempool_used_oid' => isset($entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolHCUsed']) ? ".1.3.6.1.4.1.9.9.221.1.1.1.1.18.$index" : ".1.3.6.1.4.1.9.9.221.1.1.1.1.7.$index",
                    'mempool_free_oid' => isset($entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolHCFree']) ? ".1.3.6.1.4.1.9.9.221.1.1.1.1.20.$index" : ".1.3.6.1.4.1.9.9.221.1.1.1.1.8.$index",
                    'mempool_perc_warn' => 90,
                    'mempool_largestfree' => $entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolHCLargestFree'] ?? $entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolLargestFree'] ?? null,
                    'mempool_lowestfree' => $entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolHCLowestFree'] ?? $entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolLowestFree'] ?? null,
                ])->fillUsage($entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolHCUsed'] ?? $entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolUsed'], null, $entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolHCFree'] ?? $entry['CISCO-ENHANCED-MEMPOOL-MIB::cempMemPoolFree']));
            }
        }

        if ($mempools->isNotEmpty()) {
            return $mempools;
        }

        $cmp = snmpwalk_cache_oid($this->getDeviceArray(), 'ciscoMemoryPool', [], 'CISCO-MEMORY-POOL-MIB');
        foreach (Arr::wrap($cmp) as $index => $entry) {
            if (is_numeric($entry['ciscoMemoryPoolUsed']) && is_numeric($index)) {
                $mempools->push(new Mempool([
                    'mempool_index' => $index,
                    'mempool_type' => 'cmp',
                    'mempool_class' => 'system',
                    'mempool_precision' => 1,
                    'mempool_descr' => $entry['ciscoMemoryPoolName'],
                    'mempool_used_oid' => ".1.3.6.1.4.1.9.9.48.1.1.1.5.$index",
                    'mempool_free_oid' => ".1.3.6.1.4.1.9.9.48.1.1.1.6.$index",
                    'mempool_perc_warn' => 90,
                    'mempool_largestfree' => $entry['ciscoMemoryPoolLargestFree'] ?? null,
                ])->fillUsage($entry['ciscoMemoryPoolUsed'], null, $entry['ciscoMemoryPoolFree']));
            }
        }

        if ($mempools->isNotEmpty()) {
            return $mempools;
        }

        $cpm = SnmpQuery::cache()->walk('CISCO-PROCESS-MIB::cpmCPUTotalTable')->table(1);

        foreach ($cpm as $index => $entry) {
            if (isset($entry['CISCO-PROCESS-MIB::cpmCPUMemoryFree']) && is_numeric($entry['CISCO-PROCESS-MIB::cpmCPUMemoryFree'])) {
                $cpu = $entPhysicalName[$entry['CISCO-PROCESS-MIB::cpmCPUTotalPhysicalIndex'] ?? 'none'] ?? "Processor $index";

                $mempools->push(new Mempool([
                    'mempool_index' => $index,
                    'mempool_type' => 'cpm',
                    'mempool_class' => 'system',
                    'mempool_precision' => 1024,
                    'mempool_descr' => "$cpu Memory",
                    'mempool_used_oid' => empty($entry['CISCO-PROCESS-MIB::cpmCPUMemoryHCUsed']) ? ".1.3.6.1.4.1.9.9.109.1.1.1.1.12.$index" : ".1.3.6.1.4.1.9.9.109.1.1.1.1.17.$index",
                    'mempool_free_oid' => empty($entry['CISCO-PROCESS-MIB::cpmCPUMemoryHCFree']) ? ".1.3.6.1.4.1.9.9.109.1.1.1.1.13.$index" : ".1.3.6.1.4.1.9.9.109.1.1.1.1.19.$index",
                    'mempool_perc_warn' => 90,
                    'mempool_lowestfree' => $entry['CISCO-PROCESS-MIB::cpmCPUMemoryHCLowest'] ?? $entry['CISCO-PROCESS-MIB::cpmCPUMemoryLowest'] ?? null,
                ])->fillUsage(
                    empty($entry['CISCO-PROCESS-MIB::cpmCPUMemoryHCUsed']) ? $entry['CISCO-PROCESS-MIB::cpmCPUMemoryUsed'] : $entry['CISCO-PROCESS-MIB::cpmCPUMemoryHCUsed'],
                    null,
                    empty($entry['CISCO-PROCESS-MIB::cpmCPUMemoryHCFree']) ? $entry['CISCO-PROCESS-MIB::cpmCPUMemoryFree'] : $entry['CISCO-PROCESS-MIB::cpmCPUMemoryHCFree']
                ));
            }
        }

        return $mempools;
    }

    public function discoverEntityPhysical(): Collection
    {
        $inventory = $this->discoverBaseEntityPhysical();

        $os = $this->getDevice()->os;

        // discover cellular device info
        if ($os == 'ios' || $os == 'iosxe') {
            $cellData = SnmpQuery::hideMib()->walk('CISCO-WAN-3G-MIB::c3gGsmIdentityTable');
            $baseIndex = $inventory->max('entPhysicalIndex'); // maintain compatability with buggy old code

            foreach ($cellData->table(1) as $index => $entry) {
                if (isset($entry['c3gImsi'])) {
                    $inventory->push(new EntPhysical([
                        'entPhysicalIndex' => ++$baseIndex,
                        'entPhysicalDescr' => $entry['c3gImsi'],
                        'entPhysicalVendorType' => 'sim',
                        'entPhysicalContainedIn' => $index,
                        'entPhysicalClass' => 'module',
                        'entPhysicalParentRelPos' => '-1',
                        'entPhysicalName' => 'sim',
                        'entPhysicalModelName' => 'IMSI',
                        'entPhysicalIsFRU' => 'true',
                    ]));
                }

                if (isset($entry['c3gImei'])) {
                    $inventory->push(new EntPhysical([
                        'entPhysicalIndex' => ++$baseIndex,
                        'entPhysicalDescr' => $entry['c3gImei'],
                        'entPhysicalVendorType' => 'modem',
                        'entPhysicalContainedIn' => $index,
                        'entPhysicalClass' => 'module',
                        'entPhysicalParentRelPos' => '-1',
                        'entPhysicalName' => 'modem',
                        'entPhysicalModelName' => 'IMEI',
                        'entPhysicalIsFRU' => 'false',
                    ]));
                }

                if (isset($entry['c3gIccId'])) {
                    $inventory->push(new EntPhysical([
                        'entPhysicalIndex' => ++$baseIndex,
                        'entPhysicalDescr' => $entry['c3gIccId'],
                        'entPhysicalVendorType' => 'sim',
                        'entPhysicalContainedIn' => $index,
                        'entPhysicalClass' => 'module',
                        'entPhysicalParentRelPos' => '-1',
                        'entPhysicalName' => 'sim',
                        'entPhysicalModelName' => 'ICCID',
                        'entPhysicalIsFRU' => 'true',
                    ]));
                }
            }
        }

        return $inventory;
    }

    /**
     * Returns a Collection of Processor models that have been discovered
     *
     * @return Collection<Processor>
     */
    public function discoverProcessors(): Collection
    {
        $processors = $this->discoverYamlProcessors();
        if ($processors->isNotEmpty()) {
            return $processors;
        }

        $processors_data = SnmpQuery::cache()->walk('CISCO-PROCESS-MIB::cpmCPUTotalTable')->table(1);
        $processors_data = SnmpQuery::walk('CISCO-PROCESS-MIB::cpmCoreTable')->table(1, $processors_data);
        $processors = [];

        foreach ($processors_data as $index => $entry) {
            $descr = null;

            if (is_numeric($entry['CISCO-PROCESS-MIB::cpmCPUTotal5minRev'] ?? null)) {
                $usage_oid = '.1.3.6.1.4.1.9.9.109.1.1.1.1.8.' . $index;
                $usage = $entry['CISCO-PROCESS-MIB::cpmCPUTotal5minRev'];
            } elseif (is_numeric($entry['CISCO-PROCESS-MIB::cpmCPUTotal5min'] ?? null)) {
                $usage_oid = '.1.3.6.1.4.1.9.9.109.1.1.1.1.5.' . $index;
                $usage = $entry['CISCO-PROCESS-MIB::cpmCPUTotal5min'];
            } else {
                continue; // skip bad data
            }

            if (isset($entry['CISCO-PROCESS-MIB::cpmCPUTotalPhysicalIndex'])) {
                $descr = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalName')->pluck()[$entry['CISCO-PROCESS-MIB::cpmCPUTotalPhysicalIndex']] ?? null;
            }

            if (empty($descr)) {
                $descr = "Processor $index";
            }

            if (isset($entry['CISCO-PROCESS-MIB::cpmCore5min']) && is_array($entry['CISCO-PROCESS-MIB::cpmCore5min'])) {
                // This CPU has data per individual core
                foreach ($entry['CISCO-PROCESS-MIB::cpmCore5min'] as $core_index => $core_usage) {
                    $processors[] = new Processor([
                        'processor_type' => 'cpm',
                        'processor_oid' => ".1.3.6.1.4.1.9.9.109.1.1.2.1.5.$index.$core_index",
                        'processor_index' => "$index.$core_index",
                        'processor_descr' => "$descr: Core $core_index",
                        'processor_precision' => 1,
                        'hrDeviceIndex' => null,
                        'processor_perc_warn' => null,
                        'processor_usage' => $core_usage,
                    ]);
                }
            } else {
                $processors[] = new Processor([
                    'processor_type' => 'cpm',
                    'processor_oid' => $usage_oid,
                    'processor_index' => $index,
                    'processor_descr' => $descr,
                    'processor_precision' => 1,
                    'hrDeviceIndex' => null,
                    'processor_perc_warn' => null,
                    'processor_usage' => $usage,
                ]);
            }
        }

        if ($processors === []) {
            // fallback for pre-12.0 IOS and PIX without CISCO-PROCESS-MIB
            $processors[] = new Processor([
                'processor_type' => 'ios',
                'processor_oid' => '.1.3.6.1.4.1.9.2.1.58.0', // OLD-CISCO-CPU-MIB::avgBusy5
                'processor_index' => 0,
                'processor_descr' => 'Processor',
                'processor_precision' => 1,
                'processor_usage' => SnmpQuery::numeric()->get('.1.3.6.1.4.1.9.2.1.58.0')->value(),
            ]);
        }

        // QFP processors (Forwarding Processors)
        /*
         * .2 OID suffix is for 1 min SMA ('oneMinute')
         * .3 OID suffix is for 5 min SMA ('fiveMinute')
         * Could be dynamically changed to appropriate value if config had pol interval value
         */
        $qfp_data = SnmpQuery::numeric()->walk('CISCO-ENTITY-QFP-MIB::ceqfpUtilProcessingLoad')->values();

        foreach ($qfp_data as $qfp_usage_oid => $qfp_usage) {
            if (! str_ends_with($qfp_usage_oid, '.3') || ! is_numeric($qfp_usage)) {
                continue;
            }

            $entQfpPhysicalIndex = explode('.', substr($qfp_usage_oid, strlen('.1.3.6.1.4.1.9.9.715.1.1.6.1.14.')))[0];
            $qfp_descr = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalName')->pluck()[$entQfpPhysicalIndex] ?? null;

            $processors[] = new Processor([
                'processor_type' => 'qfp',
                'processor_oid' => $qfp_usage_oid,
                'processor_index' => $entQfpPhysicalIndex . '.3',
                'processor_descr' => $qfp_descr ?? "QFP $entQfpPhysicalIndex",
                'processor_precision' => 1,
                'processor_usage' => $qfp_usage,
            ]);
        }

        return collect($processors);
    }

    public function discoverSlas(): Collection
    {
        $slas = new Collection();

        $sla_data = snmpwalk_cache_oid($this->getDeviceArray(), 'rttMonCtrl', [], 'CISCO-RTTMON-MIB', null, '-OQUsx');

        if (! empty($sla_data)) {
            $sla_data = snmpwalk_cache_oid($this->getDeviceArray(), 'rttMonLatestRttOperCompletionTime', $sla_data, 'CISCO-RTTMON-MIB');
        }

        foreach ($sla_data as $index => $sla_config) {
            if (empty($sla_config['rttMonCtrlAdminRttType'])) {
                continue; // skip garbage entries
            }

            $slas->push(new Sla([
                'sla_nr' => $index,
                'owner' => $sla_config['rttMonCtrlAdminOwner'] ?? '',
                'tag' => $this->getSlaTag($sla_config),
                'rtt_type' => $sla_config['rttMonCtrlAdminRttType'],
                'rtt' => $sla_config['rttMonLatestRttOperCompletionTime'] ?? null,
                'status' => ($sla_config['rttMonCtrlAdminStatus'] == 'active') ? 1 : 0,
                'opstatus' => ($sla_config['rttMonLatestRttOperSense'] == 'ok') ? 0 : 2,
            ]));
        }

        return $slas;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function getSlaTag(array $data): string
    {
        if (! empty($data['rttMonCtrlAdminTag'])) {
            return $data['rttMonCtrlAdminTag'];
        }

        switch ($data['rttMonCtrlAdminRttType']) {
            case 'http':
                return $data['rttMonEchoAdminURL'] ?? '';
            case 'dns':
                return $data['rttMonEchoAdminTargetAddressString'] ?? '';
            case 'icmpjitter':
            case 'echo':
                return IP::fromHexString($data['rttMonEchoAdminTargetAddress'], true) ?? '';
            case 'jitter':
                $tag = IP::fromHexString($data['rttMonEchoAdminTargetAddress'], true) . ':' . $data['rttMonEchoAdminTargetPort'];
                if (isset($data['rttMonEchoAdminCodecType']) && $data['rttMonEchoAdminCodecType'] != 'notApplicable') {
                    $tag .= ' (' . $data['rttMonEchoAdminCodecType'] . ' @ ' . $data['rttMonEchoAdminCodecInterval'] . 'ms)';
                }

                return $tag;
            default:
                return '';
        }
    }

    public function discoverStorage(): Collection
    {
        $devices = SnmpQuery::walk('CISCO-FLASH-MIB::ciscoFlashDeviceName')->pluck();

        return SnmpQuery::walk('CISCO-FLASH-MIB::ciscoFlashPartitionTable')
            ->mapTable(function ($data, $ciscoFlashDeviceIndex, $ciscoFlashPartitionIndex) use ($devices): Storage {
                $index = "$ciscoFlashDeviceIndex.$ciscoFlashPartitionIndex";
                $size = $data['CISCO-FLASH-MIB::ciscoFlashPartitionSize'] == 4294967295
                    ? $data['CISCO-FLASH-MIB::ciscoFlashPartitionSizeExtended']
                    : $data['CISCO-FLASH-MIB::ciscoFlashPartitionSize'];

                if ($data['CISCO-FLASH-MIB::ciscoFlashPartitionFreeSpace'] == 4294967295) {
                    $free = $data['CISCO-FLASH-MIB::ciscoFlashPartitionFreeSpaceExtended'];
                    $free_oid = ".1.3.6.1.4.1.9.9.10.1.1.4.1.1.14.$index";
                } else {
                    $free = $data['CISCO-FLASH-MIB::ciscoFlashPartitionFreeSpace'];
                    $free_oid = ".1.3.6.1.4.1.9.9.10.1.1.4.1.1.5.$index";
                }

                $descr = $devices[$ciscoFlashDeviceIndex] ?? '';
                if ($descr != $data['CISCO-FLASH-MIB::ciscoFlashPartitionName']) {
                    $descr .= '(' . $data['CISCO-FLASH-MIB::ciscoFlashPartitionName'] . ')';
                }
                $descr .= ':';

                return new Storage([
                    'type' => 'cisco-flash',
                    'storage_descr' => $descr,
                    'storage_index' => $index,
                    'storage_type' => 'FlashMemory',
                    'storage_free_oid' => $free_oid,
                    'storage_units' => 1,
                ])->fillUsage(total: $size, free: $free);
            });
    }

    public function pollNac(): Collection
    {
        $nac = new Collection();

        $portAuthSessionEntry = snmpwalk_cache_oid($this->getDeviceArray(), 'cafSessionEntry', [], 'CISCO-AUTH-FRAMEWORK-MIB', null, '-OQUsx');
        if (! empty($portAuthSessionEntry)) {
            $cafSessionMethodsInfoEntry = collect(snmpwalk_cache_oid($this->getDeviceArray(), 'cafSessionMethodsInfoEntry', [], 'CISCO-AUTH-FRAMEWORK-MIB', null, '-OQUsx'))->mapWithKeys(function ($item, $key): array {
                $key_parts = explode('.', $key);
                $key = implode('.', array_slice($key_parts, 0, 2)); // remove the auth method

                return [$key => ['method' => $key_parts[2], 'authc_status' => $item['cafSessionMethodState']]];
            });

            // update the DB
            foreach ($portAuthSessionEntry as $index => $portAuthSessionEntryParameters) {
                [$ifIndex, $auth_id] = explode('.', str_replace("'", '', $index));
                $session_info = $cafSessionMethodsInfoEntry->get($ifIndex . '.' . $auth_id);
                $mac_address = Mac::parse($portAuthSessionEntryParameters['cafSessionClientMacAddress'] ?? '')->hex();

                $nac->put($mac_address, new PortsNac([
                    'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                    'mac_address' => $mac_address,
                    'auth_id' => $auth_id,
                    'domain' => $portAuthSessionEntryParameters['cafSessionDomain'] ?? '',
                    'username' => $portAuthSessionEntryParameters['cafSessionAuthUserName'] ?? '',
                    'ip_address' => (string) IP::fromHexString($portAuthSessionEntryParameters['cafSessionClientAddress'] ?? '', true),
                    'host_mode' => $portAuthSessionEntryParameters['cafSessionAuthHostMode'] ?? '',
                    'authz_status' => $portAuthSessionEntryParameters['cafSessionStatus'] ?? '',
                    'authz_by' => $portAuthSessionEntryParameters['cafSessionAuthorizedBy'] ?? '',
                    'timeout' => $portAuthSessionEntryParameters['cafSessionTimeout'] ?? '',
                    'time_left' => $portAuthSessionEntryParameters['cafSessionTimeLeft'] ?? null,
                    'vlan' => $portAuthSessionEntryParameters['cafSessionAuthVlan'] ?? null,
                    'authc_status' => $session_info['authc_status'] ?? '',
                    'method' => $session_info['method'] ?? '',
                ]));
            }
        }

        return $nac;
    }

    public function pollSlas($slas): void
    {
        $device = $this->getDeviceArray();

        $data = snmpwalk_group($device, 'rttMonLatestRttOperTable', 'CISCO-RTTMON-MIB');
        $data = snmpwalk_group($device, 'rttMonLatestOper', 'CISCO-RTTMON-MIB', 1, $data);
        $data = snmpwalk_group($device, 'rttMonEchoAdminNumPackets', 'CISCO-RTTMON-MIB', 1, $data);
        $data = snmpwalk_group($device, 'rttMonLatestIcmpJitterOperTable', 'CISCO-RTTMON-ICMP-MIB', 1, $data);

        $time_offset = time() - $this->getDevice()->uptime;

        foreach ($slas as $sla) {
            $sla_id = $sla->sla_id;
            $sla_nr = $sla->sla_nr;
            $rtt_type = $sla->rtt_type;

            // Lets process each SLA
            if (! isset($data[$sla_nr]['rttMonLatestRttOperTime'])) {
                continue;
            }
            $unixtime = intval($data[$sla_nr]['rttMonLatestRttOperTime'] / 100 + $time_offset);
            $time = date('Y-m-d H:i:s', $unixtime);

            // Save data
            $sla->rtt = $data[$sla_nr]['rttMonLatestRttOperCompletionTime'];
            // Use Nagios Status codes. 0: Good, 2: Critical
            $sla->opstatus = $data[$sla_nr]['rttMonLatestRttOperSense'] == 1 ? 0 : 2;

            Log::info('SLA ' . $sla_nr . ': ' . $rtt_type . ' ' . $sla['owner'] . ' ' . $sla['tag'] . '... ' . $sla->rtt . 'ms at ' . $time);

            $collected = ['rtt' => $sla->rtt];

            // Let's gather some per-type fields.
            switch ($rtt_type) {
                case 'jitter':
                    $jitter = [
                        'PacketLossSD' => $data[$sla_nr]['rttMonLatestJitterOperPacketLossSD'],
                        'PacketLossDS' => $data[$sla_nr]['rttMonLatestJitterOperPacketLossDS'],
                        'PacketOutOfSequence' => $data[$sla_nr]['rttMonLatestJitterOperPacketOutOfSequence'] ?? null,
                        'PacketMIA' => $data[$sla_nr]['rttMonLatestJitterOperPacketMIA'] ?? null,
                        'PacketLateArrival' => $data[$sla_nr]['rttMonLatestJitterOperPacketLateArrival'],
                        'MOS' => isset($data[$sla_nr]['rttMonLatestJitterOperMOS']) ? intval($data[$sla_nr]['rttMonLatestJitterOperMOS']) / 100 : null,
                        'ICPIF' => $data[$sla_nr]['rttMonLatestJitterOperICPIF'] ?? null,
                        'OWAvgSD' => $data[$sla_nr]['rttMonLatestJitterOperOWAvgSD'] ?? null,
                        'OWAvgDS' => $data[$sla_nr]['rttMonLatestJitterOperOWAvgDS'] ?? null,
                        'AvgSDJ' => $data[$sla_nr]['rttMonLatestJitterOperAvgSDJ'] ?? null,
                        'AvgDSJ' => $data[$sla_nr]['rttMonLatestJitterOperAvgDSJ'] ?? null,
                    ];
                    $rrd_name = ['sla', $sla_nr, $rtt_type];
                    $rrd_def = RrdDefinition::make()
                        ->addDataset('PacketLossSD', 'GAUGE', 0)
                        ->addDataset('PacketLossDS', 'GAUGE', 0)
                        ->addDataset('PacketOutOfSequence', 'GAUGE', 0)
                        ->addDataset('PacketMIA', 'GAUGE', 0)
                        ->addDataset('PacketLateArrival', 'GAUGE', 0)
                        ->addDataset('MOS', 'GAUGE', 0)
                        ->addDataset('ICPIF', 'GAUGE', 0)
                        ->addDataset('OWAvgSD', 'GAUGE', 0)
                        ->addDataset('OWAvgDS', 'GAUGE', 0)
                        ->addDataset('AvgSDJ', 'GAUGE', 0)
                        ->addDataset('AvgDSJ', 'GAUGE', 0);
                    $tags = ['rrd_name' => $rrd_name, 'rrd_def' => $rrd_def, 'sla_nr' => $sla_nr, 'rtt_type' => $rtt_type];
                    app('Datastore')->put($device, 'sla', $tags, $jitter);
                    $collected = array_merge($collected, $jitter);
                    // Additional rrd for total number packet in sla
                    $numPackets = [
                        'NumPackets' => $data[$sla_nr]['rttMonEchoAdminNumPackets'],
                    ];
                    $rrd_name = ['sla', $sla_nr, 'NumPackets'];
                    $rrd_def = RrdDefinition::make()
                        ->addDataset('NumPackets', 'GAUGE', 0);
                    $tags = ['rrd_name' => $rrd_name, 'rrd_def' => $rrd_def, 'sla_nr' => $sla_nr, 'rtt_type' => $rtt_type];
                    app('Datastore')->put($device, 'sla', $tags, $numPackets);
                    $collected = array_merge($collected, $numPackets);
                    break;
                case 'icmpjitter':
                    // icmpJitter data is placed at different locations in MIB tree, possibly based on IOS version
                    // First look for values as originally implemented in lnms (from CISCO-RTTMON-MIB), then look for OIDs defined in CISCO-RTTMON-ICMP-MIB
                    // This MIGHT mix values if a device presents some data from one and some from the other

                    $icmpjitter = [
                        'PacketLoss' => $data[$sla_nr]['rttMonLatestJitterOperPacketLossSD'] ?? $data[$sla_nr]['rttMonLatestIcmpJitterPktLoss'],
                        'PacketOosSD' => $data[$sla_nr]['rttMonLatestJitterOperPacketOutOfSequence'] ?? $data[$sla_nr]['rttMonLatestIcmpJPktOutSeqBoth'],
                        // No equivalent found in CISCO-RTTMON-ICMP-MIB, return null
                        'PacketOosDS' => $data[$sla_nr]['rttMonLatestJitterOperPacketMIA'] ?? null,
                        'PacketLateArrival' => $data[$sla_nr]['rttMonLatestJitterOperPacketLateArrival'] ?? $data[$sla_nr]['rttMonLatestIcmpJitterPktLateA'],
                        'JitterAvgSD' => $data[$sla_nr]['rttMonLatestJitterOperAvgSDJ'] ?? $data[$sla_nr]['rttMonLatestIcmpJitterAvgSDJ'],
                        'JitterAvgDS' => $data[$sla_nr]['rttMonLatestJitterOperAvgDSJ'] ?? $data[$sla_nr]['rttMonLatestIcmpJitterAvgDSJ'],
                        'LatencyOWAvgSD' => $data[$sla_nr]['rttMonLatestJitterOperOWAvgSD'] ?? $data[$sla_nr]['rttMonLatestIcmpJitterOWAvgSD'],
                        'LatencyOWAvgDS' => $data[$sla_nr]['rttMonLatestJitterOperOWAvgDS'] ?? $data[$sla_nr]['rttMonLatestIcmpJitterOWAvgDS'],
                        'JitterIAJOut' => $data[$sla_nr]['rttMonLatestJitterOperIAJOut'] ?? $data[$sla_nr]['rttMonLatestIcmpJitterIAJOut'],
                        'JitterIAJIn' => $data[$sla_nr]['rttMonLatestJitterOperIAJIn'] ?? $data[$sla_nr]['rttMonLatestIcmpJitterIAJIn'],
                    ];
                    $rrd_name = ['sla', $sla_nr, $rtt_type];
                    $rrd_def = RrdDefinition::make()
                        ->addDataset('PacketLoss', 'GAUGE', 0)
                        ->addDataset('PacketOosSD', 'GAUGE', 0)
                        ->addDataset('PacketOosDS', 'GAUGE', 0)
                        ->addDataset('PacketLateArrival', 'GAUGE', 0)
                        ->addDataset('JitterAvgSD', 'GAUGE', 0)
                        ->addDataset('JitterAvgDS', 'GAUGE', 0)
                        ->addDataset('LatencyOWAvgSD', 'GAUGE', 0)
                        ->addDataset('LatencyOWAvgDS', 'GAUGE', 0)
                        ->addDataset('JitterIAJOut', 'GAUGE', 0)
                        ->addDataset('JitterIAJIn', 'GAUGE', 0);
                    $tags = ['rrd_name' => $rrd_name, 'rrd_def' => $rrd_def, 'sla_nr' => $sla_nr, 'rtt_type' => $rtt_type];
                    app('Datastore')->put($device, 'sla', $tags, $icmpjitter);
                    $collected = array_merge($collected, $icmpjitter);
                    break;
            }

            d_echo('The following datasources were collected for #' . $sla['sla_nr'] . ":\n");
            d_echo($collected);
        }
    }

    public function discoverStpInstances(?string $vlan = null): Collection
    {
        $vlans = $this->getDevice()->vlans;
        $instances = new Collection;

        //get Cisco stpxSpanningTreeType
        $stpxSpanningTreeType = SnmpQuery::enumStrings()->hideMib()->get('CISCO-STP-EXTENSIONS-MIB::stpxSpanningTreeType.0')->throwIfConnectionError()->value();

        // attempt to discover context based vlan instances
        foreach ($vlans->isEmpty() ? [null] : $vlans as $vlan) {
            $vlan = (empty($vlan->vlan_vlan) || $vlan->vlan_vlan == '1') ? null : (string) $vlan->vlan_vlan;
            try {
                $instance = parent::discoverStpInstances($vlan);
            } catch (SnmpConnectionException $e) {
                if ($vlan === null) {
                    throw $e;
                }

                continue; // some devices never answer for certain VLANs
            }

            if (isset($instance[0]) && $instance[0]->protocolSpecification == 'unknown') {
                $instance[0]->protocolSpecification = $stpxSpanningTreeType;
            }
            $instances = $instances->merge($instance);
        }

        return $instances;
    }

    protected function getMainSerial()
    {
        $serial_output = SnmpQuery::mibs(['ENTITY-MIB', 'OLD-CISCO-CHASSIS-MIB'])->hideMib()->get([
            'entPhysicalSerialNum.1',
            'entPhysicalSerialNum.1000',
            'entPhysicalSerialNum.1001',
        ])->valuesByIndex();

        if (! empty($serial_output[1]['entPhysicalSerialNum'])) {
            return $serial_output[1]['entPhysicalSerialNum'];
        }
        if (! empty($serial_output[1000]['entPhysicalSerialNum'])) {
            return $serial_output[1000]['entPhysicalSerialNum'];
        }
        if (! empty($serial_output[1001]['entPhysicalSerialNum'])) {
            return $serial_output[1001]['entPhysicalSerialNum'];
        }

        return null;
    }

    public function discoverTransceivers(): Collection
    {
        // use data collected by entPhysical module if available
        $arrayOfContainers = ['cevContainerSFP', 'cevContainerGbic', 'cevContainer10GigBasePort', 'cevContainerTransceiver', 'cevContainerXFP', 'cevContainer40GigBasePort', 'cevContainerCFP', 'cevContainerCXP', 'cevContainerCPAK', 'cevContainerNCS4KSFP', 'cevContainerQSFP', 'cevContainerQSFP28SR', 'cevContainerQSFP28LR', 'cevContainerQSFP28CR', 'cevContainerQSFP28AOC', 'cevContainerQSFP28CWDM', 'cevContainerNonCiscoQSFP28SR', 'cevContainerNonCiscoQSFP28LR', 'cevContainerNonCiscoQSFP28CR', 'cevContainerNonCiscoQSFP28AOC', 'cevContainerNonCiscoQSFP28CWDM', 'cevContainerQSFPDD', 'cevPortGigEthernet', 'cevPortSseBreakout100GePort'];

        $dbSfpCages = $this->getDevice()->entityPhysical()->whereIn('entPhysicalVendorType', $arrayOfContainers)->pluck('ifIndex', 'entPhysicalIndex');
        if ($dbSfpCages->isNotEmpty()) {
            $data = $this->getDevice()->entityPhysical()->whereIn('entPhysicalContainedIn', $dbSfpCages->keys())->get()->map(function ($ent) use ($dbSfpCages) {
                if (empty($ent->ifIndex) && $dbSfpCages->has($ent->entPhysicalContainedIn)) {
                    $ent->ifIndex = $dbSfpCages->get($ent->entPhysicalContainedIn);
                    if (empty($ent->ifIndex)) {
                        // Lets try to find the 1st subentity with an ifIndex below this one and use it. Some (most?) ISR and ASR on IOSXE at least are behaving like this.
                        $ent->ifIndex = $this->getDevice()->entityPhysical()->where('entPhysicalContainedIn', '=', $ent->entPhysicalIndex)->whereNotNull('ifIndex')->first()?->ifIndex;
                    }
                }

                return $ent;
            })->keyBy('entPhysicalIndex');

            // Modules mounted directly on a port (e.g. NX-OS: port -> SFP module).
            // These are not children of any container in the list above, so add
            // them here. The parent must be a port: a module below another module
            // (e.g. an IDPROM child) is not a transceiver.
            $portIfIndexes = $this->getDevice()->entityPhysical()->where('entPhysicalClass', 'port')->whereNotNull('ifIndex')->pluck('ifIndex', 'entPhysicalIndex');
            $portModules = $this->getDevice()->entityPhysical()->where('entPhysicalClass', 'module')->whereIn('entPhysicalContainedIn', $portIfIndexes->keys())->get();
            foreach ($portModules as $ent) {
                if ($data->has($ent->entPhysicalIndex)) {
                    continue;
                }
                if (empty($ent->ifIndex)) {
                    $ent->ifIndex = $portIfIndexes->get($ent->entPhysicalContainedIn);
                }
                $data->put($ent->entPhysicalIndex, $ent);
            }
        } else {
            // fetch data via snmp
            $snmpData = SnmpQuery::hideMib()->mibs(['CISCO-ENTITY-VENDORTYPE-OID-MIB'])->walk('ENTITY-MIB::entPhysicalTable')->table(1);
            if (empty($snmpData)) {
                return new Collection;
            }

            $snmpData = collect(SnmpQuery::hideMib()->mibs(['IF-MIB'])->walk('ENTITY-MIB::entAliasMappingIdentifier')->table(1, $snmpData));
            $sfpCages = $snmpData->filter(fn ($ent): bool => isset($ent['entPhysicalVendorType']) && in_array($ent['entPhysicalVendorType'], $arrayOfContainers));
            $dataFilter = $snmpData->filter(fn ($ent) => $sfpCages->has($ent['entPhysicalContainedIn'] ?? null));
            $data = $dataFilter->map(function ($e, $e_index) use ($snmpData) {
                $e['entPhysicalIndex'] = $e_index;
                if (isset($e['entAliasMappingIdentifier'][0])) {
                    $e['ifIndex'] = $this->entAliasIfIndex($e);
                } else {
                    // Lets try to find the 1st subentity with an ifIndex below this one and use it. Some (most?) ISR and ASR on IOSXE at least are behaving like this.
                    $sibling = $snmpData->filter(fn ($ent, $ent_index): bool => ($ent['entPhysicalContainedIn'] == $e_index) && isset($ent['entAliasMappingIdentifier'][0]))->first();
                    // If we found one, let's use this ifindex
                    if ($sibling) {
                        $e['ifIndex'] = $this->entAliasIfIndex($sibling);
                    }
                }

                return $e;
            });

            // Same port-mounted modules, from the live walk. The module itself
            // has no alias mapping; its port parent does.
            $portModules = $snmpData->filter(function ($ent, $ent_index) use ($snmpData): bool {
                if (! $this->isEntPhysicalClass($ent['entPhysicalClass'] ?? null, 'module', 9)) {
                    return false;
                }
                $parent = $snmpData[$ent['entPhysicalContainedIn'] ?? null] ?? null;
                if ($parent === null || ! $this->isEntPhysicalClass($parent['entPhysicalClass'] ?? null, 'port', 10)) {
                    return false;
                }

                return $this->entAliasIfIndex($parent) !== null;
            })->map(function (array $e, int|string $e_index) use ($snmpData): array {
                $e['entPhysicalIndex'] = $e_index;
                $e['ifIndex'] ??= $this->entAliasIfIndex($e) ?? $this->entAliasIfIndex($snmpData[$e['entPhysicalContainedIn']]);

                return $e;
            });
            foreach ($portModules as $portModuleIndex => $portModule) {
                if (! $data->has($portModuleIndex)) {
                    $data->put($portModuleIndex, $portModule);
                }
            }
        }

        return $data->map(function ($ent, $index): Transceiver {
            $ifIndex = $ent['ifIndex'] ?? null;

            return new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                'index' => $index,
                'type' => $ent['entPhysicalDescr'] ?? null,
                'vendor' => $ent['entPhysicalMfgName'] ?? null,
                'revision' => $ent['entPhysicalHardwareRev'] ?? null,
                'model' => $ent['entPhysicalModelName'] ?? null,
                'date' => $ent['entPhysicalMfgDate'] ?? null,
                'serial' => $ent['entPhysicalSerialNum'] ?? null,
                'entity_physical_index' => $ent['entPhysicalIndex'],
            ]);
        });
    }

    /**
     * ENTITY-MIB enums arrive as integers (9), names ('module') or
     * name(number) strings ('module(9)') depending on the walk.
     */
    private function isEntPhysicalClass(mixed $value, string $name, int $number): bool
    {
        if (is_numeric($value)) {
            return (int) $value === $number;
        }
        $value = strtolower(trim((string) $value));

        return $value === $name || $value === "$name($number)";
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function entAliasIfIndex(array $entity): ?int
    {
        $oid = $entity['entAliasMappingIdentifier'][0] ?? null;
        if (! is_string($oid) || ! preg_match('/ifIndex[\[.](\d+)/', $oid, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    public function discoverQos(): Collection
    {
        $this->qosIdxToParent = new Collection();
        $qos = new Collection();

        // SNMP lookup tables
        $servicePolicies = SnmpQuery::hideMib()->walk('CISCO-CLASS-BASED-QOS-MIB::cbQosServicePolicyTable')->table(1);
        $policyMaps = SnmpQuery::hideMib()->walk('CISCO-CLASS-BASED-QOS-MIB::cbQosPolicyMapCfgTable')->table(1);
        $classMaps = SnmpQuery::hideMib()->walk('CISCO-CLASS-BASED-QOS-MIB::cbQosCMCfgTable')->table(1);
        $matchStatements = SnmpQuery::hideMib()->walk('CISCO-CLASS-BASED-QOS-MIB::cbQosMatchStmtCfgTable')->table(1);
        $qosObjects = SnmpQuery::hideMib()->walk('CISCO-CLASS-BASED-QOS-MIB::cbQosObjectsTable')->table(2);

        // Iterate over a 2 level table with keys of the policy ID, then the object ID
        foreach ($qosObjects as $policyId => $spObjects) {
            // Policy level settings
            $policySettings = $servicePolicies[$policyId] ?? null;
            if (! is_array($policySettings)) {
                continue;
            }

            $direction = $policySettings['cbQosPolicyDirection'] ?? null;

            foreach ($spObjects as $objectId => $qosObject) {
                $qosObjectIndex = $qosObject['cbQosConfigIndex'];
                $type = $qosObject['cbQosObjectsType'];
                $parent = $qosObject['cbQosParentObjectsIndex'];
                $snmpIndex = "$policyId.$objectId";

                $tooltip = null;
                if ($type == 1) {
                    // Policy map
                    $dbtype = 'cisco_cbqos_policymap';
                    // Type 1 is not polled, but we need to set RRD ID to somethign unique because it's part of the DB key
                    $rrd_id = 'cbqos-policymap-' . $policyId . '-' . $objectId;
                    $pm = $policyMaps[$qosObjectIndex] ?? [];
                    $title = implode(' - ', array_filter(array_intersect_key($pm, ['cbQosPolicyMapName' => true, 'cbQosPolicyMapDesc' => true])));
                } elseif ($type == 2) {
                    // Class Map
                    $dbtype = 'cisco_cbqos_classmap';
                    // RRD name matches the original cbqos module
                    $rrd_id = 'port-' . ($policySettings['cbQosIfIndex'] ?? 0) . '-cbqos-' . $policyId . '-' . $objectId;
                    $cm = $classMaps[$qosObjectIndex] ?? [];
                    $title = implode(' - ', array_filter(array_intersect_key($cm, ['cbQosCMName' => true, 'cbQosCMDesc' => true])));
                    $cmInfo = $cm['cbQosCMInfo'] ?? null;

                    // Fill in the match type
                    if ($cmInfo == 2) {
                        $tooltip = 'Match-All:';
                    } elseif ($cmInfo == 3) {
                        $tooltip = 'Match-Any:';
                    } else {
                        $tooltip = 'None';
                    }

                    // Then find the match statements
                    $statements = [];
                    foreach ($spObjects as $sqObject) {
                        // Find child objects (we are the parent) that are type 3 (match statements)
                        if ($sqObject['cbQosParentObjectsIndex'] == $objectId && $sqObject['cbQosObjectsType'] == 3 && isset($matchStatements[$sqObject['cbQosConfigIndex']]['cbQosMatchStmtName'])) {
                            $statements[] = $matchStatements[$sqObject['cbQosConfigIndex']]['cbQosMatchStmtName'];
                        }
                    }

                    if (count($statements) > 0) {
                        $tooltip .= "\n - " . implode("\n - ", $statements);
                    }
                } else {
                    // Other types are not relevant
                    continue;
                }

                d_echo("\nIndex: " . $qosObjectIndex . "\n");
                d_echo('  SNMP Index: ' . $snmpIndex . "\n");
                d_echo('  Title     : ' . $title . "\n");
                d_echo('  Direction : ' . $direction . "\n");
                d_echo('  Parent    : ' . $policyId . '.' . $parent . "\n");

                // Our parent's SNMP index will share the same policyId
                $this->qosIdxToParent->put($snmpIndex, "$policyId.$parent");

                $qos->push(new Qos([
                    'device_id' => $this->getDeviceId(),
                    'port_id' => $parent ? null : PortCache::getIdFromIfIndex($servicePolicies[$policyId]['cbQosIfIndex'], $this->getDevice()),
                    'type' => $dbtype,
                    'title' => $title,
                    'tooltip' => $tooltip,
                    'rrd_id' => $rrd_id,
                    'snmp_idx' => $snmpIndex,
                    'ingress' => $direction == 1 ? 1 : 0,
                    'egress' => $direction == 2 ? 1 : 0,
                ]));
            }
        }

        // Clean up legacy component based config
        $oldConfig = Component::where('type', 'Cisco-CBQOS')->get();
        if ($oldConfig->count()) {
            foreach ($oldConfig as $oc) {
                $oc->delete();
            }
        }

        return $qos;
    }

    public function setQosParents($qos): void
    {
        $qos->each(function (Qos $thisQos, int $key) use ($qos): void {
            $parent_idx = $this->qosIdxToParent->get($thisQos->snmp_idx);

            if ($parent_idx) {
                $parent = $qos->where('snmp_idx', $parent_idx)->first();

                if ($parent) {
                    $parent_id = $parent->qos_id;
                } else {
                    $parent_id = null;
                }
            } else {
                $parent_id = null;
            }

            $thisQos->parent_id = $parent_id;
            $thisQos->save();
        });
    }

    public function pollQos($qos): void
    {
        $poll_time = time();
        $snmp_data = SnmpQuery::hideMib()->walk([
            'CISCO-CLASS-BASED-QOS-MIB::cbQosCMPrePolicyByte64',
            'CISCO-CLASS-BASED-QOS-MIB::cbQosCMPostPolicyByte64',
            'CISCO-CLASS-BASED-QOS-MIB::cbQosCMDropByte64',
            'CISCO-CLASS-BASED-QOS-MIB::cbQosCMNoBufDropPkt64',
            'CISCO-CLASS-BASED-QOS-MIB::cbQosCMPrePolicyPkt64',
            'CISCO-CLASS-BASED-QOS-MIB::cbQosCMDropPkt64',
        ])->table(2);

        foreach ($qos as $thisQos) {
            $snmp_parts = explode('.', (string) $thisQos->snmp_idx);
            $data = $snmp_data[$snmp_parts[0]][$snmp_parts[1]] ?? [];

            if ($thisQos->type == 'cisco_cbqos_classmap') {
                // Ignore changes to QoS maps between discovery runs
                if (! $data) {
                    d_echo('Cisco CBQoS ' . $thisQos->title . ' not processed because SNMP did not return any data');

                    // Null out all values so we get a break in the graph
                    $thisQos->last_polled = $poll_time;
                    $thisQos->last_bytes_in = null;
                    $thisQos->last_bytes_out = null;
                    $thisQos->last_bytes_drop_in = null;
                    $thisQos->last_bytes_drop_out = null;
                    $thisQos->last_packets_in = null;
                    $thisQos->last_packets_out = null;
                    $thisQos->last_packets_drop_in = null;
                    $thisQos->last_packets_drop_out = null;
                    $thisQos->poll_data['postbytes'] = null;
                    $thisQos->poll_data['bufferdrops'] = null;

                    continue;
                }

                // Values ony saved to RRD
                $thisQos->poll_data['postbytes'] = $data['cbQosCMPostPolicyByte64'] ?? null;
                $thisQos->poll_data['bufferdrops'] = $data['cbQosCMNoBufDropPkt64'] ?? null;

                // Cisco CBQoS is one directional
                $thisQos->last_polled = $poll_time;
                if ($thisQos->ingress) {
                    $thisQos->last_bytes_in = isset($data['cbQosCMPrePolicyByte64']) ? (int) $data['cbQosCMPrePolicyByte64'] : null;
                    $thisQos->last_bytes_out = null;
                    $thisQos->last_bytes_drop_in = isset($data['cbQosCMDropByte64']) ? (int) $data['cbQosCMDropByte64'] : null;
                    $thisQos->last_bytes_drop_out = null;
                    $thisQos->last_packets_in = isset($data['cbQosCMPrePolicyPkt64']) ? (int) $data['cbQosCMPrePolicyPkt64'] : null;
                    $thisQos->last_packets_out = null;
                    $thisQos->last_packets_drop_in = isset($data['cbQosCMDropPkt64']) ? (int) $data['cbQosCMDropPkt64'] : null;
                    $thisQos->last_packets_drop_out = null;
                } elseif ($thisQos->egress) {
                    $thisQos->last_bytes_in = null;
                    $thisQos->last_bytes_out = isset($data['cbQosCMPrePolicyByte64']) ? (int) $data['cbQosCMPrePolicyByte64'] : null;
                    $thisQos->last_bytes_drop_in = null;
                    $thisQos->last_bytes_drop_out = isset($data['cbQosCMDropByte64']) ? (int) $data['cbQosCMDropByte64'] : null;
                    $thisQos->last_packets_in = null;
                    $thisQos->last_packets_out = isset($data['cbQosCMPrePolicyPkt64']) ? (int) $data['cbQosCMPrePolicyPkt64'] : null;
                    $thisQos->last_packets_drop_in = null;
                    $thisQos->last_packets_drop_out = isset($data['cbQosCMDropPkt64']) ? (int) $data['cbQosCMDropPkt64'] : null;
                } else {
                    d_echo('Cisco CBQoS ' . $thisQos->title . ' not processed because it it not marked as ingress or egress');
                }
            } elseif ($thisQos->type !== 'cisco_cbqos_policymap') { // No polling for policymap
                d_echo('Cisco CBQoS ' . $thisQos->type . ' not implemented in LibreNMS/OS/Shared/Cisco.php');
            }
        }
    }

    public function discoverVlans(): Collection
    {
        if (($QBridgeMibVlans = parent::discoverVlans())->isNotEmpty()) {
            return $QBridgeMibVlans;
        }

        $vtpversion = SnmpQuery::enumStrings()->get('CISCO-VTP-MIB::vtpVersion.0')->value();
        if (! in_array($vtpversion, ['1', '2', '3', 'one', 'two', 'three', 'none'])) {
            return new Collection;
        }

        $vtpdomains = SnmpQuery::walk('CISCO-VTP-MIB::managementDomainName')->pluck();
        $current_domain = 0;
        $os = $this->getName();
        $ignore_vlans = (array) LibrenmsConfig::getOsSetting($os, 'ignore_vlans');

        return SnmpQuery::enumStrings()->walk('CISCO-VTP-MIB::vtpVlanTable')
            ->mapTable(function ($vlan, $vtpdomain_id, $vlan_id) use ($vtpdomains, &$current_domain, $ignore_vlans): ?Vlan {
                // Skip VLANs configured to be ignored
                if (in_array($vlan_id, $ignore_vlans)) {
                    return null;
                }

                if ($current_domain != $vtpdomain_id) {
                    $current_domain = $vtpdomain_id;
                    Log::info('VTP Domain ' . $vtpdomain_id . ' ' . ($vtpdomains[$vtpdomain_id] ?? 'none'));
                }

                return new Vlan([
                    'vlan_vlan' => $vlan_id,
                    'vlan_name' => $vlan['CISCO-VTP-MIB::vtpVlanName'] ?? '',
                    'vlan_domain' => $vtpdomain_id,
                    'vlan_type' => $vlan['CISCO-VTP-MIB::vtpVlanType'] ?? '',
                    'vlan_state' => isset($vlan['CISCO-VTP-MIB::vtpVlanState']) && $vlan['CISCO-VTP-MIB::vtpVlanState'] == 'operational',
                ]);
            })
            ->filter(); // Remove null values from ignored VLANs
    }

    /**
     * Cisco devices report a separate BRIDGE-MIB per VLAN, each in its own SNMP context.
     */
    public function discoverFdbTable(): Collection
    {
        $fdb = [];
        $ignore_vlans = (array) LibrenmsConfig::getOsSetting($this->getName(), 'ignore_vlans');

        foreach (SnmpQuery::walk('CISCO-VTP-MIB::vtpVlanState')->table(2) as $vtpVlans) {
            foreach ($vtpVlans as $vlan => $data) {
                // only operational VLANs, reserved VLANs are set per OS in ignore_vlans
                if (($data['CISCO-VTP-MIB::vtpVlanState'] ?? null) != 1 || in_array($vlan, $ignore_vlans)) {
                    continue;
                }

                $ifIndexes = $this->bridgePortIfIndexes((string) $vlan);

                foreach ($this->dot1dTpFdbPorts((string) $vlan) as $mac => $bridgePort) {
                    $port_id = PortCache::getIdFromIfIndex($ifIndexes[$bridgePort] ?? null, $this->getDeviceId());
                    if ($port_id) {
                        $fdb[] = new PortsFdb([
                            'port_id' => $port_id,
                            'mac_address' => Mac::parse((string) $mac)->hex(),
                            'vlan' => $vlan,
                        ]);
                    }
                }
            }
        }

        return $fdb === [] ? parent::discoverFdbTable() : new Collection($fdb);
    }

    public function discoverVlanPorts(Collection $vlans): Collection
    {
        $ports = parent::discoverVlanPorts($vlans); // Q-BRIDGE-MIB
        if ($ports->isNotEmpty()) {
            return $ports;
        }

        $native_vlans_raw = SnmpQuery::abortOnFailure()->walk([
            'CISCO-VTP-MIB::vlanTrunkPortTable',
            'CISCO-VLAN-MEMBERSHIP-MIB::vmVlan',
        ])->table(1);

        // Hash Table indexed by vlans and ifIndexes
        $isNative = [];
        foreach ($native_vlans_raw as $ifindex => $data) {
            // Only returns 'untagged' vlan for each port (either access ports, or native vlan of a trunk)
            // stored for use in below loop
            $vlan_id = $data['CISCO-VLAN-MEMBERSHIP-MIB::vmVlan'] ?? $data['CISCO-VTP-MIB::vlanTrunkPortNativeVlan'] ?? 0;
            if ($vlan_id > 0) {
                $isNative[$vlan_id][$ifindex] = 1;
            }
            if (isset($data['CISCO-VTP-MIB::vlanTrunkPortDynamicState']) && $data['CISCO-VTP-MIB::vlanTrunkPortDynamicState'] == 2) {
                continue; // This port is not a trunk, so continue to next one
            }
            // Only returns tagged VLANs for each port. Some devices (e.g. Cisco Nexus/NX-OS)
            // leave the XmitJoined extension objects empty, which drops VLANs above 1023.
            // Fall back to the VlansEnabled extension when that happens.
            foreach ([
                ['', -1, false],
                ['2k', 1023, true],
                ['3k', 2047, true],
                ['4k', 3071, true],
            ] as [$suffix, $offset, $allowFallback]) {
                $vlanBits = $data['CISCO-VTP-MIB::vlanTrunkPortVlansXmitJoined' . $suffix] ?? '';

                if ($allowFallback && $vlanBits === '') {
                    $vlanBits = $data['CISCO-VTP-MIB::vlanTrunkPortVlansEnabled' . $suffix] ?? '';
                }

                foreach (StringHelpers::bitsToIndices($vlanBits) as $vlan_id) {
                    $isNative[$vlan_id + $offset][$ifindex] ??= 0;
                }
            }
        }

        // process all the discovered vlans
        foreach ($vlans as $vlan) {
            $vlan_id = (int) $vlan->vlan_vlan;

            if ($vlan->vlan_state && $vlan_id) {
                // collect BRIDGE-MIB in vlan context
                $vlanContext = $vlan_id === 1 ? '' : (string) $vlan_id;
                $tmp_vlan_data = SnmpQuery::context($vlanContext, 'vlan-')
                    ->enumStrings()
                    ->abortOnFailure()
                    ->cache()
                    ->walk('BRIDGE-MIB::dot1dStpPortTable')
                    ->table(1);

                foreach ($tmp_vlan_data as $baseport => $data) {
                    // use the collected untagged vlan info
                    $ifindex = $this->ifIndexFromBridgePort($baseport);
                    $alreadyProcessed[$vlan_id][$ifindex] = 1; // We don't want to override it later
                    $ports->push(new PortVlan([
                        'vlan' => $vlan_id,
                        'baseport' => $baseport,
                        'priority' => $data['BRIDGE-MIB::dot1dStpPortPriority'] ?? 0,
                        'state' => $data['BRIDGE-MIB::dot1dStpPortState'] ?? 'unknown',
                        'cost' => $data['BRIDGE-MIB::dot1dStpPortPathCost'] ?? 0,
                        'untagged' => isset($isNative[$vlan_id][$ifindex]) && $isNative[$vlan_id][$ifindex] > 0,
                        'port_id' => PortCache::getIdFromIfIndex($ifindex, $this->getDeviceId()) ?? 0, // ifIndex from device
                    ]));
                }
            }

            // Let's do the ones that were not processed above
            // if we have isNative for this vlan, then we check which ifindexes are not yet processed and we add them.
            if (isset($isNative[$vlan_id])) {
                foreach ($isNative[$vlan_id] as $ifindex => $value) {
                    if (isset($alreadyProcessed[$vlan_id][$ifindex])) {
                        continue;
                    }
                    $ports->push(new PortVlan([
                        'vlan' => $vlan_id,
                        'baseport' => $this->bridgePortFromIfIndex($ifindex),
                        'untagged' => $value,
                        'state' => 'unknown',
                        'port_id' => PortCache::getIdFromIfIndex($ifindex, $this->getDeviceId()) ?? 0, // ifIndex from device,
                    ]));
                }
            }
        }

        return $ports;
    }

    /**
     * Routers without MPLS only report VRFs in CISCO-VRF-MIB.
     * CISCO-CONTEXT-MAPPING-MIB maps SNMP contexts to VRFs.
     */
    public function discoverVrfs(): Collection
    {
        $vrfs = parent::discoverVrfs();

        if ($vrfs->isEmpty()) {
            $vrfs = SnmpQuery::cache()->hideMib()->walk('CISCO-VRF-MIB::cvVrfName')->throwIfConnectionError()->mapTable(fn ($data, $cvVrfIndex): Vrf => new Vrf([
                'vrf_oid' => (string) $cvVrfIndex,
                'vrf_name' => $data['cvVrfName'] ?? '',
                'mplsVpnVrfDescription' => '',
            ]))->filter(fn (Vrf $vrf): bool => $vrf->vrf_name !== '' && ! str_contains($vrf->vrf_name, 'Platform_iVRF'))->values();
        }

        return $this->addVrfContexts($vrfs);
    }

    /**
     * C8xx routers report VRFs in MPLS-VPN-MIB, but their interfaces only in CISCO-VRF-MIB
     */
    public function discoverVrfPorts(Collection $vrfs): Collection
    {
        $ports = parent::discoverVrfPorts($vrfs);
        if ($ports->isNotEmpty() || $vrfs->isEmpty()) {
            return $ports;
        }

        $vrfOids = $vrfs->pluck('vrf_oid', 'vrf_name');
        $names = SnmpQuery::cache()->hideMib()->walk('CISCO-VRF-MIB::cvVrfName')->throwIfConnectionError()->pluck('cvVrfName');
        $members = [];
        foreach (SnmpQuery::hideMib()->walk('CISCO-VRF-MIB::cvVrfInterfaceType')->throwIfConnectionError()->table(2) as $cvVrfIndex => $interfaces) {
            foreach (array_keys($interfaces) as $ifIndex) {
                $members[$ifIndex] = $vrfOids->get($names[$cvVrfIndex] ?? '', '');
            }
        }

        return $this->vrfMemberPorts($members, $vrfs);
    }

    /**
     * @param  Collection<int, Vrf>  $vrfs
     * @return Collection<int, Vrf>
     */
    protected function addVrfContexts(Collection $vrfs): Collection
    {
        $mapping = SnmpQuery::hideMib()->numericIndex()->walk('CISCO-CONTEXT-MAPPING-MIB::cContextMappingVrfName')->throwIfConnectionError()->pluck('cContextMappingVrfName');

        foreach ($mapping as $index => $vrfName) {
            $vrfName = trim((string) $vrfName);
            $context = Oid::stringFromOid((string) $index);
            if ($vrfName === '' || Vrf::isDefaultName($vrfName)) {
                continue; // bridge domain contexts, the default VRF is walked without a context
            }

            if (str_starts_with($context, 'vpls_')) {
                continue; // VPLS bridge contexts
            }

            $vrf = $vrfs->firstWhere('vrf_name', $vrfName)
                ?? $vrfs->first(fn (Vrf $vrf): bool => strcasecmp((string) $vrf->vrf_name, $vrfName) === 0);

            if ($vrf === null) {
                $vrf = new Vrf(['vrf_oid' => $vrfName, 'vrf_name' => $vrfName, 'mplsVpnVrfDescription' => '']);
                $vrfs->push($vrf);
            }

            $vrf->context_name ??= $context;
        }

        return $vrfs;
    }

    /**
     * CISCO-BGP4-MIB is read in each VRF context, BGP4-MIB when it has no sessions
     *
     * @return Collection<int, BgpPeer>
     */
    public function discoverBgpPeers(): Collection
    {
        $peers = new Collection;

        foreach ($this->getDevice()->getVrfContexts() as $context) {
            $vrfId = $this->getDevice()->vrfIdForContext($context);
            $found = collect($this->walkBgpTable($context, 'CISCO-BGP4-MIB', [
                'bgpPeerRemoteAs' => 'cbgpPeer2RemoteAs',
                'bgpPeerState' => 'cbgpPeer2State',
                'bgpPeerAdminStatus' => 'cbgpPeer2AdminStatus',
                'bgpLocalAddr' => 'cbgpPeer2LocalAddr',
                'bgpPeerLastError' => 'cbgpPeer2LastError',
                'bgpPeerLastErrorText' => 'cbgpPeer2LastErrorTxt',
                'bgpPeerFsmEstablishedTime' => 'cbgpPeer2FsmEstablishedTime',
                'bgpPeerInUpdateElapsedTime' => 'cbgpPeer2InUpdateElapsedTime',
                'bgpPeerInUpdates' => 'cbgpPeer2InUpdates',
                'bgpPeerOutUpdates' => 'cbgpPeer2OutUpdates',
                'bgpPeerInTotalMessages' => 'cbgpPeer2InTotalMessages',
                'bgpPeerOutTotalMessages' => 'cbgpPeer2OutTotalMessages',
            ], 'CISCO-BGP4-MIB::cbgpPeer2Table'))->map(function (array $row, int|string $index) use ($context, $vrfId): ?BgpPeer {
                $parts = explode('.', (string) $index);
                $address = Bgp::shiftInetAddress($parts, 0, $zone);

                return $this->makeBgpPeer($address, $zone, $context, $vrfId, $row);
            })->filter();

            $peers = $peers->merge($found->isNotEmpty() ? $found : $this->discoverBgp4MibPeers($context));
        }

        return $peers->values();
    }

    public function discoverBgpLocalAs(): ?int
    {
        return $this->bgpLocalAsFallback(parent::discoverBgpLocalAs(), 'CISCO-BGP4-MIB::cbgpPeer2LocalAs');
    }

    /**
     * The cbgpPeer2 table includes IPv6 sessions, the older cbgpPeer table is read when it has no address families
     *
     * @return Collection<int, BgpPeerCbgp>
     */
    public function discoverBgpAddressFamilies(Collection $peers): Collection
    {
        $families = new Collection;

        foreach ($peers->pluck('context_name')->unique() as $context) {
            $found = $this->discoverCiscoBgpAddressFamilies($context, 'cbgpPeer2', true);
            $families = $families->merge($found->isNotEmpty() ? $found : $this->discoverCiscoBgpAddressFamilies($context, 'cbgpPeer', false));
        }

        return $families->values();
    }

    /**
     * @inheritDoc
     */
    public function discoverMacAccounting(): Collection
    {
        return SnmpQuery::walk('CISCO-IP-STAT-MIB::cipMacSwitchedBytes')
            ->mapTable(function (array $data, int $ifIndex, string $direction, string $mac): ?MacAccounting {
                $port_id = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());

                if ($port_id === null) {
                    return null;
                }

                return new MacAccounting([
                    'port_id' => $port_id,
                    'mac' => Mac::parse($mac)->hex(),
                    'ifIndex' => $ifIndex,
                    'bps_in' => 0,
                    'bps_out' => 0,
                ]);
            })->filter()->unique(fn (MacAccounting $m): string => $m->getCompositeKey());
    }

    /**
     * @inheritDoc
     */
    public function pollMacAccounting(Collection $macs): Collection
    {
        $cip_response = SnmpQuery::walk([
            'CISCO-IP-STAT-MIB::cipMacHCSwitchedBytes',
            'CISCO-IP-STAT-MIB::cipMacHCSwitchedPkts',
        ]);
        if (! $cip_response->isValid()) {
            $cip_response = SnmpQuery::walk([
                'CISCO-IP-STAT-MIB::cipMacSwitchedBytes',
                'CISCO-IP-STAT-MIB::cipMacSwitchedPkts',
            ]);

            if (! $cip_response->isValid()) {
                return new Collection;
            }
        }

        foreach ($cip_response->table(3) as $ifIndex => $port_data) {
            foreach ($port_data as $direction => $dir_data) {
                foreach ($dir_data as $mac => $mac_data) {
                    $mac = Mac::parse($mac)->hex();
                    $current = new MacAccounting([
                        'mac' => Mac::parse($mac)->hex(),
                        'ifIndex' => $ifIndex,
                        'bps_in' => 0,
                        'bps_out' => 0,
                    ]);

                    // get existing or add new
                    $key = $current->getCompositeKey();
                    if ($macs->has($key)) {
                        $current = $macs->get($key);
                    } else {
                        $macs->put($key, $current);
                    }

                    if ($direction == 'input') {
                        $current->bytes_in = $mac_data['CISCO-IP-STAT-MIB::cipMacHCSwitchedBytes'] ?? $mac_data['CISCO-IP-STAT-MIB::cipMacSwitchedBytes'] ?? null;
                        $current->packets_in = $mac_data['CISCO-IP-STAT-MIB::cipMacHCSwitchedPkts'] ?? $mac_data['CISCO-IP-STAT-MIB::cipMacSwitchedPkts'] ?? null;
                    } else {
                        $current->bytes_out = $mac_data['CISCO-IP-STAT-MIB::cipMacHCSwitchedBytes'] ?? $mac_data['CISCO-IP-STAT-MIB::cipMacSwitchedBytes'] ?? null;
                        $current->packets_out = $mac_data['CISCO-IP-STAT-MIB::cipMacHCSwitchedPkts'] ?? $mac_data['CISCO-IP-STAT-MIB::cipMacSwitchedPkts'] ?? null;
                    }
                }
            }
        }

        return $macs;
    }

    /**
     * Withdrawn prefixes are counted in the advertised total, they are subtracted from it
     *
     * @param  bool  $typedAddress  indexed by InetAddressType and InetAddress, otherwise by IpAddress
     * @return Collection<int, BgpPeerCbgp>
     */
    private function discoverCiscoBgpAddressFamilies(string $context, string $table, bool $typedAddress): Collection
    {
        $rows = $this->walkBgpTable($context, 'CISCO-BGP4-MIB', [
            'AcceptedPrefixes' => "{$table}AcceptedPrefixes",
            'DeniedPrefixes' => "{$table}DeniedPrefixes",
            'PrefixAdminLimit' => "{$table}PrefixAdminLimit",
            'PrefixThreshold' => "{$table}PrefixThreshold",
            'PrefixClearThreshold' => "{$table}PrefixClearThreshold",
            'AdvertisedPrefixes' => "{$table}AdvertisedPrefixes",
            'SuppressedPrefixes' => "{$table}SuppressedPrefixes",
            'WithdrawnPrefixes' => "{$table}WithdrawnPrefixes",
        ], $typedAddress ? 'CISCO-BGP4-MIB::cbgpPeer2AddrFamilyPrefixTable' : 'CISCO-BGP4-MIB::cbgpPeerAddrFamilyPrefixTable');

        $families = new Collection;
        foreach ($rows as $index => $counters) {
            $parts = explode('.', (string) $index);
            $zone = null;
            $address = $typedAddress ? Bgp::shiftInetAddress($parts, 2, $zone) : Bgp::shiftIp($parts, 2);
            $family = count($parts) === 2 ? $this->makeBgpAddressFamily($address, $zone, $context, $parts[0], $parts[1], $counters) : null;
            if (! $family instanceof BgpPeerCbgp) {
                continue;
            }

            if (isset($family->WithdrawnPrefixes)) {
                $family->AdvertisedPrefixes = max(0, (int) $family->AdvertisedPrefixes - $family->WithdrawnPrefixes);
                $family->WithdrawnPrefixes = 0;
            }

            $families->push($family);
        }

        return $families;
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('cisco-count', SensorType::Count)]
    protected function discoverCiscoCountSensors(): Collection
    {
        $sensors = new Collection;

        foreach ([
            ['CISCO-WAN-3G-MIB::c3gGsmNumberOfNearbyCell', '.1.3.6.1.4.1.9.9.661.1.3.4.1.1.5', 'Nearby cells'],
            ['CISCO-WAN-CELL-EXT-MIB::cwceLteCurrOperatingBand', '.1.3.6.1.4.1.9.9.817.1.1.1.1.1.6', 'Cellular operating band'],
        ] as [$oid, $numOid, $descr]) {
            foreach (SnmpQuery::walk($oid)->throwIfConnectionError()->pluck() as $index => $value) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'count',
                    'sensor_oid' => "$numOid.$index",
                    'sensor_index' => $index,
                    'sensor_type' => explode('::', $oid)[1],
                    'sensor_descr' => $this->ciscoEntityName($index) . " - $descr",
                    'sensor_current' => $value,
                    'entPhysicalIndex' => $index,
                ]));
            }
        }

        return $sensors;
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('cisco-temperature', SensorType::Temperature)]
    protected function discoverCiscoTemperatureSensors(): Collection
    {
        $sensors = new Collection;

        $data = SnmpQuery::hideMib()->enumStrings()->walk('CISCO-ENVMON-MIB::ciscoEnvMonTemperatureStatusTable')->throwIfConnectionError()->valuesByIndex();
        foreach ($data as $index => $entry) {
            if (isset($entry['ciscoEnvMonTemperatureStatusValue']) && ($entry['ciscoEnvMonTemperatureState'] ?? null) != 'notPresent' && ! empty($entry['ciscoEnvMonTemperatureStatusDescr'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => ".1.3.6.1.4.1.9.9.13.1.3.1.3.$index",
                    'sensor_index' => $index,
                    'sensor_type' => 'cisco',
                    'sensor_descr' => ucwords((string) $entry['ciscoEnvMonTemperatureStatusDescr']),
                    'sensor_current' => $entry['ciscoEnvMonTemperatureStatusValue'],
                    'sensor_limit' => $entry['ciscoEnvMonTemperatureThreshold'] ?? null,
                    'entPhysicalIndex' => $index,
                ]));
            }
        }

        foreach (SnmpQuery::walk('CISCO-WAN-3G-MIB::c3gModemTemperature')->throwIfConnectionError()->pluck() as $index => $value) {
            $sensors->push(new Sensor([
                'sensor_class' => 'temperature',
                'sensor_oid' => ".1.3.6.1.4.1.9.9.661.1.1.1.12.$index",
                'sensor_index' => $index,
                'sensor_type' => 'cisco',
                'sensor_descr' => $this->ciscoEntityName($index),
                'sensor_current' => $value,
                'entPhysicalIndex' => $index,
            ]));
        }

        return $sensors;
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('cisco-state', SensorType::State)]
    protected function discoverCiscoStateSensors(): Collection
    {
        $sensors = new Collection;
        $stack = ['CISCO-STACKWISE-MIB::cswGlobals', 'CISCO-STACKWISE-MIB::cswSwitchRole', 'CISCO-STACKWISE-MIB::cswSwitchState', 'CISCO-STACKWISE-MIB::cswStackPortOperStatus'];
        // some 15.x switches report stacking when they are not stacked
        $skipStack = SnmpQuery::enumStrings()->get('CISCO-STACKWISE-MIB::cswRingRedundant.0')->throwIfConnectionError()->value() == 'false'
            && count(SnmpQuery::walk('CISCO-STACKWISE-MIB::cswSwitchRole')->throwIfConnectionError()->values()) <= 1;
        $switchRole = 0;
        $switchState = 0;

        foreach ([
            // oid, numeric oid, state name, description (a column or text)
            ['CISCO-WAN-3G-MIB::c3gModemStatus', '.1.3.6.1.4.1.9.9.661.1.3.1.1.6', 'c3gModemStatus', 'Modem status'],
            ['CISCO-WAN-3G-MIB::c3gGsmCurrentBand', '.1.3.6.1.4.1.9.9.661.1.3.4.1.1.3', 'c3gGsmCurrentBand', 'Current band'],
            ['CISCO-WAN-3G-MIB::c3gGsmPacketService', '.1.3.6.1.4.1.9.9.661.1.3.2.1.5', 'c3gGsmPacketService', 'Packet service'],
            ['CISCO-WAN-3G-MIB::c3gGsmCurrentRoamingStatus', '.1.3.6.1.4.1.9.9.661.1.3.2.1.6', 'c3gGsmCurrentRoamingStatus', 'Roaming status'],
            ['CISCO-WAN-3G-MIB::c3gGsmSimStatus', '.1.3.6.1.4.1.9.9.661.1.3.5.1.1.2', 'c3gGsmSimStatus', 'SIM status'],
            ['CISCO-ENVMON-MIB::ciscoEnvMonVoltageStatusTable', '.1.3.6.1.4.1.9.9.13.1.2.1.7', 'ciscoEnvMonVoltageState', 'ciscoEnvMonVoltageStatusDescr'],
            ['CISCO-ENVMON-MIB::ciscoEnvMonTemperatureStatusTable', '.1.3.6.1.4.1.9.9.13.1.3.1.6', 'ciscoEnvMonTemperatureState', 'ciscoEnvMonTemperatureStatusDescr'],
            ['CISCO-ENVMON-MIB::ciscoEnvMonFanStatusTable', '.1.3.6.1.4.1.9.9.13.1.4.1.3', 'ciscoEnvMonFanState', 'ciscoEnvMonFanStatusDescr'],
            ['CISCO-ENVMON-MIB::ciscoEnvMonSupplyStatusTable', '.1.3.6.1.4.1.9.9.13.1.5.1.3', 'ciscoEnvMonSupplyState', 'ciscoEnvMonSupplyStatusDescr'],
            ['CISCO-ENTITY-FRU-CONTROL-MIB::cefcFRUPowerStatusTable', '.1.3.6.1.4.1.9.9.117.1.1.2.1.2', 'cefcFRUPowerOperStatus', 'Sensor Name'],
            ['CISCO-RF-MIB::cRFStatusUnitState', '.1.3.6.1.4.1.9.9.176.1.1.2', 'cRFStatusUnitState', 'VSS Device State'],
            ['CISCO-RF-MIB::cRFStatusPeerUnitState', '.1.3.6.1.4.1.9.9.176.1.1.4', 'cRFStatusPeerUnitState', 'VSS Peer State'],
            ['CISCO-RF-MIB::cRFCfgRedundancyOperMode', '.1.3.6.1.4.1.9.9.176.1.2.16', 'cRFCfgRedundancyOperMode', 'VSS Mode'],
            ['CISCO-STACKWISE-MIB::cswGlobals', '.1.3.6.1.4.1.9.9.500.1.1.3', 'cswRingRedundant', 'Stack Ring - Redundant'],
            ['CISCO-STACKWISE-MIB::cswSwitchRole', '.1.3.6.1.4.1.9.9.500.1.2.1.1.3', 'cswSwitchRole', 'Stack Role - Switch#'],
            ['CISCO-STACKWISE-MIB::cswSwitchState', '.1.3.6.1.4.1.9.9.500.1.2.1.1.6', 'cswSwitchState', 'Stack State - Switch#'],
            ['CISCO-STACKWISE-MIB::cswStackPortOperStatus', '.1.3.6.1.4.1.9.9.500.1.2.2.1.1', 'cswStackPortOperStatus', 'Stack Port Status - '],
            ['CISCO-RESILIENT-ETHERNET-PROTOCOL-MIB::crepSegmentComplete', '.1.3.6.1.4.1.9.9.601.1.3.1.1.4', 'crepSegmentComplete', 'REP State - Segment '],
        ] as [$oid, $numOid, $state, $descr]) {
            if ($skipStack && in_array($oid, $stack)) {
                continue;
            }

            $data = SnmpQuery::hideMib()->walk($oid)->throwIfConnectionError()->valuesByIndex();
            if (empty($data)) {
                continue;
            }

            // a single switch, skip this table and the stacking tables
            if (($data[0][$state] ?? null) == 'nonRedundant' || ($data[0]['cswMaxSwitchNum'] ?? null) == '1') {
                $skipStack = true;
                continue;
            }

            // StackWise Virtual always reports false for cswRingRedundant, it has no meaning there
            if (($data[0]['cswRingRedundant'] ?? null) == 2 && SnmpQuery::get('ENTITY-MIB::entPhysicalName.1')->throwIfConnectionError()->value() == 'Virtual Stack') {
                continue;
            }

            foreach ($data as $index => $entry) {
                if ($state === 'ciscoEnvMonTemperatureState' && empty($entry[$descr])) {
                    continue;
                }

                $group = null;
                $name = match ($state) {
                    'cRFStatusUnitState', 'cRFStatusPeerUnitState', 'cRFCfgRedundancyOperMode', 'cswRingRedundant' => $descr,
                    'cswSwitchRole' => $descr . ++$switchRole,
                    'cswSwitchState' => $descr . ++$switchState,
                    // stack ports may not be in the ports table, fall back to the device's own name
                    'cswStackPortOperStatus' => $descr . (PortCache::getByIfIndex($index, $this->getDeviceId())?->ifDescr ?: SnmpQuery::get("IF-MIB::ifDescr.$index")->value()),
                    'cefcFRUPowerOperStatus' => $this->ciscoEntityName($index),
                    'c3gModemStatus', 'c3gGsmCurrentBand', 'c3gGsmPacketService', 'c3gGsmCurrentRoamingStatus', 'c3gGsmSimStatus' => $descr,
                    'crepSegmentComplete' => $descr . $index,
                    default => ucwords($entry[$descr] ?? 'State'),
                };
                if (str_starts_with($state, 'c3g')) {
                    $group = $this->ciscoEntityName($index);
                }

                $sensors->push(new Sensor([
                    'sensor_class' => 'state',
                    'sensor_oid' => "$numOid.$index",
                    'sensor_index' => $index,
                    'sensor_type' => $state,
                    'sensor_descr' => trim($name),
                    'sensor_current' => $entry[$state] ?? null,
                    'entPhysicalIndex' => $index,
                    'group' => $group,
                ])->withStates(self::ciscoStates($state)));
            }
        }

        return $sensors;
    }

    private function ciscoEntityName(int|string $index): string
    {
        return (string) (SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalName')->pluck()[$index] ?? '');
    }

    /**
     * @return list<array{value: int, generic: int, descr: string}>
     */
    private static function ciscoStates(string $state): array
    {
        return match ($state) {
            'cRFStatusUnitState','cRFStatusPeerUnitState' => [
                ['value' => 1, 'generic' => 3, 'descr' => 'notKnown'],
                ['value' => 2, 'generic' => 0, 'descr' => 'disabled'],
                ['value' => 3, 'generic' => 1, 'descr' => 'initialization'],
                ['value' => 4, 'generic' => 1, 'descr' => 'negotiation'],
                ['value' => 5, 'generic' => 1, 'descr' => 'standbyCold'],
                ['value' => 6, 'generic' => 1, 'descr' => 'standbyColdConfig'],
                ['value' => 7, 'generic' => 1, 'descr' => 'standbyColdFileSys'],
                ['value' => 8, 'generic' => 1, 'descr' => 'standbyColdBulk'],
                ['value' => 9, 'generic' => 0, 'descr' => 'standbyHot'],
                ['value' => 10, 'generic' => 1, 'descr' => 'activeFast'],
                ['value' => 11, 'generic' => 1, 'descr' => 'activeDrain'],
                ['value' => 12, 'generic' => 1, 'descr' => 'activePreconfig'],
                ['value' => 13, 'generic' => 1, 'descr' => 'activePostconfig'],
                ['value' => 14, 'generic' => 0, 'descr' => 'active'],
                ['value' => 15, 'generic' => 1, 'descr' => 'activeExtraload'],
                ['value' => 16, 'generic' => 1, 'descr' => 'activeHandback'],
            ],
            'cRFCfgRedundancyOperMode' => [
                ['value' => 1, 'generic' => 0, 'descr' => 'nonRedundant'],
                ['value' => 2, 'generic' => 0, 'descr' => 'staticLoadShareNonRedundant'],
                ['value' => 3, 'generic' => 0, 'descr' => 'dynamicLoadShareNonRedundant'],
                ['value' => 4, 'generic' => 0, 'descr' => 'staticLoadShareRedundant'],
                ['value' => 5, 'generic' => 0, 'descr' => 'dynamicLoadShareRedundant'],
                ['value' => 6, 'generic' => 0, 'descr' => 'coldStandbyRedundant'],
                ['value' => 7, 'generic' => 0, 'descr' => 'warmStandbyRedundant'],
                ['value' => 8, 'generic' => 0, 'descr' => 'hotStandbyRedundant'],
            ],
            'cswRingRedundant' => [
                ['value' => 1, 'generic' => 0, 'descr' => 'true'],
                ['value' => 2, 'generic' => 2, 'descr' => 'false'],
            ],
            'cswSwitchRole' => [
                ['value' => 1, 'generic' => 0, 'descr' => 'master'],
                ['value' => 2, 'generic' => 0, 'descr' => 'member'],
                ['value' => 3, 'generic' => 0, 'descr' => 'notMember'],
                ['value' => 4, 'generic' => 0, 'descr' => 'standby'],
            ],
            'cswSwitchState' => [
                ['value' => 1, 'generic' => 1, 'descr' => 'waiting'],
                ['value' => 2, 'generic' => 1, 'descr' => 'progressing'],
                ['value' => 3, 'generic' => 1, 'descr' => 'added'],
                ['value' => 4, 'generic' => 0, 'descr' => 'ready'],
                ['value' => 5, 'generic' => 2, 'descr' => 'sdmMismatch'],
                ['value' => 6, 'generic' => 2, 'descr' => 'verMismatch'],
                ['value' => 7, 'generic' => 2, 'descr' => 'featureMismatch'],
                ['value' => 8, 'generic' => 2, 'descr' => 'newMasterInit'],
                ['value' => 9, 'generic' => 1, 'descr' => 'provisioned'],
                ['value' => 10, 'generic' => 2, 'descr' => 'invalid'],
                ['value' => 11, 'generic' => 1, 'descr' => 'removed'],
            ],
            'cefcFRUPowerOperStatus' => [
                ['value' => 1, 'generic' => 2, 'descr' => 'off (other)'],
                ['value' => 2, 'generic' => 0, 'descr' => 'on'],
                ['value' => 3, 'generic' => 1, 'descr' => 'off (admin)'],
                ['value' => 4, 'generic' => 2, 'descr' => 'off (denied)'],
                ['value' => 5, 'generic' => 2, 'descr' => 'off (environmental)'],
                ['value' => 6, 'generic' => 2, 'descr' => 'off (temperature)'],
                ['value' => 7, 'generic' => 2, 'descr' => 'off (fan)'],
                ['value' => 8, 'generic' => 2, 'descr' => 'failed'],
                ['value' => 9, 'generic' => 1, 'descr' => 'on (fan failed)'],
                ['value' => 10, 'generic' => 2, 'descr' => 'off (cooling)'],
                ['value' => 11, 'generic' => 2, 'descr' => 'off (connector rating)'],
                ['value' => 12, 'generic' => 1, 'descr' => 'on (no inline power)'],
            ],
            'c3gModemStatus' => [
                ['value' => 1, 'generic' => 3, 'descr' => 'unknown'],
                ['value' => 2, 'generic' => 2, 'descr' => 'offline'],
                ['value' => 3, 'generic' => 0, 'descr' => 'online'],
                ['value' => 4, 'generic' => 1, 'descr' => 'low power mode'],
            ],
            'c3gGsmCurrentBand' => [
                ['value' => 1, 'generic' => 3, 'descr' => 'unknown'],
                ['value' => 2, 'generic' => 2, 'descr' => 'invalid'],
                ['value' => 3, 'generic' => 3, 'descr' => 'none'],
                ['value' => 4, 'generic' => 0, 'descr' => 'gsm850'],
                ['value' => 5, 'generic' => 0, 'descr' => 'gsm900'],
                ['value' => 6, 'generic' => 0, 'descr' => 'gsm1800'],
                ['value' => 7, 'generic' => 0, 'descr' => 'gsm1900'],
                ['value' => 8, 'generic' => 0, 'descr' => 'wcdma800'],
                ['value' => 9, 'generic' => 0, 'descr' => 'wcdma850'],
                ['value' => 10, 'generic' => 0, 'descr' => 'wcdma1900'],
                ['value' => 11, 'generic' => 0, 'descr' => 'wcdma2100'],
                ['value' => 12, 'generic' => 0, 'descr' => 'lte band'],
            ],
            'c3gGsmPacketService' => [
                ['value' => 1, 'generic' => 3, 'descr' => 'unknown'],
                ['value' => 2, 'generic' => 1, 'descr' => 'none'],
                ['value' => 3, 'generic' => 0, 'descr' => 'gprs'],
                ['value' => 4, 'generic' => 0, 'descr' => 'edge'],
                ['value' => 5, 'generic' => 0, 'descr' => 'umts wcdma'],
                ['value' => 6, 'generic' => 0, 'descr' => 'hsdpa'],
                ['value' => 7, 'generic' => 0, 'descr' => 'hsupa'],
                ['value' => 8, 'generic' => 0, 'descr' => 'hspa'],
                ['value' => 9, 'generic' => 0, 'descr' => 'hspa plus'],
                ['value' => 10, 'generic' => 0, 'descr' => 'lte'],
            ],
            'c3gGsmCurrentRoamingStatus' => [
                ['value' => 1, 'generic' => 3, 'descr' => 'unknown'],
                ['value' => 2, 'generic' => 0, 'descr' => 'roaming'],
                ['value' => 3, 'generic' => 0, 'descr' => 'home'],
            ],
            'c3gGsmSimStatus' => [
                ['value' => 1, 'generic' => 3, 'descr' => 'unknown'],
                ['value' => 2, 'generic' => 0, 'descr' => 'ok'],
                ['value' => 3, 'generic' => 0, 'descr' => 'not inserted'],
                ['value' => 4, 'generic' => 1, 'descr' => 'removed'],
                ['value' => 5, 'generic' => 2, 'descr' => 'initFailure'],
                ['value' => 6, 'generic' => 2, 'descr' => 'generalFailure'],
                ['value' => 7, 'generic' => 2, 'descr' => 'locked'],
                ['value' => 8, 'generic' => 2, 'descr' => 'chv1Blocked'],
                ['value' => 9, 'generic' => 2, 'descr' => 'chv2Blocked'],
                ['value' => 10, 'generic' => 2, 'descr' => 'chv1Rejected'],
                ['value' => 11, 'generic' => 2, 'descr' => 'wcchv2Rejecteddma2100'],
                ['value' => 12, 'generic' => 2, 'descr' => 'mepLocked'],
                ['value' => 13, 'generic' => 2, 'descr' => 'networkRejected'],
            ],
            'crepSegmentComplete' => [
                ['value' => 0, 'generic' => 3, 'descr' => 'unknown'],
                ['value' => 1, 'generic' => 0, 'descr' => 'complete'],
                ['value' => 2, 'generic' => 2, 'descr' => 'incomplete'],
            ],
            default => [
                ['value' => 1, 'generic' => 0, 'descr' => 'normal'],
                ['value' => 2, 'generic' => 1, 'descr' => 'warning'],
                ['value' => 3, 'generic' => 2, 'descr' => 'critical'],
                ['value' => 4, 'generic' => 3, 'descr' => 'shutdown'],
                ['value' => 5, 'generic' => 3, 'descr' => 'notPresent'],
                ['value' => 6, 'generic' => 2, 'descr' => 'notFunctioning'],
            ],
        };
    }

    protected function discoverPortData(): array
    {
        $rows = parent::discoverPortData();
        $cisco = SnmpQuery::enumStrings()->walk([
            'CISCO-VLAN-MEMBERSHIP-MIB::vmVlan',
            'CISCO-VTP-MIB::vlanTrunkPortEncapsulationOperType', 'CISCO-VTP-MIB::vlanTrunkPortNativeVlan',
            'CISCO-PAGP-MIB::pagpProtocolConfigTable', 'CISCO-PAGP-MIB::pagpEtherChannelTable',
        ])->throwIfFailed()->valuesByIndex();

        foreach ($rows as $index => &$row) {
            $values = $cisco[$index] ?? [];
            if (isset($values['CISCO-VTP-MIB::vlanTrunkPortEncapsulationOperType'])) {
                $encapsulation = $values['CISCO-VTP-MIB::vlanTrunkPortEncapsulationOperType'];
                $row['ifTrunk'] = $encapsulation === 'notApplicable' ? null : $encapsulation;
                if ($row['ifTrunk'] !== null && isset($values['CISCO-VTP-MIB::vlanTrunkPortNativeVlan'])) {
                    $row['ifVlan'] = $values['CISCO-VTP-MIB::vlanTrunkPortNativeVlan'];
                }
            }
            if (isset($values['CISCO-VLAN-MEMBERSHIP-MIB::vmVlan'])) {
                $row['ifVlan'] = $values['CISCO-VLAN-MEMBERSHIP-MIB::vmVlan'];
            }
            $row = IfMibParser::map($values, [
                'pagpOperationMode' => 'CISCO-PAGP-MIB::pagpOperationMode',
                'pagpPortState' => 'CISCO-PAGP-MIB::pagpPortState',
                'pagpPartnerDeviceId' => 'CISCO-PAGP-MIB::pagpPartnerDeviceId',
                'pagpPartnerLearnMethod' => 'CISCO-PAGP-MIB::pagpPartnerLearnMethod',
                'pagpPartnerIfIndex' => 'CISCO-PAGP-MIB::pagpPartnerIfIndex',
                'pagpPartnerGroupIfIndex' => 'CISCO-PAGP-MIB::pagpPartnerGroupIfIndex',
                'pagpEthcOperationMode' => 'CISCO-PAGP-MIB::pagpEthcOperationMode',
                'pagpDeviceId' => 'CISCO-PAGP-MIB::pagpDeviceId',
                'pagpGroupIfIndex' => 'CISCO-PAGP-MIB::pagpGroupIfIndex',
            ]) + $row;
            // Only pagpOn runs the protocol. Clear the stored mode for manual and off.
            if (($row['pagpEthcOperationMode'] ?? 'pagpOn') !== 'pagpOn') {
                $row['pagpOperationMode'] = null;
            }
        }

        return $rows;
    }
}
