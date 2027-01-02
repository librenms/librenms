<?php

/**
 * Junos.php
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
 * @copyright  2025 Peca Nesovanovic
 * @copyright  2025 Tony Murray
 * @author     Peca Nesovanovic <peca.nesovanovic@sattrakt.com>
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Data\TimeSeries\MetricCollector;
use App\Facades\PortCache;
use App\Models\BgpPeer;
use App\Models\BgpPeerCbgp;
use App\Models\Device;
use App\Models\EntPhysical;
use App\Models\PortVlan;
use App\Models\Sla;
use App\Models\Transceiver;
use App\Models\Vlan;
use App\Models\VpnTunnel;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Discovery\BgpAddressFamilyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRsrpDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRsrqDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\Interfaces\Discovery\SlaDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Interfaces\Discovery\VlanDiscovery;
use LibreNMS\Interfaces\Discovery\VlanPortDiscovery;
use LibreNMS\Interfaces\Discovery\VpnTunnelDiscovery;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\Interfaces\Polling\SlaPolling;
use LibreNMS\Interfaces\Polling\VpnTunnelPolling;
use LibreNMS\OS\Traits\EntityMib;
use LibreNMS\Ports\IfMibParser;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\Bgp;
use LibreNMS\Util\IP;
use SnmpQuery;

class Junos extends \LibreNMS\OS implements BgpAddressFamilyDiscovery, SlaDiscovery, OSPolling, SlaPolling, TransceiverDiscovery, VlanDiscovery, VlanPortDiscovery, VpnTunnelDiscovery, VpnTunnelPolling, WirelessSnrDiscovery, WirelessRsrpDiscovery, WirelessRsrqDiscovery, WirelessRssiDiscovery
{
    use EntityMib {
        EntityMib::discoverEntityPhysical as discoverBaseEntityPhysical;
    }

    /** Received messages that show the DHCP service is in use, by graph. They fit in one request of 10 OIDs. */
    private const array DHCP_ACTIVITY_OIDS = [
        'junos_dhcpv4_server' => ['JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerBootRequestReceived.0'],
        'junos_dhcpv4_relay' => ['JUNIPER-JDHCP-MIB::jnxJdhcpRelayBootRequestReceived.0'],
        'junos_dhcpv6_server' => [
            'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerSolicitReceived.0',
            'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerRenewReceived.0',
            'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerRebindReceived.0',
            'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerInformationRequestReceived.0',
        ],
        'junos_dhcpv6_relay' => [
            'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelaySolicitReceived.0',
            'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayRenewReceived.0',
            'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayRebindReceived.0',
            'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayInformationRequestReceived.0',
        ],
    ];

    private const array DHCP_MESSAGE_OIDS = [
        'junos_dhcpv4_server' => [
            'discover' => 'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpDiscoverReceived.0',
            'request' => 'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpRequestReceived.0',
            'inform' => 'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpInformReceived.0',
            'decline' => 'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpDeclineReceived.0',
            'release' => 'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpReleaseReceived.0',
            'offer' => 'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpOfferSent.0',
            'ack' => 'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpAckSent.0',
            'nak' => 'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpNakSent.0',
        ],
        'junos_dhcpv4_relay' => [
            'discover' => 'JUNIPER-JDHCP-MIB::jnxJdhcpRelayDhcpDiscoverReceived.0',
            'request' => 'JUNIPER-JDHCP-MIB::jnxJdhcpRelayDhcpRequestReceived.0',
            'inform' => 'JUNIPER-JDHCP-MIB::jnxJdhcpRelayDhcpInformReceived.0',
            'decline' => 'JUNIPER-JDHCP-MIB::jnxJdhcpRelayDhcpDeclineReceived.0',
            'release' => 'JUNIPER-JDHCP-MIB::jnxJdhcpRelayDhcpReleaseReceived.0',
            'offer' => 'JUNIPER-JDHCP-MIB::jnxJdhcpRelayDhcpOfferSent.0',
            'ack' => 'JUNIPER-JDHCP-MIB::jnxJdhcpRelayDhcpAckSent.0',
            'nak' => 'JUNIPER-JDHCP-MIB::jnxJdhcpRelayDhcpNakSent.0',
        ],
        'junos_dhcpv6_server' => [
            'solicit' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerSolicitReceived.0',
            'request' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerRequestReceived.0',
            'confirm' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerConfirmReceived.0',
            'renew' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerRenewReceived.0',
            'rebind' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerRebindReceived.0',
            'information_request' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerInformationRequestReceived.0',
            'decline' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerDeclineReceived.0',
            'release' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerReleaseReceived.0',
            'advertise' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerAdvertiseSent.0',
            'reply' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerReplySent.0',
            'reconfigure' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerReconfigureSent.0',
        ],
        'junos_dhcpv6_relay' => [
            'solicit' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelaySolicitReceived.0',
            'request' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayRequestReceived.0',
            'confirm' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayConfirmReceived.0',
            'renew' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayRenewReceived.0',
            'rebind' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayRebindReceived.0',
            'information_request' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayInformationRequestReceived.0',
            'decline' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayDeclineReceived.0',
            'release' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayReleaseReceived.0',
            'advertise' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayAdvertiseSent.0',
            'reply' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayReplySent.0',
            'reconfigure' => 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayReconfigureSent.0',
        ],
    ];

    /** @return WirelessSensor[] */
    public function discoverWirelessSnr(): array
    {
        return $this->discoverWirelessWanSignal(WirelessSensorType::Snr, 'SNR', 35, 0, 13);
    }

    /** @return WirelessSensor[] */
    public function discoverWirelessRsrp(): array
    {
        return $this->discoverWirelessWanSignal(WirelessSensorType::Rsrp, 'RSRP', 32, -100, -90);
    }

    /** @return WirelessSensor[] */
    public function discoverWirelessRsrq(): array
    {
        return $this->discoverWirelessWanSignal(WirelessSensorType::Rsrq, 'RSRQ', 33, -20, -15);
    }

    /** @return WirelessSensor[] */
    public function discoverWirelessRssi(): array
    {
        return $this->discoverWirelessWanSignal(WirelessSensorType::Rssi, 'RSSI', 37, -85, -75);
    }

    /** @return WirelessSensor[] */
    private function discoverWirelessWanSignal(WirelessSensorType $type, string $metric, int $column, int $lowLimit, int $lowWarn): array
    {
        $sensors = [];
        $table = SnmpQuery::cache()->walk('JUNIPER-WIRELESS-WAN-MIB::jnxWirelessWANNetworkInfoTable')->table(1);
        foreach ($table as $index => $entry) {
            $index = ltrim((string) $index, '.');
            $value = trim((string) ($entry['JUNIPER-WIRELESS-WAN-MIB::jnxWirelessWANNetworkInfo' . $metric] ?? ''));
            // Junos uses DisplayString, including unit suffixes and N/A when unavailable.
            if (! preg_match('/^-?\d+(?:\.\d+)?(?:\s*dBm?)?$/i', $value)) {
                continue;
            }
            $current = (float) $value;
            if ($type === WirelessSensorType::Rssi && $current == 0) {
                continue;
            }
            $carrier = trim((string) ($entry['JUNIPER-WIRELESS-WAN-MIB::jnxWirelessWANNetworkInfoNetwork'] ?? '')) ?: 'Cellular';
            $mode = trim((string) ($entry['JUNIPER-WIRELESS-WAN-MIB::jnxWirelessWANNetworkInfoCurrentServiceMode'] ?? '')) ?: 'Unknown';
            $sensors[] = new WirelessSensor(
                $type, $this->getDeviceId(), '.1.3.6.1.4.1.2636.3.87.1.1.1.1.' . $column . '.' . $index,
                'junos', $index, "$carrier $mode $metric ($index)", $current,
                low_limit: $lowLimit, low_warn: $lowWarn,
            );
        }

        return $sensors;
    }

    public function discoverOS(Device $device): void
    {
        $response = SnmpQuery::get([
            'JUNIPER-MIB::jnxBoxDescr.0',
            'JUNIPER-MIB::jnxBoxSerialNo.0',
            'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisMemberSWVersion.0',
            'HOST-RESOURCES-MIB::hrSWInstalledName.1',
            'HOST-RESOURCES-MIB::hrSWInstalledName.2',
        ]);

        preg_match('/Juniper Networks, Inc. (?<hardware>\S+) .* kernel JUNOS (?<version>[^, ]+)[, ]/', $device->sysDescr, $parsed);
        preg_match('/^JUNOS.*\[([^\]]+)]/', $response->value('HOST-RESOURCES-MIB::hrSWInstalledName.2'), $parsedVersion);
        // deal with JSUs - checked with EVO only
        if (preg_match('/^junos-evo.*?(\d+\.\d+.*)$/', $response->value('HOST-RESOURCES-MIB::hrSWInstalledName.1'), $evoVersion)) {
            $parsedVersion = $evoVersion;
        }

        $boxDescr = $response->value('JUNIPER-MIB::jnxBoxDescr.0') ?: null;
        $vcVersion = $response->value('JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisMemberSWVersion.0') ?: null;
        $isVirtualChassis = $vcVersion !== null || str_contains(strtolower((string) $boxDescr), 'virtual chassis');
        // Standalone switches may report one master member, so one row does not establish a Virtual Chassis.
        $members = $isVirtualChassis ? array_filter(
            SnmpQuery::enumStrings()->walk('JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisMemberTable')->table(1),
            fn (array $member): bool => isset($member['JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisMemberRole'])
        ) : [];

        $device->hardware = $this->parseHardware($boxDescr, $parsed['hardware'] ?? null, $members);
        $device->features = $this->parseVirtualChassis($boxDescr, $members)
            ?? $this->parseChassisCluster($boxDescr, $device->sysDescr);
        $device->serial = $response->value('JUNIPER-MIB::jnxBoxSerialNo.0') ?: null;
        $device->version = $vcVersion ?? $parsedVersion[1] ?? $parsed['version'] ?? null;
    }

    /**
     * The model, preferring the most specific source available. jnxBoxDescr is a free text
     * description of the chassis, so on a Virtual Chassis it describes the stack, not a model.
     *
     * @param  array<int|string, array<string, string>>  $members
     */
    private function parseHardware(?string $boxDescr, ?string $sysDescrHardware, array $members): ?string
    {
        // Juniper brackets the model when the chassis part number differs, JNP10003 [MX10003]
        foreach ([$boxDescr, $this->getDevice()->sysDescr] as $descr) {
            if ($descr !== null && preg_match('/\[([^\]]+)]/', $descr, $matches)) {
                return $matches[1];
            }
        }

        if ($sysDescrHardware !== null) {
            return strtoupper($sysDescrHardware);
        }

        foreach ($members as $member) {
            if (($member['JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisMemberRole'] ?? null) == 'master' && ! empty($member['JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisMemberModel'])) {
                return strtoupper($member['JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisMemberModel']);
            }
        }

        // jnxBoxDescr comes from the chassis, so trust it over an operator configured sysDescr
        // e.g. Juniper SRX240H Internet Router, node0 Juniper SRX5800 services gateway
        if (preg_match('/^(?:node\d+\s+)?Juniper ([A-Za-z]+\d\S*)/i', (string) $boxDescr, $matches)) {
            return strtoupper($matches[1]);
        }

        // a sysDescr set to something other than the JUNOS string may still lead with the model
        if (preg_match('/^Juniper ([A-Za-z]+\d\S*)/', (string) $this->getDevice()->sysDescr, $matches)) {
            return strtoupper($matches[1]);
        }

        return $boxDescr;
    }

    /**
     * @param  array<int|string, array<string, string>>  $members
     */
    private function parseVirtualChassis(?string $boxDescr, array $members): ?string
    {
        if (count($members) > 1) {
            return 'Virtual Chassis of ' . count($members) . ' members';
        }

        if (str_contains(strtolower((string) $boxDescr), 'virtual chassis')) {
            return 'Virtual Chassis';
        }

        return null;
    }

    private function parseChassisCluster(?string $boxDescr, ?string $sysDescr): ?string
    {
        // sysDescr may be operator configured, so also check jnxBoxDescr for the model
        if (! preg_match('/\bsrx\d/i', $sysDescr . ' ' . $boxDescr)) {
            return null;
        }

        $nodeNames = SnmpQuery::walk('JUNIPER-SRX5000-SPU-MONITORING-MIB::jnxJsSPUMonitoringNodeDescr')->values();
        $nodes = array_unique(array_map(strtolower(...), array_filter($nodeNames, fn ($name): int|false => preg_match('/^node\d+$/i', $name))));

        if (count($nodes) > 1) {
            return 'Chassis Cluster (' . count($nodes) . ' nodes)';
        }

        return preg_match('/^node[01]\b/i', (string) $boxDescr) ? 'Chassis Cluster' : null;
    }

    public function pollOS(DataStorageInterface $datastore): void
    {
        $data = snmp_get_multi($this->getDeviceArray(), 'jnxJsSPUMonitoringCurrentFlowSession.0', '-OUQs', 'JUNIPER-SRX5000-SPU-MONITORING-MIB');

        if (is_numeric($data[0]['jnxJsSPUMonitoringCurrentFlowSession'] ?? null)) {
            $datastore->put($this->getDeviceArray(), 'junos_jsrx_spu_sessions', [
                'rrd_def' => RrdDefinition::make()->addDataset('spu_flow_sessions', 'GAUGE', 0),
            ], [
                'spu_flow_sessions' => $data[0]['jnxJsSPUMonitoringCurrentFlowSession'],
            ]);

            $this->enableGraph('junos_jsrx_spu_sessions');
        }

        $this->pollDhcp($datastore);
    }

    private function pollDhcp(DataStorageInterface $datastore): void
    {
        $activity = SnmpQuery::get(array_merge(...array_values(self::DHCP_ACTIVITY_OIDS)));
        $enabledGraphs = $this->getDevice()->graphs->pluck('graph');

        foreach (self::DHCP_ACTIVITY_OIDS as $graph => $activityOids) {
            $received = array_filter(array_map(fn (string $oid): string => $activity->value($oid), $activityOids), is_numeric(...));

            if ($received === []) {
                // keep an existing graph when the device did not answer
                if ($activity->hasConnectionError() && $enabledGraphs->contains($graph)) {
                    $this->enableGraph($graph);
                }

                continue;
            }

            // keep an existing graph when the counters were cleared, so an outage is recorded
            if (array_sum($received) == 0 && ! $enabledGraphs->contains($graph)) {
                continue;
            }

            $response = SnmpQuery::get(array_values(self::DHCP_MESSAGE_OIDS[$graph]));
            $rrdDefinition = RrdDefinition::make();
            $fields = [];
            foreach (self::DHCP_MESSAGE_OIDS[$graph] as $message => $oid) {
                $count = $response->value($oid);
                $rrdDefinition->addDataset($message, 'DERIVE', 0);
                $fields[$message] = is_numeric($count) ? $count : null;
            }

            $datastore->put($this->getDeviceArray(), $graph, ['rrd_def' => $rrdDefinition], $fields);
            $this->enableGraph($graph);
        }
    }

    public function discoverSlas(): Collection
    {
        $slas = new Collection();
        $sla_table = snmpwalk_group($this->getDeviceArray(), 'pingCtlTable', 'DISMAN-PING-MIB', 2, snmpFlags: '-OQUstX');

        if (! empty($sla_table)) {
            $sla_table = snmpwalk_group($this->getDeviceArray(), 'jnxPingResultsRttUs', 'JUNIPER-PING-MIB', 2, $sla_table, snmpFlags: '-OQUstX');
        }

        foreach ($sla_table as $sla_key => $sla_config) {
            foreach ($sla_config as $test_key => $test_config) {
                $slas->push(new Sla([
                    'sla_nr' => hexdec(hash('crc32', $sla_key . $test_key)), // indexed by owner+test, convert to int
                    'owner' => $sla_key,
                    'tag' => $test_key,
                    'rtt_type' => $this->retrieveJuniperType($test_config['pingCtlType']),
                    'rtt' => isset($test_config['jnxPingResultsRttUs']) ? $test_config['jnxPingResultsRttUs'] / 1000 : null,
                    'status' => ($test_config['pingCtlAdminStatus'] == 'enabled') ? 1 : 0,
                    'opstatus' => ($test_config['pingCtlRowStatus'] == 'active') ? 0 : 2,
                ]));
            }
        }

        return $slas;
    }

    public function discoverEntityPhysical(): Collection
    {
        $entPhysical = $this->discoverBaseEntityPhysical();
        if ($entPhysical->isNotEmpty()) {
            return $this->fixOpticParents($entPhysical);
        }

        $chassisName = null;
        $boxSerial = $this->getDevice()->serial;

        $containers = SnmpQuery::hideMib()
            ->mibs(['JUNIPER-CHASSIS-DEFINES-MIB'])
            ->walk('JUNIPER-MIB::jnxContainersTable')
            ->mapTable(function ($entry, $index) use (&$chassisName, $boxSerial): EntPhysical {
                $modelName = $this->parseType($entry['jnxContainersType'] ?? null, $chassisName);
                $chassisName ??= $modelName;
                $descr = $entry['jnxContainersDescr'] ?? null;
                $within = $entry['jnxContainersWithin'] ?? 0;

                return new EntPhysical([
                    'entPhysicalIndex' => $index,
                    'entPhysicalClass' => $within == '0' ? 'chassis' : 'container',
                    'entPhysicalDescr' => $descr,
                    'entPhysicalModelName' => $modelName,
                    'entPhysicalContainedIn' => $within,
                    'entPhysicalSerialNum' => $within == '0' ? $boxSerial : null,
                    'entPhysicalMfgName' => 'Juniper',
                ]);
            });

        if ($containers->isEmpty()) {
            return $containers;
        }

        return $containers->merge(SnmpQuery::hideMib()->enumStrings()
            ->mibs(['JUNIPER-CHASSIS-DEFINES-MIB'])
            ->walk('JUNIPER-MIB::jnxContentsTable')
            // Juniper's MIB doesn't have the same objects as the Entity MIB, so some values are made up here.
            ->mapTable(fn ($entry, $container, $indexL1, $indexL2, $indexL3): EntPhysical => new EntPhysical([
                'entPhysicalIndex' => $container + $indexL1 * 1000000 + $indexL2 * 10000 + $indexL3 * 100,
                'entPhysicalDescr' => $entry['jnxContentsDescr'] ?? null,
                'entPhysicalContainedIn' => $container,
                'entPhysicalClass' => $this->parseClass($entry['jnxContentsType'] ?? null),
                'entPhysicalName' => $entry['jnxOperatingDescr'] ?? null,
                'entPhysicalSerialNum' => $entry['jnxContentsSerialNo'] ?? null,
                'entPhysicalModelName' => $entry['jnxContentsPartNo'] ?? null,
                'entPhysicalMfgName' => 'Juniper',
                'entPhysicalVendorType' => $this->parseType($entry['jnxContentsType'] ?? null, $chassisName),
                'entPhysicalParentRelPos' => -1,
                'entPhysicalHardwareRev' => $entry['jnxContentsRevision'] ?? null,
                'entPhysicalIsFRU' => isset($entry['jnxContentsSerialNo']) ? ($entry['jnxContentsSerialNo'] == 'BUILTIN' ? 'false' : 'true') : null,
            ])))->filter();
    }

    /**
     * The MX480 reports the optics of FPC 1 and up below a missing PIC or the PIC of another FPC.
     * Move them to the PIC with the FPC and PIC number of the optic in its description.
     *
     * @param  Collection<int, EntPhysical>  $entPhysical
     * @return Collection<int, EntPhysical>
     */
    private function fixOpticParents(Collection $entPhysical): Collection
    {
        $fpcs = $entPhysical->where('entPhysicalClass', 'container')->pluck('entPhysicalDescr', 'entPhysicalIndex');
        $pics = [];

        foreach ($entPhysical->where('entPhysicalClass', 'module') as $module) {
            if (preg_match('#^PIC: .* @ ((\d+)/\d+)/\*$#', (string) $module->entPhysicalDescr, $matches)
                && str_ends_with((string) $fpcs->get($module->entPhysicalContainedIn), " @ $matches[2]/*/*")) {
                $pics[$module->entPhysicalIndex] = $matches[1];
            }
        }

        foreach ($entPhysical->where('entPhysicalClass', 'port') as $optic) {
            if (preg_match('# @ (\d+/\d+)/\d+$#', (string) $optic->entPhysicalDescr, $matches)
                && ($pics[$optic->entPhysicalContainedIn] ?? null) !== $matches[1]) {
                $optic->entPhysicalContainedIn = array_search($matches[1], $pics, true) ?: $optic->entPhysicalContainedIn;
            }
        }

        return $entPhysical;
    }

    public function pollSlas($slas): void
    {
        $device = $this->getDeviceArray();

        // Go get some data from the device.
        $data = snmpwalk_group($device, 'pingCtlRowStatus', 'DISMAN-PING-MIB', 2);
        $data = snmpwalk_group($device, 'jnxPingLastTestResultTable', 'JUNIPER-PING-MIB', 2, $data);
        $data = snmpwalk_group($device, 'jnxPingResultsTable', 'JUNIPER-PING-MIB', 2, $data);

        // Get the needed information
        foreach ($slas as $sla) {
            $sla_nr = $sla->sla_nr;
            $rtt_type = $sla->rtt_type;
            $owner = $sla->owner;
            $test = $sla->tag;

            // Lets process each SLA

            // Use DISMAN-PING Status codes. 0=Good 2=Critical
            $sla->opstatus = $data[$owner][$test]['pingCtlRowStatus'] == '1' ? 0 : 2;

            $sla->rtt = ($data[$owner][$test]['jnxPingResultsAvgRttUs'] ?? 0) / 1000;
            $time = Carbon::parse($data[$owner][$test]['jnxPingResultsTime'] ?? null)->toDateTimeString();
            Log::info('SLA : ' . $rtt_type . ' ' . $owner . ' ' . $test . '... ' . $sla->rtt . 'ms at ' . $time);

            $collected = ['rtt' => $sla->rtt];

            // RTT spread (min/max/stddev) and packet loss are reported by every
            // probe type that returns results (icmp, udp, tcp, http, twamp), so
            // collect them generically rather than per type. Stored in sla-<nr>-<type>.
            // Absent OIDs are stored as null (RRD unknown) rather than 0.
            $result = $data[$owner][$test] ?? [];
            ['spread' => $spread, 'jitter' => $jitter] = self::rpmMetrics($result);
            $rrd_def = RrdDefinition::make()
                ->addDataset('MinRttUs', 'GAUGE', 0, 300000)
                ->addDataset('MaxRttUs', 'GAUGE', 0, 300000)
                ->addDataset('StdDevRttUs', 'GAUGE', 0, 300000)
                ->addDataset('ProbeResponses', 'GAUGE', 0, 300000)
                ->addDataset('ProbeLoss', 'GAUGE', 0, 300000);
            $tags = ['rrd_name' => ['sla', $sla_nr, $rtt_type], 'rrd_def' => $rrd_def, 'sla_nr' => $sla_nr, 'rtt_type' => $rtt_type];
            app('Datastore')->put($device, 'sla', $tags, $spread);
            $collected = array_merge($collected, $spread);

            // Round-trip jitter goes in its own RRD: RRDtool cannot add datasets
            // to the pre-existing sla-<nr>-<type> file when upgrading existing installs.
            // JitterRtt is the running value of the current test (jnxPingResultsTable);
            // the MIB only exposes peak-to-peak jitter for the last completed test
            // (jnxPingLastTestResultTable), the same split as the loss counters above.
            $rrd_def = RrdDefinition::make()
                ->addDataset('JitterRtt', 'GAUGE', 0, 300000)
                ->addDataset('PeakToPeakJitterRtt', 'GAUGE', 0, 300000);
            $tags = ['rrd_name' => ['sla', $sla_nr, 'jitter'], 'rrd_def' => $rrd_def, 'sla_nr' => $sla_nr, 'rtt_type' => $rtt_type];
            app('Datastore')->put($device, 'sla', $tags, $jitter);
            $collected = array_merge($collected, $jitter);

            d_echo('The following datasources were collected for #' . $sla->sla_nr . ":\n");
            d_echo($collected);
        }
    }

    /**
     * Derive the RPM values to store from one probe's merged SNMP result.
     * Absent OIDs give null (RRD unknown); times are converted from us to ms.
     *
     * @param  array<string, mixed>  $result
     * @return array{spread: array<string, int|float|string|null>, jitter: array<string, int|float|null>}
     */
    public static function rpmMetrics(array $result): array
    {
        $us = fn (string $oid): int|float|null => isset($result[$oid]) ? $result[$oid] / 1000 : null;
        $sent = $result['jnxPingLastTestResultSentProbes'] ?? null;
        $responses = $result['jnxPingLastTestResultProbeResponses'] ?? null;

        $spread = [
            'MinRttUs' => $us('jnxPingResultsMinRttUs'),
            'MaxRttUs' => $us('jnxPingResultsMaxRttUs'),
            'StdDevRttUs' => $us('jnxPingResultsStdDevRttUs'),
            'ProbeResponses' => $responses,
            'ProbeLoss' => $sent !== null && $responses !== null ? (int) $sent - (int) $responses : null,
        ];
        $jitter = [
            'JitterRtt' => $us('jnxPingResultsJitterRttUs'),
            'PeakToPeakJitterRtt' => $us('jnxPingLastTestResultPeakToPeakJitterRttUs'),
        ];

        // Junos reports the timing values as 0 instead of leaving them out when
        // the last test sent probes but received no response. Store them as
        // unknown so the graphs show a gap instead of a flat 0 ms line.
        if ($sent !== null && $responses !== null && (int) $sent > 0 && (int) $responses === 0) {
            foreach (['MinRttUs', 'MaxRttUs', 'StdDevRttUs'] as $key) {
                $spread[$key] = null;
            }
            $jitter = array_fill_keys(array_keys($jitter), null);
        }

        return ['spread' => $spread, 'jitter' => $jitter];
    }

    /**
     * Retrieve specific Juniper PingCtlType
     */
    private function retrieveJuniperType($rtt_type): string|array
    {
        return match ($rtt_type) {
            'enterprises.2636.3.7.2.1' => 'IcmpTimeStamp',
            'enterprises.2636.3.7.2.2' => 'HttpGet',
            'enterprises.2636.3.7.2.3' => 'HttpGetMetadata',
            'enterprises.2636.3.7.2.4' => 'DnsQuery',
            'enterprises.2636.3.7.2.5' => 'NtpQuery',
            'enterprises.2636.3.7.2.6' => 'UdpTimestamp',
            // DISMAN tcp-ping: 'TcpConnectionAttempt' would overflow the 16-char rtt_type column
            'pingTcpConnectionAttempt' => 'TcpConnect',
            'zeroDotZero' => 'twamp',
            default => str_replace('ping', '', $rtt_type),
        };
    }

    /**
     * Parse type into a nicer name
     * jnxChassisEX4300.0 > EX4300
     * jnxEX4300SlotPower.0 > Slot Power
     * jnxEX4300MPSlotFan.0 > MP Slot Fan
     * jnxEX4300MPSlotFPC.0 > MP Slot FPC
     * jnxEX4300MediaCardSpacePIC.0 > Media Card Space PIC
     * jnxEX4300MPRE0.0 > MPRE0
     */
    public function parseType(?string $type, ?string $chassisName): ?string
    {
        if ($type === null) {
            return $type;
        }

        if (preg_match('/jnxChassis([^.]+).*/', $type, $matches)) {
            return $matches[1];
        }

        // $chassisName is known
        $name = preg_replace("/jnx($chassisName)?([^.]+).*/", '$2', $type);
        $words = preg_split('/(^[^A-Z]+|[A-Z][^A-Z0-9]+)/', (string) $name, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE);

        return implode(' ', $words);
    }

    public function parseClass($type): ?string
    {
        return match ($type) {
            'jnxFan' => 'fan',
            'jnxPower' => 'powerSupply',

            default => null,
        };
    }

    public function discoverTransceivers(): Collection
    {
        $entPhysical = SnmpQuery::walk('ENTITY-MIB::entityPhysical')->table(1);

        $jnxDomCurrentTable = SnmpQuery::walk('JUNIPER-DOM-MIB::jnxDomCurrentTable')->mapTable(function ($data, $ifIndex) use ($entPhysical): ?Transceiver {
            $ent = $this->findTransceiverEntityByPortName($entPhysical, PortCache::getNameFromIfIndex($ifIndex, $this->getDevice()));
            if ($ent === []) {
                return null; // no module
            }

            return new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                'index' => $ifIndex,
                'type' => $ent['ENTITY-MIB::entPhysicalName'] ?? null,
                'vendor' => $ent['ENTITY-MIB::entPhysicalMfgName'] ?? null,
                'model' => $ent['ENTITY-MIB::entPhysicalModelName'] ?? null,
                'revision' => $ent['ENTITY-MIB::entPhysicalHardwareRev'] ?? null,
                'serial' => $ent['ENTITY-MIB::entPhysicalSerialNum'] ?? null,
                'channels' => $data['JUNIPER-DOM-MIB::jnxDomCurrentModuleLaneCount'] ?? 0,
                'entity_physical_index' => $ifIndex,
            ]);
        })->filter();

        if ($jnxDomCurrentTable->isNotEmpty()) {
            return $jnxDomCurrentTable;
        }

        // could use improvement by mapping JUNIPER-IFOPTICS-MIB::jnxOpticsConfigTable for a tiny bit more info
        return SnmpQuery::walk('JUNIPER-IFOPTICS-MIB::jnxOpticsPMCurrentTable')
            ->mapTable(fn ($data, $ifIndex): Transceiver => new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex),
                'index' => $ifIndex,
                'entity_physical_index' => $ifIndex,
            ]));
    }

    private function findTransceiverEntityByPortName(array $entPhysical, ?string $ifName): array
    {
        if (! $ifName) {
            return [];
        }

        // Regex to capture three digit-groups (FPC/PIC/Port) from the ifName
        // e.g., et-0/0/0, et-0/0/0:2.0, et-1/2/3:100
        if (! preg_match('#-(\d+)/(\d+)/(\d+)#', $ifName, $matches)) {
            // No match; bail out.
            return [];
        }

        // [0] is the full match, [1..3] are captures
        [, $fpc, $pic, $port] = $matches;

        // EVO result from QFX5130     - ENTITY-MIB::entPhysicalDescr[75] = QSFP56-DD-400GBASE-DR4 @ /Chassis[0]/Fpc[0]/Pic[0]/Port[0]
        // non-EVO result from QFX5120 - ENTITY-MIB::entPhysicalDescr[287] = QSFP28-100G-AOC-3M @ 0/0/1
        $expectedSuffixes = [
            // Short form, e.g. " @ 0/0/1"
            ' @ ' . $fpc . '/' . $pic . '/' . $port,

            // Chassis form, e.g. " @ /Chassis[0]/Fpc[0]/Pic[0]/Port[0]"
            ' @ /Chassis[0]/Fpc[' . $fpc . ']/Pic[' . $pic . ']/Port[' . $port . ']',
        ];

        // Check if any entity description ends with one of the expected suffixes
        foreach ($entPhysical as $entity) {
            if (! isset($entity['ENTITY-MIB::entPhysicalDescr'])) {
                continue;
            }

            $descr = $entity['ENTITY-MIB::entPhysicalDescr'];

            foreach ($expectedSuffixes as $suffix) {
                if (str_ends_with($descr, $suffix)) {
                    return $entity; // Found a match
                }
            }
        }

        // Nothing matched
        return [];
    }

    public function discoverVlans(): Collection
    {
        if (($QBridgeMibVlans = parent::discoverVlans())->isNotEmpty()) {
            return $QBridgeMibVlans;
        }

        $vlans = SnmpQuery::enumStrings()->walk('JUNIPER-VLAN-MIB::jnxExVlanTable')->mapTable(fn ($data, $vlanId): Vlan => new Vlan([
            'vlan_vlan' => $data['JUNIPER-VLAN-MIB::jnxExVlanTag'],
            'vlan_domain' => $data['JUNIPER-VLAN-MIB::jnxExVlanPortGroupInstance'],
            'vlan_type' => $data['JUNIPER-VLAN-MIB::jnxExVlanType'],
            'vlan_name' => $data['JUNIPER-VLAN-MIB::jnxExVlanName'],
        ]));

        if ($vlans->isNotEmpty()) {
            return $vlans;
        }

        return SnmpQuery::enumStrings()->walk('JUNIPER-L2ALD-MIB::jnxL2aldVlanTable')
            ->mapTable(fn ($data): Vlan => new Vlan([
                'vlan_vlan' => $data['JUNIPER-L2ALD-MIB::jnxL2aldVlanTag'] ?? 0,
                'vlan_domain' => 1,
                'vlan_type' => $data['JUNIPER-L2ALD-MIB::jnxL2aldVlanType'] ?? '',
                'vlan_name' => $data['JUNIPER-L2ALD-MIB::jnxL2aldVlanName'] ?? '',
            ]));
    }

    /**
     * Junos usually does not implement dot1qVlanFdbId, the VLAN tags are in JUNIPER-L2ALD-MIB (ELS) or JUNIPER-VLAN-MIB
     */
    protected function fdbIdToVlan(): array
    {
        $vlans = SnmpQuery::walk([
            'JUNIPER-L2ALD-MIB::jnxL2aldVlanTag',
            'JUNIPER-L2ALD-MIB::jnxL2aldVlanFdbId',
        ])->throwIfConnectionError()->table(1);

        if (empty($vlans)) {
            return SnmpQuery::walk('JUNIPER-VLAN-MIB::jnxExVlanTag')->throwIfConnectionError()->pluck() ?: parent::fdbIdToVlan();
        }

        $fdbIdToVlan = [];
        foreach ($vlans as $vlanId => $vlan) {
            // older releases do not have jnxL2aldVlanFdbId
            $fdbId = $vlan['JUNIPER-L2ALD-MIB::jnxL2aldVlanFdbId'] ?? $vlanId << 16;
            $fdbIdToVlan[$fdbId] = $vlan['JUNIPER-L2ALD-MIB::jnxL2aldVlanTag'] ?? 0;
        }

        return $fdbIdToVlan;
    }

    public function discoverVlanPorts(Collection $vlans): Collection
    {
        if (($QBridgeMibPorts = parent::discoverVlanPorts($vlans))->isNotEmpty()) {
            return $QBridgeMibPorts;
        }

        // JUNIPER-VLAN-MIB
        $legacyPortData = SnmpQuery::walk('JUNIPER-VLAN-MIB::jnxExVlanPortGroupTable')->table(2);
        $legacyPorts = new Collection;

        if (! empty($legacyPortData)) {
            $legacyVlanByGroup = $vlans->groupBy('vlan_domain');
            foreach ($legacyPortData as $jnxExVlanPortGroupIndex => $groupData) {
                foreach ($groupData as $jnxExVlanPort => $portData) {
                    // 1. autoActive or 3. allowedActive only
                    if (! in_array($portData['JUNIPER-VLAN-MIB::jnxExVlanPortStatus'] ?? '', ['1', '3'])) {
                        continue;
                    }

                    foreach ($legacyVlanByGroup->get($jnxExVlanPortGroupIndex, []) as $vlan) {
                        $legacyPorts->push(new PortVlan([
                            'vlan' => $vlan->vlan_vlan,
                            'baseport' => $this->bridgePortFromIfIndex($jnxExVlanPort),
                            'untagged' => isset($portData['JUNIPER-VLAN-MIB::jnxExVlanPortTagness']) && $portData['JUNIPER-VLAN-MIB::jnxExVlanPortTagness'] == '2' ? 1 : 0,
                            'port_id' => PortCache::getIdFromIfIndex($jnxExVlanPort, $this->getDeviceId()) ?? 0,
                        ]));
                    }
                }
            }
        }

        return $legacyPorts;  // if no legacy data, use Q-BRIDGE-MIB
    }

    /**
     * Sessions are indexed by instance, local and remote address, and read in each VRF context.
     * BGP4-MIB is read when the table has no sessions.
     *
     * @return Collection<int, BgpPeer>
     */
    public function discoverBgpPeers(): Collection
    {
        $peers = new Collection;

        foreach ($this->getDevice()->getVrfContexts() as $context) {
            $vrfId = $this->getDevice()->vrfIdForContext($context);
            $found = collect($this->walkBgpTable($context, 'BGP4-V2-MIB-JUNIPER', [
                'bgpPeerRemoteAs' => 'jnxBgpM2PeerRemoteAs',
                'bgpPeerState' => 'jnxBgpM2PeerState',
                'bgpPeerAdminStatus' => 'jnxBgpM2PeerStatus',
                'bgpLocalAddr' => 'jnxBgpM2PeerLocalAddr',
                'bgpPeerLastError' => 'jnxBgpM2PeerLastErrorReceived',
                'bgpPeerLastErrorText' => 'jnxBgpM2PeerLastErrorReceivedText',
                'bgpPeerFsmEstablishedTime' => 'jnxBgpM2PeerFsmEstablishedTime',
                'bgpPeerInUpdateElapsedTime' => 'jnxBgpM2PeerInUpdatesElapsedTime',
                'bgpPeerInUpdates' => 'jnxBgpM2PeerInUpdates',
                'bgpPeerOutUpdates' => 'jnxBgpM2PeerOutUpdates',
                'bgpPeerInTotalMessages' => 'jnxBgpM2PeerInTotalMessages',
                'bgpPeerOutTotalMessages' => 'jnxBgpM2PeerOutTotalMessages',
            ]))->map(function (array $row, int|string $index) use ($context, $vrfId): ?BgpPeer {
                $address = $this->jnxBgpM2RemoteAddress((string) $index, $zone);

                return $this->makeBgpPeer($address, $zone, $context, $vrfId, $row);
            })->filter();

            $peers = $peers->merge($found->isNotEmpty() ? $found : $this->discoverBgp4MibPeers($context));
        }

        return $peers->values();
    }

    public function discoverBgpLocalAs(): ?int
    {
        return $this->bgpLocalAsFallback(parent::discoverBgpLocalAs(), 'BGP4-V2-MIB-JUNIPER::jnxBgpM2PeerLocalAs');
    }

    /**
     * Prefix counts are indexed by the peer index of the session
     *
     * @return Collection<int, BgpPeerCbgp>
     */
    public function discoverBgpAddressFamilies(Collection $peers): Collection
    {
        $families = new Collection;

        foreach ($peers->pluck('context_name')->unique() as $context) {
            $addresses = [];
            foreach ($this->walkBgpTable($context, 'BGP4-V2-MIB-JUNIPER', ['peer_index' => 'jnxBgpM2PeerIndex']) as $index => $row) {
                $zone = null;
                $addresses[$row['peer_index']] = [$this->jnxBgpM2RemoteAddress((string) $index, $zone), $zone];
            }

            $rows = $this->walkBgpTable($context, 'BGP4-V2-MIB-JUNIPER', [
                'AcceptedPrefixes' => 'jnxBgpM2PrefixInPrefixesAccepted',
                'DeniedPrefixes' => 'jnxBgpM2PrefixInPrefixesRejected',
                'AdvertisedPrefixes' => 'jnxBgpM2PrefixOutPrefixes',
            ]);

            foreach ($rows as $index => $counters) {
                [$peerIndex, $afi, $safi] = explode('.', (string) $index) + [null, null, null];
                if (isset($addresses[$peerIndex], $afi, $safi)) {
                    $families->push($this->makeBgpAddressFamily($addresses[$peerIndex][0], $addresses[$peerIndex][1], $context, $afi, $safi, $counters));
                }
            }
        }

        return $families->filter()->values();
    }

    /**
     * The session index is the instance, then the local and remote address, which are the same family
     */
    private function jnxBgpM2RemoteAddress(string $index, ?int &$zone): ?IP
    {
        $parts = explode('.', $index);
        array_shift($parts); // instance
        Bgp::shiftInetAddress($parts, intdiv(count($parts), 2)); // local address

        return Bgp::shiftInetAddress($parts, 0, $zone);
    }

    protected function discoverPortData(): array
    {
        return $this->addVirtualChassisPorts(parent::discoverPortData());
    }

    protected function pollPortData(Collection $ports): array
    {
        $rows = parent::pollPortData($ports);

        return $ports->contains('ifType', 'vcp') ? $this->addVirtualChassisPorts($rows) : $rows;
    }

    /**
     * @author     Ruslan Magomedov <rmagomedov.iam@yahoo.com>
     * @copyright  2019 Ruslan Magomedov
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function addVirtualChassisPorts(array $rows): array
    {
        $chassis = SnmpQuery::enumStrings()->walk('JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortTable')->throwIfFailed()->valuesByIndex();
        foreach ($chassis as $key => $values) {
            $key = str_replace('"', '', $key);
            if (preg_match('#^(\d{1,2})\.vcp-255/(\d)/(\d{1,2})$#', $key, $match)) {
                $rows[(int) sprintf('100%02d%d%02d', $match[1], $match[2], $match[3])] = ['ifName' => "fpc$key", 'ifDescr' => "fpc$key", 'ifType' => 'vcp']
                    + IfMibParser::map($values, [
                        'ifHCInOctets' => 'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortInOctets',
                        'ifHCOutOctets' => 'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortOutOctets',
                        'ifHCInUcastPkts' => 'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortInPkts',
                        'ifHCOutUcastPkts' => 'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortOutPkts',
                        'ifInMulticastPkts' => 'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortInMcasts',
                        'ifOutMulticastPkts' => 'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortOutMcasts',
                        'ifInErrors' => 'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortInCRCAlignErrors',
                        'ifAdminStatus' => 'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortAdminStatus',
                        'ifOperStatus' => 'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortOperStatus',
                    ]);
            }
        }

        return $rows;
    }

    /**
     * @return Collection<int, VpnTunnel>
     */
    public function discoverVpnTunnels(): Collection
    {
        $known = $this->getDevice()->vpnTunnels()->withTrashed()->pluck('tunnel_index', 'tunnel_index');

        // tunnels that were never up have placeholder rows without a security association
        return collect($this->ipsecTunnels(['jnxIpSecTunMonLocalGwAddr']))
            ->filter(fn (array $rows, string $index): bool => $known->has($index) || $this->ipsecTunnelStatus($rows) === VpnTunnelStatus::Active)
            ->map(fn (array $rows, string $index): VpnTunnel => new VpnTunnel([
                'tunnel_index' => $index,
                'tunnel_name' => implode(' / ', array_filter([$rows[0]['jnxIpSecTunMonVpnName'] ?? '', $rows[0]['jnxIpSecTunMonTsName'] ?? ''])) ?: null,
                'tunnel_status' => $this->ipsecTunnelStatus($rows),
                'local_addr' => IP::fromHexString($rows[0]['jnxIpSecTunMonLocalGwAddr'] ?? '', true)?->compressed(),
                'peer_addr' => $rows[0]['peer'],
            ]))->values();
    }

    /**
     * @param  Collection<string, VpnTunnel>  $tunnels
     * @param  MetricCollector<VpnTunnel>  $metrics
     * @return Collection<string, VpnTunnelStatus>
     */
    public function pollVpnTunnels(Collection $tunnels, MetricCollector $metrics): Collection
    {
        $polled = collect($this->ipsecTunnels([
            'jnxIpSecTunMonOutEncryptedBytes',
            'jnxIpSecTunMonOutEncryptedPkts',
            'jnxIpSecTunMonInDecryptedBytes',
            'jnxIpSecTunMonInDecryptedPkts',
        ]));

        foreach ($polled->intersectByKeys($tunnels) as $index => $rows) {
            $metrics->record($tunnels[$index], 'vpn_tunnel', [
                'TunInOctets' => (int) array_sum(array_column($rows, 'jnxIpSecTunMonInDecryptedBytes')),
                'TunOutOctets' => (int) array_sum(array_column($rows, 'jnxIpSecTunMonOutEncryptedBytes')),
                'TunInPkts' => (int) array_sum(array_column($rows, 'jnxIpSecTunMonInDecryptedPkts')),
                'TunOutPkts' => (int) array_sum(array_column($rows, 'jnxIpSecTunMonOutEncryptedPkts')),
            ]);
        }

        return $polled->map($this->ipsecTunnelStatus(...));
    }

    /**
     * Phase 2 tunnels by peer, vpn and traffic selector. The device numbers them again when they are recreated.
     *
     * @param  string[]  $columns
     * @return array<string, non-empty-list<array{peer: string|null, up: bool, ...<string, string>}>>
     */
    private function ipsecTunnels(array $columns): array
    {
        $rows = SnmpQuery::hideMib()->numericIndex()->walk(array_map(fn (string $column): string => "JUNIPER-IPSEC-FLOW-MON-MIB::$column", [
            'jnxIpSecTunMonVpnName',
            'jnxIpSecTunMonTsName',
            ...$columns,
        ]))->throwIfConnectionError()->valuesByIndex();

        if (empty($rows)) {
            return [];
        }

        // the index is the tunnel index followed by the security association, state 0 is unknown
        $states = SnmpQuery::hideMib()->numericIndex()->walk('JUNIPER-IPSEC-FLOW-MON-MIB::jnxIpSecSaMonState')->throwIfConnectionError()->pluck('jnxIpSecSaMonState');
        $up = collect($states)->filter()->mapWithKeys(fn (string $state, string $index): array => [Str::beforeLast($index, '.') => true]);

        $tunnels = [];
        foreach ($rows as $index => $row) {
            $indexParts = explode('.', (string) $index);
            $peer = Bgp::shiftInetAddress($indexParts, 1)?->compressed();
            $key = implode('.', array_filter([$peer, $row['jnxIpSecTunMonVpnName'] ?? '', $row['jnxIpSecTunMonTsName'] ?? '']));
            $tunnels[$key][] = ['peer' => $peer, 'up' => $up->has($index)] + $row;
        }

        return $tunnels;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function ipsecTunnelStatus(array $rows): VpnTunnelStatus
    {
        return in_array(true, array_column($rows, 'up'), true) ? VpnTunnelStatus::Active : VpnTunnelStatus::Down;
    }
}
