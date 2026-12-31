<?php

/**
 * Timos.php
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
 * @link       https://www.librenms.org
 *
 * @copyright  2019 Vitali Kari
 * @copyright  2019 Tony Murray
 * @author     Vitali Kari <vitali.kari@gmail.com>
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\BgpPeer;
use App\Models\BgpPeerCbgp;
use App\Models\Device;
use App\Models\EntPhysical;
use App\Models\MplsLsp;
use App\Models\MplsLspPath;
use App\Models\MplsSap;
use App\Models\MplsSdp;
use App\Models\MplsSdpBind;
use App\Models\MplsService;
use App\Models\MplsTunnelArHop;
use App\Models\MplsTunnelCHop;
use App\Models\PortsFdb;
use App\Models\PortVlan;
use App\Models\Transceiver;
use App\Models\Vlan;
use App\Models\Vrf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Discovery\Neighbors\Neighbor;
use LibreNMS\Discovery\Neighbors\NeighborParser;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Interfaces\Discovery\BgpAddressFamilyDiscovery;
use LibreNMS\Interfaces\Discovery\MplsDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessChannelDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRsrpDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRsrqDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Interfaces\Discovery\VlanDiscovery;
use LibreNMS\Interfaces\Polling\MplsPolling;
use LibreNMS\OS;
use LibreNMS\Ports\IfMibParser;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\Bgp;
use LibreNMS\Util\IP;
use LibreNMS\Util\Mac;
use LibreNMS\Util\RouteDistinguisher;
use SnmpQuery;

class Timos extends OS implements BgpAddressFamilyDiscovery, MplsDiscovery, MplsPolling, TransceiverDiscovery, VlanDiscovery, WirelessPowerDiscovery, WirelessSnrDiscovery, WirelessRsrqDiscovery, WirelessRssiDiscovery, WirelessRsrpDiscovery, WirelessChannelDiscovery
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device); // yaml

        $hardware_index = SnmpQuery::get('TIMETRA-CHASSIS-MIB::tmnxChassisType.1')->value();
        $device->hardware = SnmpQuery::get("TIMETRA-CHASSIS-MIB::tmnxChassisTypeName.$hardware_index")->value() ?: $device->hardware;

        // find physical chassis and fetch the serial for it
        $hw = SnmpQuery::enumStrings()->walk('TIMETRA-CHASSIS-MIB::tmnxHwClass')->pluck();
        foreach ($hw as $index => $class) {
            if ($class == 'physChassis') {
                $device->serial = SnmpQuery::get("TIMETRA-CHASSIS-MIB::tmnxHwSerialNumber.$index")->value();

                return;
            }
        }
    }

    /**
     * Discover wireless Rx & Tx (Signal Strength). This is in dBm. Type is power.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     * ALU-MICROWAVE-MIB::aluMwRadioLocalRxMainPower
     * ALU-MICROWAVE-MIB::aluMwRadioLocalTxPower
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessPower(): array
    {
        $snmp = SnmpQuery::walk([
            'ALU-MICROWAVE-MIB::aluMwRadioName',
            'ALU-MICROWAVE-MIB::aluMwRadioLocalRxMainPower',
            'ALU-MICROWAVE-MIB::aluMwRadioLocalTxPower',
        ])->valuesByIndex();

        $sensors = [];
        $divisor = 10;

        foreach ($snmp as $index => $data) {
            if (isset($data['ALU-MICROWAVE-MIB::aluMwRadioLocalRxMainPower'])) {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Power,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.6527.6.1.2.2.7.1.3.1.2.' . $index,
                    'Nokia-Packet-MW-Rx',
                    $index,
                    "Rx ({$data['ALU-MICROWAVE-MIB::aluMwRadioName']})",
                    $data['ALU-MICROWAVE-MIB::aluMwRadioLocalRxMainPower'] / $divisor,
                    1,
                    $divisor
                );
            }
        }

        foreach ($snmp as $index => $data) {
            if (isset($data['ALU-MICROWAVE-MIB::aluMwRadioLocalTxPower'])) {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Power,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.6527.6.1.2.2.7.1.3.1.1.' . $index,
                    'Nokia-Packet-MW-Tx',
                    $index,
                    "Tx ({$data['ALU-MICROWAVE-MIB::aluMwRadioName']})",
                    $data['ALU-MICROWAVE-MIB::aluMwRadioLocalTxPower'] / $divisor,
                    1,
                    $divisor
                );
            }
        }

        return $sensors;
    }

    /**
     * @param  mixed  $tmnxEncapVal
     * @return string encapsulation
     *
     * @see TIMETRA-TC-MIB::TmnxEncapVal
     */
    private function nokiaEncap($tmnxEncapVal)
    {
        // implement other encapsulation values
        $map = sprintf('%032b', $tmnxEncapVal);

        if (substr($map, -32, 20) === '00000000000000000000') { // 12-bit IEEE 802.1Q VLAN ID
            if ($tmnxEncapVal == 4095) {
                return '*';
            }
        }

        return $tmnxEncapVal;
    }

    /**
     * @return Collection MplsLsp objects
     */
    public function discoverMplsLsps(): Collection
    {
        return SnmpQuery::hideMib()->abortOnFailure()->walk([
            'TIMETRA-MPLS-MIB::vRtrMplsLspTable',
            'TIMETRA-MPLS-MIB::vRtrMplsLspLastChange',
        ])->mapTable(fn ($value, $vrf_oid, $lsp_oid): MplsLsp => new MplsLsp([
            'vrf_oid' => $vrf_oid,
            'lsp_oid' => $lsp_oid,
            'device_id' => $this->getDeviceId(),
            'mplsLspRowStatus' => $value['vRtrMplsLspRowStatus'] ?? null,
            'mplsLspLastChange' => round(($value['vRtrMplsLspLastChange'] ?? 0) / 100),
            'mplsLspName' => $value['vRtrMplsLspName'] ?? null,
            'mplsLspAdminState' => $value['vRtrMplsLspAdminState'] ?? null,
            'mplsLspOperState' => $value['vRtrMplsLspOperState'] ?? null,
            'mplsLspFromAddr' => $this->parseIpField($value, 'vRtrMplsLspNgFromAddr'),
            'mplsLspToAddr' => $this->parseIpField($value, 'vRtrMplsLspNgToAddr'),
            'mplsLspType' => $value['vRtrMplsLspType'] ?? null,
            'mplsLspFastReroute' => $value['vRtrMplsLspFastReroute'] ?? null,
        ]));
    }

    /**
     * @param  Collection  $lsps  collecton of synchronized lsp objects from discoverMplsLsps()
     * @return Collection MplsLspPath objects
     */
    public function discoverMplsPaths($lsps): Collection
    {
        return SnmpQuery::hideMib()->enumStrings()->abortOnFailure()->walk([
            'TIMETRA-MPLS-MIB::vRtrMplsLspPathTable',
            'TIMETRA-MPLS-MIB::vRtrMplsLspPathLastChange',
        ])->mapTable(function ($value, $vrf_oid, $lsp_oid, $path_oid) use ($lsps): ?MplsLspPath {
            $lsp = $lsps->where('lsp_oid', $lsp_oid)->firstWhere('vrf_oid', $vrf_oid);
            $lsp_id = $lsp?->lsp_id;

            if (! $lsp_id) {
                return null;
            }

            return new MplsLspPath([
                'lsp_id' => $lsp_id,
                'path_oid' => $path_oid,
                'device_id' => $this->getDeviceId(),
                'mplsLspPathRowStatus' => $value['vRtrMplsLspPathRowStatus'] ?? null,
                'mplsLspPathLastChange' => round(($value['vRtrMplsLspPathLastChange'] ?? 0) / 100),
                'mplsLspPathType' => $value['vRtrMplsLspPathType'] ?? null,
                'mplsLspPathBandwidth' => $value['vRtrMplsLspPathBandwidth'] ?? null,
                'mplsLspPathOperBandwidth' => $value['vRtrMplsLspPathOperBandwidth'] ?? null,
                'mplsLspPathAdminState' => $value['vRtrMplsLspPathAdminState'] ?? null,
                'mplsLspPathOperState' => $value['vRtrMplsLspPathOperState'] ?? null,
                'mplsLspPathState' => $value['vRtrMplsLspPathState'] ?? null,
                'mplsLspPathFailCode' => $value['vRtrMplsLspPathFailCode'] ?? null,
                'mplsLspPathFailNodeAddr' => $value['vRtrMplsLspPathFailNodeAddr'] ?? null,
                'mplsLspPathMetric' => $value['vRtrMplsLspPathMetric'] ?? null,
                'mplsLspPathOperMetric' => $value['vRtrMplsLspPathOperMetric'] ?? null,
                'mplsLspPathTunnelARHopListIndex' => $value['vRtrMplsLspPathTunnelARHopListIndex'] ?? null,
                'mplsLspPathTunnelCHopListIndex' => $value['vRtrMplsLspPathTunnelCRHopListIndex'] ?? null,
            ]);
        })->filter();
    }

    /**
     * @return Collection MplsSdp objects
     */
    public function discoverMplsSdps(): Collection
    {
        return SnmpQuery::hideMib()->enumStrings()->walk('TIMETRA-SDP-MIB::sdpInfoTable')->mapTable(fn ($value): MplsSdp => new MplsSdp([
            'sdp_oid' => $value['sdpId'],
            'device_id' => $this->getDeviceId(),
            'sdpRowStatus' => $value['sdpRowStatus'] ?? null,
            'sdpDelivery' => $value['sdpDelivery'] ?? null,
            'sdpDescription' => $value['sdpDescription'] ?? null,
            'sdpAdminStatus' => $value['sdpAdminStatus'] ?? null,
            'sdpOperStatus' => $value['sdpOperStatus'] ?? null,
            'sdpAdminPathMtu' => $value['sdpAdminPathMtu'] ?? null,
            'sdpOperPathMtu' => $value['sdpOperPathMtu'] ?? null,
            'sdpLastMgmtChange' => round(($value['sdpLastMgmtChange'] ?? 0) / 100),
            'sdpLastStatusChange' => round(($value['sdpLastStatusChange'] ?? 0) / 100),
            'sdpActiveLspType' => $value['sdpActiveLspType'] ?? null,
            'sdpFarEndInetAddressType' => $value['sdpFarEndInetAddressType'] ?? null,
            'sdpFarEndInetAddress' => IP::fromHexString($value['sdpFarEndInetAddress'] ?? $value['sdpFarEndIpAddress'] ?? '', true),
        ]));
    }

    /**
     * @return Collection MplsService objects
     */
    public function discoverMplsServices(): Collection
    {
        return SnmpQuery::hideMib()->enumStrings()->abortOnFailure()->walk([
            'TIMETRA-SERV-MIB::svcBaseInfoTable',
            'TIMETRA-SERV-MIB::svcTlsInfoTable',
        ])->mapTable(function ($value): ?MplsService {
            // Workaround, remove some default entries we do not want to see
            if (preg_match('/^\w* Service for internal purposes only/', (string) $value['svcDescription'])) {
                return null;
            }

            return new MplsService([
                'svc_oid' => $value['svcId'],
                'device_id' => $this->getDeviceId(),
                'svcRowStatus' => $value['svcRowStatus'] ?? null,
                'svcType' => $value['svcType'] ?? null,
                'svcCustId' => $value['svcCustId'] ?? null,
                'svcAdminStatus' => $value['svcAdminStatus'] ?? null,
                'svcOperStatus' => $value['svcOperStatus'] ?? null,
                'svcDescription' => $value['svcDescription'] ?? null,
                'svcMtu' => $value['svcMtu'] ?? null,
                'svcNumSaps' => $value['svcNumSaps'] ?? null,
                'svcNumSdps' => $value['svcNumSdps'] ?? null,
                'svcLastMgmtChange' => round(($value['svcLastMgmtChange'] ?? 0) / 100),
                'svcLastStatusChange' => round(($value['svcLastStatusChange'] ?? 0) / 100),
                'svcVRouterId' => $value['svcVRouterId'] ?? null,
                'svcTlsMacLearning' => $value['svcTlsMacLearning'] ?? null,
                'svcTlsStpAdminStatus' => $value['svcTlsStpAdminStatus'] ?? null,
                'svcTlsStpOperStatus' => $value['svcTlsStpOperStatus'] ?? null,
                'svcTlsFdbTableSize' => $value['svcTlsFdbTableSize'] ?? null,
                'svcTlsFdbNumEntries' => $value['svcTlsFdbNumEntries'] ?? null,
            ]);
        })->filter();
    }

    /**
     * @return Collection MplsSap objects
     */
    public function discoverMplsSaps($svcs): Collection
    {
        $svcs = $svcs->keyBy('svc_oid');

        return SnmpQuery::hideMib()->enumStrings()->abortOnFailure()->walk([
            'TIMETRA-SAP-MIB::sapBaseInfoTable',
            'TIMETRA-SAP-MIB::sapBaseStatsTable',
        ])->mapTable(function ($value, $svcId, $sapPortId, $sapEncapValue) use ($svcs): ?MplsSap {
            // Workaround, there are some oids not covered by actual MIB, try to filter them
            // i.e. sapBaseInfoEntry.300.118208001.1342177283.10
            if (! isset($value['sapDescription'])) {
                return null;
            }

            // remove some default entries we do not want to see
            if (str_starts_with((string) $value['sapDescription'], 'Internal SAP')) {
                return null;
            }

            $svc = $svcs->get($svcId);
            if (! $svc) {
                return null;
            }

            return new MplsSap([
                'svc_id' => $svc->svc_id,
                'svc_oid' => $svcId,
                'sapPortId' => $sapPortId,
                'device_id' => $this->getDeviceId(),
                'sapEncapValue' => $this->nokiaEncap($sapEncapValue),
                'sapRowStatus' => $value['sapRowStatus'],
                'sapType' => $value['sapType'],
                'sapDescription' => $value['sapDescription'],
                'sapAdminStatus' => $value['sapAdminStatus'],
                'sapOperStatus' => $value['sapOperStatus'],
                'sapLastMgmtChange' => round(($value['sapLastMgmtChange'] ?? 0) / 100),
                'sapLastStatusChange' => round(($value['sapLastStatusChange'] ?? 0) / 100),
                'sapIngressBytes' => ($value['sapBaseStatsIngressPchipOfferedLoPrioOctets'] ?? 0) + ($value['sapBaseStatsIngressPchipOfferedHiPrioOctets'] ?? 0),
                'sapEgressBytes' => ($value['sapBaseStatsEgressQchipForwardedOutProfOctets'] ?? 0) + ($value['sapBaseStatsEgressQchipForwardedInProfOctets'] ?? 0),
                'sapIngressDroppedBytes' => ($value['sapBaseStatsIngressQchipDroppedLoPrioOctets'] ?? 0) + ($value['sapBaseStatsIngressQchipDroppedHiPrioOctets'] ?? 0),
                'nsapEgressDroppedBytes' => ($value['sapBaseStatsEgressQchipDroppedOutProfOctets'] ?? 0) + ($value['sapBaseStatsEgressQchipDroppedInProfOctets'] ?? 0),
            ]);
        })->filter();
    }

    /**
     * @param  array<string, string>  $value  sapBaseStatsTable row
     */
    public static function sapIngressOctets(array $value, ?string $hardware): int|float
    {
        // The 7210 SAS returns 0 or a huge bogus value for the offered counters
        if (str_starts_with((string) $hardware, '7210')) {
            return ($value['sapBaseStatsIngressQchipForwardedInProfOctets'] ?? 0)
                + ($value['sapBaseStatsIngressQchipForwardedOutProfOctets'] ?? 0)
                + ($value['sapBaseStatsIngressQchipDroppedHiPrioOctets'] ?? 0)
                + ($value['sapBaseStatsIngressQchipDroppedLoPrioOctets'] ?? 0);
        }

        return ($value['sapBaseStatsIngressPchipOfferedHiPrioOctets'] ?? 0)
            + ($value['sapBaseStatsIngressPchipOfferedLoPrioOctets'] ?? 0)
            + ($value['sapBaseStatsIngressPchipOfferedUncoloredOctets'] ?? 0);
    }

    /**
     * @return Collection MplsSdpBind objects
     */
    public function discoverMplsSdpBinds($sdps, $svcs): Collection
    {
        return SnmpQuery::hideMib()->enumStrings()->numericIndex()->abortOnFailure()->walk([
            'TIMETRA-SDP-MIB::sdpBindTable',
            'TIMETRA-SDP-MIB::sdpBindBaseStatsTable',
        ])->mapTable(function ($value, $svcId) use ($sdps, $svcs): ?MplsSdpBind {
            $bind_id = str_replace(' ', '', $value['sdpBindId'] ?? '');
            $sdp_oid = hexdec(substr($bind_id, 0, 8));
            $svc_oid = hexdec(substr($bind_id, 8, 8));
            $sdp = $sdps->firstWhere('sdp_oid', $sdp_oid);
            $svc = $svcs->firstWhere('svc_oid', $svc_oid);
            $sdp_id = $sdp?->sdp_id;
            $svc_id = $svc?->svc_id;

            if ($sdp_id && $svc_id && $sdp_oid && $svc_oid) {
                return new MplsSdpBind([
                    'sdp_id' => $sdp_id,
                    'svc_id' => $svc_id,
                    'sdp_oid' => $sdp_oid,
                    'svc_oid' => $svc_oid,
                    'device_id' => $this->getDeviceId(),
                    'sdpBindRowStatus' => $value['sdpBindRowStatus'],
                    'sdpBindAdminStatus' => $value['sdpBindAdminStatus'] ?? null,
                    'sdpBindOperStatus' => $value['sdpBindOperStatus'] ?? null,
                    'sdpBindLastMgmtChange' => round(($value['sdpBindLastMgmtChange'] ?? 0) / 100),
                    'sdpBindLastStatusChange' => round(($value['sdpBindLastStatusChange'] ?? 0) / 100),
                    'sdpBindType' => $value['sdpBindType'],
                    'sdpBindVcType' => $value['sdpBindVcType'],
                    'sdpBindBaseStatsIngFwdPackets' => $value['sdpBindBaseStatsIngressForwardedPackets'] ?? null,
                    'sdpBindBaseStatsIngFwdOctets' => $value['sdpBindBaseStatsIngFwdOctets'] ?? null,
                    'sdpBindBaseStatsEgrFwdPackets' => $value['sdpBindBaseStatsEgressForwardedPackets'] ?? null,
                    'sdpBindBaseStatsEgrFwdOctets' => $value['sdpBindBaseStatsEgressForwardedOctets'] ?? null,
                ]);
            }

            return null;
        })->filter();
    }

    /**
     * @return Collection MplsTunnelArHop objects
     */
    public function discoverMplsTunnelArHops($paths): Collection
    {
        return SnmpQuery::hideMib()->abortOnFailure()->walk([
            'MPLS-TE-MIB::mplsTunnelARHopTable',
            'TIMETRA-MPLS-MIB::vRtrMplsTunnelARHopTable',
        ])->mapTable(function ($value, $mplsTunnelARHopListIndex, $mplsTunnelARHopIndex) use ($paths): ?MplsTunnelArHop {
            $lsp_path_id = $paths->firstWhere('mplsLspPathTunnelARHopListIndex', $mplsTunnelARHopListIndex)?->lsp_path_id;

            if (isset($mplsTunnelARHopListIndex, $mplsTunnelARHopIndex, $lsp_path_id)) {
                $protection = intval($value['vRtrMplsTunnelARHopProtection'], 16);

                // vRtrMplsTunnelARHopProtection Bits
                $localAvailable = 0b10000000;
                $localInUse = 0b01000000;
                $bandwidthProtected = 0b00100000;
                $nodeProtected = 0b00010000;
                $preemptionPending = 0b00001000;
                $nodeId = 0b00000100;

                $localLinkProtection = ($protection & $localAvailable) ? 'true' : 'false';
                $linkProtectionInUse = ($protection & $localInUse) ? 'true' : 'false';
                $bandwidthProtection = ($protection & $bandwidthProtected) ? 'true' : 'false';
                $nextNodeProtection = ($protection & $nodeProtected) ? 'true' : 'false';

                return new MplsTunnelArHop([
                    'mplsTunnelARHopListIndex' => $mplsTunnelARHopListIndex,
                    'mplsTunnelARHopIndex' => $mplsTunnelARHopIndex,
                    'lsp_path_id' => $lsp_path_id,
                    'device_id' => $this->getDeviceId(),
                    'mplsTunnelARHopAddrType' => $value['mplsTunnelARHopAddrType'] ?? null,
                    'mplsTunnelARHopIpv4Addr' => $value['mplsTunnelARHopIpv4Addr'] ?? null,
                    'mplsTunnelARHopIpv6Addr' => $value['mplsTunnelARHopIpv6Addr'] ?? null,
                    'mplsTunnelARHopAsNumber' => $value['mplsTunnelARHopAsNumber'] ?? null,
                    'mplsTunnelARHopStrictOrLoose' => $value['mplsTunnelARHopStrictOrLoose'] ?? null,
                    'mplsTunnelARHopRouterId' => $this->parseIpField($value, 'vRtrMplsTunnelARHopNgRouterId'),
                    'localProtected' => $localLinkProtection,
                    'linkProtectionInUse' => $linkProtectionInUse,
                    'bandwidthProtected' => $bandwidthProtection,
                    'nextNodeProtected' => $nextNodeProtection,
                ]);
            }

            return null;
        })->filter();
    }

    /**
     * @return Collection MplsTunnelCHop objects
     */
    public function discoverMplsTunnelCHops($paths): Collection
    {
        $lsp_ids = $paths->pluck('lsp_path_id', 'mplsLspPathTunnelCHopListIndex');

        return SnmpQuery::hideMib()
            ->walk('TIMETRA-MPLS-MIB::vRtrMplsTunnelCHopTable')
            ->mapTable(function ($value, $mplsTunnelCHopListIndex, $mplsTunnelCHopIndex) use ($lsp_ids): MplsTunnelCHop {
                $lsp_path_id = $lsp_ids->get($mplsTunnelCHopListIndex);

                return new MplsTunnelCHop([
                    'mplsTunnelCHopListIndex' => $mplsTunnelCHopListIndex,
                    'mplsTunnelCHopIndex' => $mplsTunnelCHopIndex,
                    'lsp_path_id' => $lsp_path_id,
                    'device_id' => $this->getDeviceId(),
                    'mplsTunnelCHopAddrType' => $value['vRtrMplsTunnelCHopAddrType'],
                    'mplsTunnelCHopIpv4Addr' => $value['vRtrMplsTunnelCHopIpv4Addr'],
                    'mplsTunnelCHopIpv6Addr' => $value['vRtrMplsTunnelCHopIpv6Addr'] ?? null,
                    'mplsTunnelCHopAsNumber' => $value['vRtrMplsTunnelCHopAsNumber'] ?? null,
                    'mplsTunnelCHopStrictOrLoose' => $value['vRtrMplsTunnelCHopStrictOrLoose'],
                    'mplsTunnelCHopRouterId' => $value['vRtrMplsTunnelCHopRtrID'],
                ]);
            });
    }

    /**
     * @return Collection MplsLsp objects
     */
    public function pollMplsLsps(): Collection
    {
        return SnmpQuery::hideMib()->abortOnFailure()->walk([
            'TIMETRA-MPLS-MIB::vRtrMplsLspTable',
            'TIMETRA-MPLS-MIB::vRtrMplsLspLastChange',
            'TIMETRA-MPLS-MIB::vRtrMplsLspStatTable',
        ])->mapTable(fn ($value, $vrf_oid, $lsp_oid): MplsLsp => new MplsLsp([
            'vrf_oid' => $vrf_oid,
            'lsp_oid' => $lsp_oid,
            'device_id' => $this->getDeviceId(),
            'mplsLspRowStatus' => $value['vRtrMplsLspRowStatus'],
            'mplsLspLastChange' => round(($value['vRtrMplsLspLastChange'] ?? 0) / 100),
            'mplsLspName' => $value['vRtrMplsLspName'] ?? null,
            'mplsLspAdminState' => $value['vRtrMplsLspAdminState'] ?? null,
            'mplsLspOperState' => $value['vRtrMplsLspOperState'] ?? null,
            'mplsLspFromAddr' => $this->parseIpField($value, 'vRtrMplsLspNgFromAddr'),
            'mplsLspToAddr' => $this->parseIpField($value, 'vRtrMplsLspNgToAddr'),
            'mplsLspType' => $value['vRtrMplsLspType'] ?? null,
            'mplsLspFastReroute' => $value['vRtrMplsLspFastReroute'] ?? null,
            'mplsLspAge' => abs($value['vRtrMplsLspAge'] ?? 0),
            'mplsLspTimeUp' => abs($value['vRtrMplsLspTimeUp'] ?? 0),
            'mplsLspTimeDown' => abs($value['vRtrMplsLspTimeDown'] ?? 0),
            'mplsLspPrimaryTimeUp' => abs($value['vRtrMplsLspPrimaryTimeUp'] ?? 0),
            'mplsLspTransitions' => $value['vRtrMplsLspTransitions'] ?? null,
            'mplsLspLastTransition' => abs(round(($value['vRtrMplsLspLastTransition'] ?? 0) / 100)),
            'mplsLspConfiguredPaths' => $value['vRtrMplsLspConfiguredPaths'] ?? null,
            'mplsLspStandbyPaths' => $value['vRtrMplsLspStandbyPaths'] ?? null,
            'mplsLspOperationalPaths' => $value['vRtrMplsLspOperationalPaths'] ?? null,
        ]));
    }

    /**
     * @param  Collection  $lsps  collecton of synchronized lsp objects from pollMplsLsps()
     * @return Collection MplsLspPath objects
     */
    public function pollMplsPaths($lsps): Collection
    {
        return SnmpQuery::hideMib()->enumStrings()->abortOnFailure()->walk([
            'TIMETRA-MPLS-MIB::vRtrMplsLspPathTable',
            'TIMETRA-MPLS-MIB::vRtrMplsLspPathLastChange',
            'TIMETRA-MPLS-MIB::vRtrMplsLspPathStatTable',
        ])->mapTable(function ($value, $vrf_oid, $lsp_oid, $path_oid) use ($lsps): ?MplsLspPath {
            $lsp = $lsps->where('lsp_oid', $lsp_oid)->firstWhere('vrf_oid', $vrf_oid);
            $lsp_id = $lsp?->lsp_id;

            if (! $lsp_id) {
                return null;
            }

            return new MplsLspPath([
                'lsp_id' => $lsp_id,
                'path_oid' => $path_oid,
                'device_id' => $this->getDeviceId(),
                'mplsLspPathRowStatus' => $value['vRtrMplsLspPathRowStatus'] ?? null,
                'mplsLspPathLastChange' => round(($value['vRtrMplsLspPathLastChange'] ?? 0) / 100),
                'mplsLspPathType' => $value['vRtrMplsLspPathType'] ?? null,
                'mplsLspPathBandwidth' => $value['vRtrMplsLspPathBandwidth'] ?? null,
                'mplsLspPathOperBandwidth' => $value['vRtrMplsLspPathOperBandwidth'] ?? null,
                'mplsLspPathAdminState' => $value['vRtrMplsLspPathAdminState'] ?? null,
                'mplsLspPathOperState' => $value['vRtrMplsLspPathOperState'] ?? null,
                'mplsLspPathState' => $value['vRtrMplsLspPathState'] ?? null,
                'mplsLspPathFailCode' => $value['vRtrMplsLspPathFailCode'] ?? null,
                'mplsLspPathFailNodeAddr' => $value['vRtrMplsLspPathFailNodeAddr'] ?? null,
                'mplsLspPathMetric' => $value['vRtrMplsLspPathMetric'] ?? null,
                'mplsLspPathOperMetric' => $value['vRtrMplsLspPathOperMetric'] ?? null,
                'mplsLspPathTimeUp' => abs($value['vRtrMplsLspPathTimeUp'] ?? 0),
                'mplsLspPathTimeDown' => abs($value['vRtrMplsLspPathTimeDown'] ?? 0),
                'mplsLspPathTransitionCount' => $value['vRtrMplsLspPathTransitionCount'] ?? null,
                'mplsLspPathTunnelARHopListIndex' => $value['vRtrMplsLspPathTunnelARHopListIndex'] ?? null,
                'mplsLspPathTunnelCHopListIndex' => $value['vRtrMplsLspPathTunnelCRHopListIndex'] ?? null,
            ]);
        })->filter();
    }

    /**
     * @return Collection MplsSdp objects
     */
    public function pollMplsSdps(): Collection
    {
        return SnmpQuery::hideMib()->enumStrings()->walk('TIMETRA-SDP-MIB::sdpInfoTable')->mapTable(fn ($value): MplsSdp => new MplsSdp([
            'sdp_oid' => $value['sdpId'],
            'device_id' => $this->getDeviceId(),
            'sdpRowStatus' => $value['sdpRowStatus'],
            'sdpDelivery' => $value['sdpDelivery'],
            'sdpDescription' => $value['sdpDescription'],
            'sdpAdminStatus' => $value['sdpAdminStatus'],
            'sdpOperStatus' => $value['sdpOperStatus'],
            'sdpAdminPathMtu' => $value['sdpAdminPathMtu'],
            'sdpOperPathMtu' => $value['sdpOperPathMtu'],
            'sdpLastMgmtChange' => round($value['sdpLastMgmtChange'] / 100),
            'sdpLastStatusChange' => round($value['sdpLastStatusChange'] / 100),
            'sdpActiveLspType' => $value['sdpActiveLspType'] ?? null,
            'sdpFarEndInetAddressType' => $value['sdpFarEndInetAddressType'] ?? null,
            'sdpFarEndInetAddress' => IP::fromHexString($value['sdpFarEndInetAddress'] ?? $value['sdpFarEndIpAddress'] ?? '', true),
        ]));
    }

    /**
     * @return Collection MplsService objects
     */
    public function pollMplsServices(): Collection
    {
        return SnmpQuery::hideMib()->enumStrings()->abortOnFailure()->walk([
            'TIMETRA-SERV-MIB::svcBaseInfoTable',
            'TIMETRA-SERV-MIB::svcTlsInfoTable',
        ])->mapTable(function ($value): ?MplsService {
            // Workaround, remove some default entries we do not want to see
            if (preg_match('/^\w* Service for internal purposes only/', (string) $value['svcDescription'])) {
                return null;
            }

            return new MplsService([
                'svc_oid' => $value['svcId'],
                'device_id' => $this->getDeviceId(),
                'svcRowStatus' => $value['svcRowStatus'] ?? null,
                'svcType' => $value['svcType'] ?? null,
                'svcCustId' => $value['svcCustId'] ?? null,
                'svcAdminStatus' => $value['svcAdminStatus'] ?? null,
                'svcOperStatus' => $value['svcOperStatus'] ?? null,
                'svcDescription' => $value['svcDescription'] ?? null,
                'svcMtu' => $value['svcMtu'] ?? null,
                'svcNumSaps' => $value['svcNumSaps'] ?? null,
                'svcNumSdps' => $value['svcNumSdps'] ?? null,
                'svcLastMgmtChange' => round(($value['svcLastMgmtChange'] ?? 0) / 100),
                'svcLastStatusChange' => round(($value['svcLastStatusChange'] ?? 0) / 100),
                'svcVRouterId' => $value['svcVRouterId'] ?? null,
                'svcTlsMacLearning' => $value['svcTlsMacLearning'] ?? null,
                'svcTlsStpAdminStatus' => $value['svcTlsStpAdminStatus'] ?? null,
                'svcTlsStpOperStatus' => $value['svcTlsStpOperStatus'] ?? null,
                'svcTlsFdbTableSize' => $value['svcTlsFdbTableSize'] ?? null,
                'svcTlsFdbNumEntries' => $value['svcTlsFdbNumEntries'] ?? null,
            ]);
        })->filter();
    }

    /**
     * @return Collection MplsSap objects
     */
    public function pollMplsSaps($svcs): Collection
    {
        $svcs = $svcs->keyBy('svc_oid');

        // cache a ifIndex -> ifName
        $ifIndexNames = $this->getDevice()->ports()->pluck('ifName', 'ifIndex');

        return SnmpQuery::hideMib()->enumStrings()->abortOnFailure()->walk([
            'TIMETRA-SAP-MIB::sapBaseInfoTable',
            'TIMETRA-SAP-MIB::sapBaseStatsTable',
        ])->mapTable(function ($value, $svcId, $sapPortId, $sapEncapValue) use ($svcs, $ifIndexNames): ?MplsSap {
            // Workaround, there are some oids not covered by actual MIB, try to filter them
            // i.e. sapBaseInfoEntry.300.118208001.1342177283.10
            if (! isset($value['sapDescription'])) {
                return null;
            }

            // remove some default entries we do not want to see
            if (str_starts_with((string) $value['sapDescription'], 'Internal SAP')) {
                return null;
            }

            $svc = $svcs->get($svcId);
            if (! $svc) {
                return null;
            }
            $svc_id = $svc->svc_id;

            // Any unused vlan on a port returns * in sapEncapValue but had OID .4095
            $specialQinQIdentifier = $this->nokiaEncap($sapEncapValue);
            if ($specialQinQIdentifier == '*') {
                $specialQinQIdentifier = '4095';
            }
            $traffic_id = $svcId . '.' . $sapPortId . '.' . $specialQinQIdentifier;

            //create SAP graphs
            $rrd_name = \LibreNMS\Data\Store\Rrd::safeName('sap-' . $traffic_id);
            $rrd_def = RrdDefinition::make()
                ->addDataset('sapIngressBits', 'DERIVE', 0)
                ->addDataset('sapEgressBits', 'DERIVE', 0)
                ->addDataset('sapIngressDroppedBits', 'DERIVE', 0)
                ->addDataset('sapEgressDroppedBits', 'DERIVE', 0);

            $fields = [
                'sapIngressBits' => self::sapIngressOctets($value, $this->getDevice()->hardware) * 8,
                'sapEgressBits' => (($value['sapBaseStatsEgressQchipForwardedOutProfOctets'] ?? 0) + ($value['sapBaseStatsEgressQchipForwardedInProfOctets'] ?? 0)) * 8,
                'sapIngressDroppedBits' => (($value['sapBaseStatsIngressQchipDroppedLoPrioOctets'] ?? 0) + ($value['sapBaseStatsIngressQchipDroppedHiPrioOctets'] ?? 0)) * 8,
                'sapEgressDroppedBits' => (($value['sapBaseStatsEgressQchipDroppedOutProfOctets'] ?? 0) + ($value['sapBaseStatsEgressQchipDroppedInProfOctets'] ?? 0)) * 8,
            ];

            $tags = [
                'traffic_id' => $traffic_id,
                'rrd_name' => $rrd_name,
                'rrd_def' => $rrd_def,
            ];

            app('Datastore')->put($this->getDeviceArray(), 'sap', $tags, $fields);
            $this->enableGraph('sap');

            return new MplsSap([
                'svc_id' => $svc_id,
                'svc_oid' => $svcId,
                'sapPortId' => $sapPortId,
                'ifName' => $ifIndexNames->get($sapPortId),
                'device_id' => $this->getDeviceId(),
                'sapEncapValue' => $this->nokiaEncap($sapEncapValue),
                'sapRowStatus' => $value['sapRowStatus'],
                'sapType' => $value['sapType'],
                'sapDescription' => $value['sapDescription'],
                'sapAdminStatus' => $value['sapAdminStatus'],
                'sapOperStatus' => $value['sapOperStatus'],
                'sapLastMgmtChange' => round($value['sapLastMgmtChange'] / 100),
                'sapLastStatusChange' => round($value['sapLastStatusChange'] / 100),
            ]);
        })->filter();
    }

    /**
     * @return Collection MplsSDpBind objects
     */
    public function pollMplsSdpBinds($sdps, $svcs): Collection
    {
        return SnmpQuery::hideMib()->numericIndex()->enumStrings()->abortOnFailure()->walk([
            'TIMETRA-SDP-MIB::sdpBindTable',
            'TIMETRA-SDP-MIB::sdpBindBaseStatsTable',
        ])->mapTable(function ($value, $svcId) use ($sdps, $svcs): ?MplsSdpBind {
            $bind_id = str_replace(' ', '', $value['sdpBindId'] ?? '');
            $sdp_oid = hexdec(substr($bind_id, 0, 8));
            $svc_oid = hexdec(substr($bind_id, 8, 8));
            $sdp = $sdps->firstWhere('sdp_oid', $sdp_oid);
            $svc = $svcs->firstWhere('svc_oid', $svc_oid);
            $sdp_id = $sdp?->sdp_id;
            $svc_id = $svc?->svc_id;

            if ($sdp_id && $svc_id && $sdp_oid && $svc_oid) {
                return new MplsSdpBind([
                    'sdp_id' => $sdp_id,
                    'svc_id' => $svc_id,
                    'sdp_oid' => $sdp_oid,
                    'svc_oid' => $svc_oid,
                    'device_id' => $this->getDeviceId(),
                    'sdpBindRowStatus' => $value['sdpBindRowStatus'] ?? null,
                    'sdpBindAdminStatus' => $value['sdpBindAdminStatus'] ?? null,
                    'sdpBindOperStatus' => $value['sdpBindOperStatus'] ?? null,
                    'sdpBindLastMgmtChange' => round(($value['sdpBindLastMgmtChange'] ?? 0) / 100),
                    'sdpBindLastStatusChange' => round(($value['sdpBindLastStatusChange'] ?? 0) / 100),
                    'sdpBindType' => $value['sdpBindType'] ?? null,
                    'sdpBindVcType' => $value['sdpBindVcType'] ?? null,
                    'sdpBindBaseStatsIngFwdPackets' => $value['sdpBindBaseStatsIngressForwardedPackets'] ?? null,
                    'sdpBindBaseStatsIngFwdOctets' => $value['sdpBindBaseStatsIngFwdOctets'] ?? null,
                    'sdpBindBaseStatsEgrFwdPackets' => $value['sdpBindBaseStatsEgressForwardedPackets'] ?? null,
                    'sdpBindBaseStatsEgrFwdOctets' => $value['sdpBindBaseStatsEgressForwardedOctets'] ?? null,
                ]);
            }

            return null;
        })->filter();
    }

    /**
     * @return Collection MplsTunnelArHop objects
     */
    public function pollMplsTunnelArHops($paths): Collection
    {
        return SnmpQuery::hideMib()->abortOnFailure()->walk([
            'MPLS-TE-MIB::mplsTunnelARHopTable',
            'TIMETRA-MPLS-MIB::vRtrMplsTunnelARHopTable',
        ])->mapTable(function ($value, $mplsTunnelARHopListIndex, $mplsTunnelARHopIndex) use ($paths): ?MplsTunnelArHop {
            $firstPath = $paths->firstWhere('mplsLspPathTunnelARHopListIndex', $mplsTunnelARHopListIndex);
            if (! isset($firstPath)) {
                return null;
            }
            $lsp_path_id = $firstPath->lsp_path_id;
            $protection = intval($value['vRtrMplsTunnelARHopProtection'] ?? 0, 16);

            // vRtrMplsTunnelARHopProtection Bits
            $localAvailable = 0b10000000;
            $localInUse = 0b01000000;
            $bandwidthProtected = 0b00100000;
            $nodeProtected = 0b00010000;
            $preemptionPending = 0b00001000;
            $nodeId = 0b00000100;

            $localLinkProtection = ($protection & $localAvailable) ? 'true' : 'false';
            $linkProtectionInUse = ($protection & $localInUse) ? 'true' : 'false';
            $bandwidthProtection = ($protection & $bandwidthProtected) ? 'true' : 'false';
            $nextNodeProtection = ($protection & $nodeProtected) ? 'true' : 'false';

            if (isset($mplsTunnelARHopListIndex, $mplsTunnelARHopIndex, $lsp_path_id)) {
                return new MplsTunnelArHop([
                    'mplsTunnelARHopListIndex' => $mplsTunnelARHopListIndex,
                    'mplsTunnelARHopIndex' => $mplsTunnelARHopIndex,
                    'lsp_path_id' => $lsp_path_id,
                    'device_id' => $this->getDeviceId(),
                    'mplsTunnelARHopAddrType' => $value['mplsTunnelARHopAddrType'] ?? null,
                    'mplsTunnelARHopIpv4Addr' => $value['mplsTunnelARHopIpv4Addr'] ?? null,
                    'mplsTunnelARHopIpv6Addr' => $value['mplsTunnelARHopIpv6Addr'] ?? null,
                    'mplsTunnelARHopAsNumber' => $value['mplsTunnelARHopAsNumber'] ?? null,
                    'mplsTunnelARHopStrictOrLoose' => $value['mplsTunnelARHopStrictOrLoose'] ?? null,
                    'mplsTunnelARHopRouterId' => $this->parseIpField($value, 'vRtrMplsTunnelARHopNgRouterId'),
                    'localProtected' => $localLinkProtection,
                    'linkProtectionInUse' => $linkProtectionInUse,
                    'bandwidthProtected' => $bandwidthProtection,
                    'nextNodeProtected' => $nextNodeProtection,
                ]);
            }

            return null;
        })->filter();
    }

    /**
     * @return Collection MplsTunnelCHop objects
     */
    public function pollMplsTunnelCHops($paths): Collection
    {
        $path_ids = $paths->pluck('lsp_path_id', 'mplsLspPathTunnelCHopListIndex');

        return SnmpQuery::hideMib()->walk('TIMETRA-MPLS-MIB::vRtrMplsTunnelCHopTable')
            ->mapTable(function ($value, $mplsTunnelCHopListIndex, $mplsTunnelCHopIndex) use ($path_ids): MplsTunnelCHop {
                $lsp_path_id = $path_ids[$mplsTunnelCHopListIndex] ?? null;

                return new MplsTunnelCHop([
                    'mplsTunnelCHopListIndex' => $mplsTunnelCHopListIndex,
                    'mplsTunnelCHopIndex' => $mplsTunnelCHopIndex,
                    'lsp_path_id' => $lsp_path_id,
                    'device_id' => $this->getDeviceId(),
                    'mplsTunnelCHopAddrType' => $value['vRtrMplsTunnelCHopAddrType'] ?? null,
                    'mplsTunnelCHopIpv4Addr' => $value['vRtrMplsTunnelCHopIpv4Addr'] ?? null,
                    'mplsTunnelCHopIpv6Addr' => $value['vRtrMplsTunnelCHopIpv6Addr'] ?? null,
                    'mplsTunnelCHopAsNumber' => $value['vRtrMplsTunnelCHopAsNumber'] ?? null,
                    'mplsTunnelCHopStrictOrLoose' => $value['vRtrMplsTunnelCHopStrictOrLoose'] ?? null,
                    'mplsTunnelCHopRouterId' => $value['vRtrMplsTunnelCHopRtrID'] ?? null,
                ]);
            });
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessSnr(): array
    {
        $sensors = [];

        $carrier = SnmpQuery::cache()->walk('IF-MIB::ifName')->valuesByIndex();
        $data = SnmpQuery::walk('TIMETRA-CELLULAR-MIB::tmnxCellPortSinr')->valuesByIndex($carrier);

        foreach ($data as $index => $entry) {
            if (isset($entry['TIMETRA-CELLULAR-MIB::tmnxCellPortSinr'])) {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Snr,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.6527.3.1.2.109.3.1.1.1.12.' . $index,
                    'timos',
                    $index,
                    'SNR: ' . $entry['IF-MIB::ifName'],
                    $entry['TIMETRA-CELLULAR-MIB::tmnxCellPortSinr'] / 10,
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
    public function discoverWirelessRsrq(): array
    {
        $sensors = [];

        $carrier = SnmpQuery::cache()->walk('IF-MIB::ifName')->valuesByIndex();
        $data = SnmpQuery::walk('TIMETRA-CELLULAR-MIB::tmnxCellPortRsrq')->valuesByIndex($carrier);

        foreach ($data as $index => $entry) {
            if (isset($entry['TIMETRA-CELLULAR-MIB::tmnxCellPortRsrq'])) {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Rsrq,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.6527.3.1.2.109.3.1.1.1.11.' . $index,
                    'timos',
                    $index,
                    'RSRQ: ' . $entry['IF-MIB::ifName'],
                    $entry['TIMETRA-CELLULAR-MIB::tmnxCellPortRsrq']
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
        $sensors = [];

        $carrier = SnmpQuery::cache()->walk('IF-MIB::ifName')->valuesByIndex();
        $data = SnmpQuery::walk('TIMETRA-CELLULAR-MIB::tmnxCellPortRssi')->valuesByIndex($carrier);

        foreach ($data as $index => $entry) {
            if (isset($entry['TIMETRA-CELLULAR-MIB::tmnxCellPortRssi'])) {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Rssi,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.6527.3.1.2.109.3.1.1.1.8.' . $index,
                    'timos',
                    $index,
                    'RSSI: ' . $entry['IF-MIB::ifName'],
                    $entry['TIMETRA-CELLULAR-MIB::tmnxCellPortRssi'],
                );
            }
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessRsrp(): array
    {
        $sensors = [];

        $carrier = SnmpQuery::cache()->walk('IF-MIB::ifName')->valuesByIndex();
        $data = SnmpQuery::walk('TIMETRA-CELLULAR-MIB::tmnxCellPortRsrp')->valuesByIndex($carrier);

        foreach ($data as $index => $entry) {
            if (isset($entry['TIMETRA-CELLULAR-MIB::tmnxCellPortRsrp'])) {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Rsrp,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.6527.3.1.2.109.3.1.1.1.9.' . $index,
                    'timos',
                    $index,
                    'RSRP: ' . $entry['IF-MIB::ifName'],
                    $entry['TIMETRA-CELLULAR-MIB::tmnxCellPortRsrp'],
                );
            }
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessChannel(): array
    {
        $sensors = [];

        $carrier = SnmpQuery::cache()->walk('IF-MIB::ifName')->valuesByIndex();
        $data = SnmpQuery::walk('TIMETRA-CELLULAR-MIB::tmnxCellPortChannelNumber')->valuesByIndex($carrier);

        foreach ($data as $index => $entry) {
            if (isset($entry['TIMETRA-CELLULAR-MIB::tmnxCellPortChannelNumber'])) {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Channel,
                    $this->getDeviceId(),
                    '.1.3.6.1.4.1.6527.3.1.2.109.3.1.1.1.5.' . $index,
                    'timos',
                    $index,
                    'CHANNEL: ' . $entry['IF-MIB::ifName'],
                    $entry['TIMETRA-CELLULAR-MIB::tmnxCellPortChannelNumber']
                );
            }
        }

        return $sensors;
    }

    public function discoverEntityPhysical(): Collection
    {
        $inventory = new Collection;

        $chassis = SnmpQuery::walk('TIMETRA-CHASSIS-MIB::tmnxChassisType')->pluck();
        $chassisTypes = SnmpQuery::walk('TIMETRA-CHASSIS-MIB::tmnxChassisTypeTable')->table(1);
        $hardware = SnmpQuery::enumStrings()->walk('TIMETRA-CHASSIS-MIB::tmnxHwTable');

        foreach ($hardware->table(2) as $tmnxChassisIndex => $chassisContents) {
            $type = $chassis[$tmnxChassisIndex];

            if (isset($chassisTypes[$type])) {
                $inventory->push(new EntPhysical([
                    'entPhysicalIndex' => $tmnxChassisIndex,
                    'entPhysicalDescr' => $chassisTypes[$type]['TIMETRA-CHASSIS-MIB::tmnxChassisTypeDescription'] ?? null,
                    'entPhysicalClass' => 'chassis',
                    'entPhysicalContainedIn' => 0,
                    'entPhysicalName' => $chassisTypes[$type]['TIMETRA-CHASSIS-MIB::tmnxChassisTypeName'] ?? null,
                ]));
            }

            foreach ($chassisContents as $tmnxHwIndex => $entry) {
                $inventory->push(new EntPhysical([
                    'entPhysicalIndex' => $tmnxHwIndex,
                    'entPhysicalClass' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwClass'] ?? null,
                    //                    'entPhysicalDescr' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwID'],
                    'entPhysicalName' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwName'] ?? null,
                    'entPhysicalModelName' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwMfgBoardNumber'] ?? null,
                    'entPhysicalSerialNum' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwSerialNumber'] ?? null,
                    'entPhysicalContainedIn' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwContainedIn'] ?? 0,
                    'entPhysicalMfgName' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwMfgBoardNumber'] ?? null,
                    'entPhysicalParentRelPos' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwParentRelPos'] ?? -1,
                    'entPhysicalHardwareRev' => '1.0',
                    'entPhysicalFirmwareRev' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwBootCodeVersion'] ?? null,
                    'entPhysicalSoftwareRev' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwBootCodeVersion'] ?? null,
                    'entPhysicalIsFRU' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwIsFRU'] ?? null,
                    'entPhysicalAlias' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwAlias'] ?? null,
                    'entPhysicalAssetID' => $entry['TIMETRA-CHASSIS-MIB::tmnxHwAssetID'] ?? null,
                ]));
            }
        }

        return $inventory;
    }

    /**
     * Discover VLANs on Nokia TiMOS devices
     *
     * Uses parent Q-BRIDGE-MIB discovery first, then falls back to
     * extracting VLAN IDs from SAP encapsulation values.
     *
     * @return Collection of Vlan objects
     */
    public function discoverVlans(): Collection
    {
        // Try standard Q-BRIDGE-MIB discovery from parent
        $vlans = parent::discoverVlans();
        if ($vlans->isNotEmpty()) {
            return $vlans;
        }

        // Fallback: Extract VLANs from SAP encapsulation values
        return SnmpQuery::hideMib()->walk('TIMETRA-SAP-MIB::sapBaseInfoTable')
            ->mapTable(function ($data, $svcId, $sapPortId, $sapEncapValue): ?Vlan {
                $vlanNumber = $this->extractVlanFromEncapValue($sapEncapValue);

                if ($vlanNumber < 1 || $vlanNumber > 4094) {
                    return null;
                }

                return new Vlan([
                    'vlan_vlan' => $vlanNumber,
                    'vlan_name' => "VLAN $vlanNumber",
                ]);
            })->filter()->unique('vlan_vlan')->values();
    }

    /**
     * Discover VLAN-Port associations on Nokia TiMOS devices
     *
     * Uses parent Q-BRIDGE-MIB discovery first, then falls back to
     * extracting port membership from SAP encapsulation values.
     *
     * @param  Collection  $vlans  Collection of discovered Vlan objects
     * @return Collection of PortVlan objects
     */
    public function discoverVlanPorts($vlans): Collection
    {
        // Try standard Q-BRIDGE-MIB discovery from parent
        $portVlans = parent::discoverVlanPorts($vlans);
        if ($portVlans->isNotEmpty()) {
            return $portVlans;
        }

        // Fallback: Extract VLAN-Port associations from SAP encapsulation values
        return SnmpQuery::hideMib()->walk('TIMETRA-SAP-MIB::sapBaseInfoTable')
            ->mapTable(function ($data, $svcId, $sapPortId, $sapEncapValue) use ($vlans): ?PortVlan {
                $vlanNumber = $this->extractVlanFromEncapValue($sapEncapValue);

                if ($vlanNumber < 1 || $vlanNumber > 4094) {
                    return null;
                }

                $vlan = $vlans->firstWhere('vlan_vlan', $vlanNumber);
                if (! $vlan) {
                    return null;
                }

                $portId = PortCache::getIdFromIfIndex((int) $sapPortId, $this->getDevice());
                if (! $portId) {
                    return null;
                }

                return new PortVlan([
                    'port_id' => $portId,
                    'vlan' => $vlanNumber,
                    'state' => 'tagged',
                ]);
            })->filter()->unique(fn ($item): string => $item->port_id . '-' . $item->vlan)->values();
    }

    /**
     * Extract outer VLAN ID from TmnxEncapVal
     *
     * TmnxEncapVal uses:
     * - Lower 12 bits for dot1q (simple VLAN)
     * - Lower 16 bits for outer VLAN in QinQ
     * - Upper 16 bits for inner VLAN in QinQ
     *
     * @param  int|string  $encapVal  The encoded encapsulation value
     * @return int The VLAN ID (outer VLAN for QinQ)
     */
    private function extractVlanFromEncapValue($encapVal): int
    {
        $encapVal = (int) $encapVal;

        // Extract lower 12 bits for VLAN ID
        return $encapVal & 0x0FFF;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function parseIpField(array $data, string $ngField): ?string
    {
        if (isset($data[$ngField])) {
            try {
                if (is_string($data[$ngField]) && preg_match('/^([0-9A-Fa-f]{2} ?)+$/', $data[$ngField])) {
                    return IP::fromHexString($data[$ngField])->uncompressed();
                }

                return IP::parse($data[$ngField])->uncompressed();
            } catch (InvalidIpException) {
                return null;
            }
        }

        $nonNg = str_replace('Ng', '', $ngField);

        return $data[$nonNg] ?? null;
    }

    public function discoverTransceivers(): Collection
    {
        return SnmpQuery::enumStrings()->walk([
            'TIMETRA-PORT-MIB::tmnxPortAdminStatus',
            'TIMETRA-PORT-MIB::tmnxPortSFPEquipped',
            'TIMETRA-PORT-MIB::tmnxPortSFPConnectorCode',
            'TIMETRA-PORT-MIB::tmnxPortSFPVendorOUI',
            'TIMETRA-PORT-MIB::tmnxPortSFPVendorSerialNum',
            'TIMETRA-PORT-MIB::tmnxPortSFPVendorPartNum',
            'TIMETRA-PORT-MIB::tmnxPortSFPVendorManufactureDate',
            'TIMETRA-PORT-MIB::tmnxPortSFPStatus',
            'TIMETRA-PORT-MIB::tmnxPortSFPNumLanes',
            'TIMETRA-PORT-MIB::tmnxPortTransceiverType',
            'TIMETRA-PORT-MIB::tmnxPortTransceiverLaserWaveLen',
            'TIMETRA-PORT-MIB::tmnxPortTransceiverDiagCapable',
            'TIMETRA-PORT-MIB::tmnxPortTransceiverModelNumber',
        ])->mapTable(function ($data, $chassisIndex, $portId): ?Transceiver {
            // Skip ports that are not inService (inService)
            if (($data['TIMETRA-PORT-MIB::tmnxPortAdminStatus'] ?? '') !== 'inService') {
                return null;
            }

            // Skip ports without SFP equipped
            if (($data['TIMETRA-PORT-MIB::tmnxPortSFPEquipped'] ?? 'false') !== 'true') {
                return null;
            }

            // portId is the same as ifIndex in Nokia TiMOS
            $ifIndex = $portId;

            // Map connector codes to standardized names
            $connector = match ($data['TIMETRA-PORT-MIB::tmnxPortSFPConnectorCode'] ?? 'unknown') {
                'sc' => 'SC',
                'lc' => 'LC',
                'mt-rj' => 'MTRJ',
                'mu' => 'MU',
                'sg' => 'SG',
                'opticalPigtail' => 'AOC',
                'copperPigtail' => 'DAC',
                'mpo1x12' => 'MPO-12',
                'mpo2x16' => 'MPO-16',
                'mpo2x12' => 'MPO-12',
                'mpo1x16' => 'MPO-16',
                'rj45' => 'RJ45',
                'hssdcII' => 'HSSDC',
                'fiberJack' => 'FJ',
                'bncortnc' => 'BNC/TNC',
                'fiberChannel-Style1-CopperConnector', 'fiberChannel-Style2-CopperConnector', 'fiberChannelCoaxialHeaders' => 'FC',
                'noSepConn' => 'None',
                'mxc2x16' => 'MXC',
                'cs' => 'CS',
                'snOptConn' => 'SN',
                default => null,
            };

            // Map transceiver types
            $type = match ($data['TIMETRA-PORT-MIB::tmnxPortTransceiverType'] ?? 'unknown') {
                'sfpTransceiver' => 'SFP',
                'xfpTransceiver' => 'XFP',
                'qsfpTransceiver' => 'QSFP',
                'qsfpPlusTransceiver' => 'QSFP+',
                'cfp2OrQsfp28Transceiver' => 'CFP2/QSFP28',
                'cfpTransceiver' => 'CFP',
                'cfp2AcoTransceiver' => 'CFP2-ACO',
                'cfp2DcoTransceiver' => 'CFP2-DCO',
                'cfp4Transceiver' => 'CFP4',
                'cfp8Transceiver' => 'CFP8',
                'cxpTransceiver' => 'CXP',
                'xenpakTransceiver' => 'XENPAK',
                'xpakTransceiver' => 'XPAK',
                'x2Transceiver' => 'X2',
                'dwdmSfpTransceiver' => 'DWDM-SFP',
                'gbic' => 'GBIC',
                'qsfpDdTransceiver' => 'QSFP-DD',
                'sfpDdTransceiver' => 'SFP-DD',
                'microQsfpTransceiver' => 'Micro-QSFP',
                'cdfpTransceiver', 'cdfp3Transceiver' => 'CDFP',
                default => $data['TIMETRA-PORT-MIB::tmnxPortTransceiverType'] ?? null,
            };

            // Handle wavelength - can be in nm (1-2000) or pm (850000-2000000)
            $wavelength = $data['TIMETRA-PORT-MIB::tmnxPortTransceiverLaserWaveLen'] ?? null;
            if ($wavelength !== null && $wavelength > 2000) {
                // Convert from picometers to nanometers
                $wavelength = (int) round($wavelength / 1000);
            }

            // DDM capability
            $ddm = match ($data['TIMETRA-PORT-MIB::tmnxPortTransceiverDiagCapable'] ?? 'notApplicable') {
                'true' => true,
                'false' => false,
                default => null,
            };

            return new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                'index' => "$chassisIndex.$portId",
                'entity_physical_index' => $ifIndex,
                'type' => $type,
                'vendor' => null, // Nokia MIB doesn't expose vendor name, only OUI
                'oui' => $data['TIMETRA-PORT-MIB::tmnxPortSFPVendorOUI'] ?? null,
                'model' => $data['TIMETRA-PORT-MIB::tmnxPortTransceiverModelNumber'] ?? $data['TIMETRA-PORT-MIB::tmnxPortSFPVendorPartNum'] ?? null,
                'serial' => $data['TIMETRA-PORT-MIB::tmnxPortSFPVendorSerialNum'] ?? null,
                'date' => $data['TIMETRA-PORT-MIB::tmnxPortSFPVendorManufactureDate'] ?? null,
                'ddm' => $ddm,
                'connector' => $connector,
                'wavelength' => $wavelength > 0 ? $wavelength : null,
                'channels' => (int) ($data['TIMETRA-PORT-MIB::tmnxPortSFPNumLanes'] ?? 1),
            ]);
        })->filter();
    }

    /**
     * Decode TmnxEncapVal to extract VLAN ID(s)
     *
     * @param  int|string  $encapVal  The encoded encapsulation value
     * @return array{outer: int, inner: int|null} Outer VLAN, and inner VLAN when QinQ
     *
     * @see TIMETRA-TC-MIB::TmnxEncapVal
     */
    public static function decodeEncapValue($encapVal): array
    {
        $encapVal = (int) $encapVal;

        // Null encapsulation
        if ($encapVal === 0) {
            return ['outer' => 0, 'inner' => null];
        }

        // Check for QinQ: if upper 16 bits have a value (ignoring special bits)
        $innerVlan = ($encapVal >> 16) & 0x0FFF;  // Upper 12 bits of upper 16 bits
        $outerVlan = $encapVal & 0x0FFF;          // Lower 12 bits

        if ($innerVlan > 0) {
            // QinQ encapsulation
            return ['outer' => $outerVlan, 'inner' => $innerVlan];
        }

        // Simple dot1q encapsulation - VLAN is in lower 12 bits
        return ['outer' => $outerVlan, 'inner' => null];
    }

    /**
     * Format TmnxEncapVal for display (Nokia-friendly format)
     *
     * @param  int|string  $encapVal  The encoded encapsulation value
     * @return string Formatted encap value (e.g., "500" or "100.200" for QinQ)
     */
    public static function formatEncapValue($encapVal): string
    {
        $decoded = self::decodeEncapValue($encapVal);

        if ($decoded['inner'] !== null) {
            // QinQ format: outer.inner
            return $decoded['outer'] . '.' . $decoded['inner'];
        }

        if ($decoded['outer'] == 4095) {
            return '*';  // Wildcard
        }

        return (string) $decoded['outer'];
    }

    /**
     * TiMOS has its own copy of the LLDP-MIB indexed by ifIndex
     *
     * @return Collection<int, Neighbor>
     */
    protected function discoverLldpNeighbors(): Collection
    {
        return SnmpQuery::hideMib()->walk('TIMETRA-LLDP-MIB::tmnxLldpRemTable')
            ->mapTable(function (array $entry, $timeMark, $ifIndex = null, $destMacIndex = null, $remIndex = null): ?Neighbor {
                if ($remIndex === null) {
                    return null; // invalid index
                }

                $lldpEntry = [];
                foreach ($entry as $column => $value) {
                    $lldpEntry[str_replace('tmnxLldpRem', 'lldpRem', $column)] = $value;
                }

                return NeighborParser::fromLldpRemEntry($lldpEntry, PortCache::getIdFromIfIndex($ifIndex, $this->getDeviceId()));
            })->filter()->values();
    }

    /**
     * Virtual routers (Base, VPRN and IES services) are indexed by vRtrID
     */
    public function discoverVrfs(): Collection
    {
        return SnmpQuery::hideMib()->walk([
            'TIMETRA-VRTR-MIB::vRtrName',
            'TIMETRA-VRTR-MIB::vRtrDescription',
            'TIMETRA-VRTR-MIB::vRtrAS4Byte',
            'TIMETRA-VRTR-MIB::vRtrRouteDistinguisher',
        ])->throwIfConnectionError()->mapTable(fn ($data, $vRtrID): Vrf => new Vrf([
            'vrf_oid' => (string) $vRtrID,
            'vrf_name' => $data['vRtrName'] ?? '',
            'bgpLocalAs' => ($data['vRtrAS4Byte'] ?? 0) ?: null,
            'mplsVpnVrfRouteDistinguisher' => RouteDistinguisher::parse($data['vRtrRouteDistinguisher'] ?? null),
            'mplsVpnVrfDescription' => $data['vRtrDescription'] ?? '',
        ]))->filter(fn (Vrf $vrf): bool => $vrf->vrf_name !== '')->values();
    }

    /**
     * vRtrIfIndex is only unique within a virtual router and IF-MIB only contains
     * the Base router (vRtrID 1) interfaces, so other virtual routers can't be mapped to ports
     */
    public function discoverVrfPorts(Collection $vrfs): Collection
    {
        $interfaces = SnmpQuery::hideMib()->walk('TIMETRA-VRTR-MIB::vRtrIfName.1')->throwIfConnectionError()->table(2);
        $members = array_fill_keys(array_keys($interfaces[1] ?? []), 1);

        return $this->vrfMemberPorts($members, $vrfs);
    }

    /**
     * Sessions of every virtual router are listed in the default context, indexed by vRtrID
     *
     * @return Collection<int, BgpPeer>
     */
    public function discoverBgpPeers(): Collection
    {
        $peers = collect($this->walkBgpTable('', 'TIMETRA-BGP-MIB', [
            'bgpPeerRemoteAs' => 'tBgpPeerNgPeerAS4Byte',
            'bgpPeerState' => 'tBgpPeerNgConnState',
            'bgpPeerAdminStatus' => 'tBgpPeerNgShutdown',
            'bgpLocalAddr' => 'tBgpPeerNgLocalAddress',
            'bgpPeerDescr' => 'tBgpPeerNgDescription',
            'bgpPeerLastError' => 'tBgpPeerNgOperLastError',
            'bgpPeerFsmEstablishedTime' => 'tBgpPeerFsmEstablishedTime',
            'bgpPeerInUpdates' => 'tBgpPeerNgOperInUpdates',
            'bgpPeerOutUpdates' => 'tBgpPeerNgOperOutUpdates',
            'bgpPeerInTotalMessages' => 'tBgpPeerNgOperInTotalMessages',
            'bgpPeerOutTotalMessages' => 'tBgpPeerNgOperOutTotalMessages',
        ]))->map(function (array $row, int|string $index): ?BgpPeer {
            $parts = explode('.', (string) $index);
            $vrfId = $this->bgpVrfId(array_shift($parts));
            if (isset($row['bgpPeerAdminStatus'])) {
                $row['bgpPeerAdminStatus'] = in_array($row['bgpPeerAdminStatus'], ['1', 'true']) ? 'stop' : 'start';
            }

            return $this->makeBgpPeer(Bgp::shiftInetAddress($parts), null, '', $vrfId, $row);
        })->filter()->values();

        return $peers->isNotEmpty() ? $peers : $this->discoverBgp4MibPeers('');
    }

    public function discoverBgpLocalAs(): ?int
    {
        return $this->bgpLocalAsFallback(parent::discoverBgpLocalAs(), 'TIMETRA-BGP-MIB::tBgpPeerNgLocalAS4Byte');
    }

    /**
     * Unicast prefix counts of IPv4 and IPv6 sessions are separate columns of the session table
     *
     * @return Collection<int, BgpPeerCbgp>
     */
    public function discoverBgpAddressFamilies(Collection $peers): Collection
    {
        $families = new Collection;

        foreach (['ipv4' => '', 'ipv6' => 'V6'] as $afi => $column) {
            $rows = $this->walkBgpTable('', 'TIMETRA-BGP-MIB', [
                'AcceptedPrefixes' => "tBgpPeerNgOper{$column}ReceivedPrefixes",
                'AdvertisedPrefixes' => "tBgpPeerNgOper{$column}SentPrefixes",
            ]);

            foreach ($rows as $index => $counters) {
                $parts = explode('.', (string) $index);
                array_shift($parts); // vRtrID
                $address = Bgp::shiftInetAddress($parts);
                if ($address?->getFamily() == $afi) {
                    $families->push($this->makeBgpAddressFamily($address, null, '', $afi, 'unicast', $counters));
                }
            }
        }

        return $families->filter()->values();
    }

    /**
     * TIMETRA-SERV-MIB::tlsFdbInfoTable is indexed by svcId and tlsFdbMacAddr.
     * Only entries where tlsFdbLocale is sap(1) are used, as these are the local learned MACs.
     * Other locales: sdp(2), cpm(3), endpoint(4), vxlan(5), evpnMpls(6), blackhole(7)
     *
     * tlsFdbPortId is a TmnxPortID, which equals ifIndex for physical ports.
     * tlsFdbEncapValue is a TmnxEncapVal, see decodeEncapValue().
     * Nokia SAP identifier format: ServiceID:PortId:EncapValue (e.g., 100:1/1/1:500)
     */
    public function discoverFdbTable(): Collection
    {
        // Walk only the required FDB columns for best performance
        // Testing showed: 5 columns = 388s, 3 columns = 144s, full table entry = 10+ min
        // The selective approach is fastest because tlsFdbInfoEntry has 25+ columns we don't need
        $fdb = SnmpQuery::walk([
            'TIMETRA-SERV-MIB::tlsFdbLocale',
            'TIMETRA-SERV-MIB::tlsFdbPortId',
            'TIMETRA-SERV-MIB::tlsFdbEncapValue',
        ])->mapTable(function ($data, $svcId, $mac): ?PortsFdb {
            if (($data['TIMETRA-SERV-MIB::tlsFdbLocale'] ?? null) != 1) {
                return null;
            }

            $tmnxPortId = $data['TIMETRA-SERV-MIB::tlsFdbPortId'] ?? 0;
            $port_id = PortCache::getIdFromIfIndex($tmnxPortId, $this->getDeviceId());
            if (! $port_id) {
                Log::debug("Could not find port for TmnxPortID $tmnxPortId (MAC: $mac, service: $svcId)");

                return null;
            }

            $encapValue = $data['TIMETRA-SERV-MIB::tlsFdbEncapValue'] ?? 0;
            $vlan = self::decodeEncapValue($encapValue)['outer']; // Use outer VLAN for FDB lookup

            // Skip if no valid VLAN (null encap or wildcard)
            if ($vlan == 0 || $vlan == 4095) {
                Log::debug("Skipping MAC $mac - no valid VLAN (encap: $encapValue, decoded: $vlan)");

                return null;
            }

            Log::debug("SAP $svcId:$tmnxPortId:" . self::formatEncapValue($encapValue) . " mac $mac vlan $vlan port $port_id");

            return new PortsFdb([
                'port_id' => $port_id,
                'mac_address' => Mac::parse($mac)->hex(),
                'vlan' => $vlan,
            ]);
        })->filter();

        return $fdb->isNotEmpty() ? $fdb : parent::discoverFdbTable();
    }

    /**
     * @author     Vitali Kari <vitali.kari@gmail.com>
     * @copyright  2018 Vitali Kari
     */
    private const array VRF_PORT_METADATA = [
        'ifName' => 'TIMETRA-VRTR-MIB::vRtrIfName',
        'ifAlias' => 'TIMETRA-VRTR-MIB::vRtrIfAlias',
        'ifDescr' => 'TIMETRA-VRTR-MIB::vRtrIfDescription',
        'ifSpeed' => 'TIMETRA-VRTR-MIB::vRtrIfSpeed',
        'ifType' => 'TIMETRA-VRTR-MIB::vRtrIfType',
        'ifMtu' => 'TIMETRA-VRTR-MIB::vRtrIfMtu',
    ];

    private const array VRF_PORT_COUNTERS = [
        'ifHCInOctets' => 'TIMETRA-VRTR-MIB::vRtrIfRxBytes',
        'ifHCOutOctets' => 'TIMETRA-VRTR-MIB::vRtrIfTxBytes',
        'ifHCInUcastPkts' => 'TIMETRA-VRTR-MIB::vRtrIfRxPkts',
        'ifHCOutUcastPkts' => 'TIMETRA-VRTR-MIB::vRtrIfTxPkts',
    ];

    protected function discoverPortData(): array
    {
        return $this->addVrfPorts(parent::discoverPortData(), self::VRF_PORT_METADATA);
    }

    protected function pollPortData(Collection $ports): array
    {
        $map = array_intersect_key(self::VRF_PORT_METADATA, ['ifName' => true, 'ifDescr' => true, 'ifAlias' => true, 'ifSpeed' => true]) + self::VRF_PORT_COUNTERS;

        return $this->addVrfPorts(parent::pollPortData($ports), $map);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, string>  $map
     * @return array<int, array<string, mixed>>
     */
    private function addVrfPorts(array $rows, array $map): array
    {
        $interfaces = SnmpQuery::enumStrings()
            ->walk(array_values($map))->throwIfFailed()->valuesByIndex();
        foreach ($interfaces as $key => $values) {
            if (! str_starts_with((string) $key, '1.')) {
                continue;
            }
            $index = (int) substr($key, 2);
            $vrf = IfMibParser::map($values, $map);
            if (empty($vrf['ifDescr'])) {
                $vrf['ifDescr'] = $vrf['ifName'] ?? '';
            }
            $rows[$index] = ($rows[$index] ?? []) + $vrf;
        }

        return $rows;
    }
}
