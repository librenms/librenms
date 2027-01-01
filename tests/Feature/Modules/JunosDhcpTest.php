<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\Formula;
use App\Data\Graphing\GraphParameters;
use App\Facades\DeviceCache;
use App\Graphs\Device\JunosDhcpGraph;
use App\Graphs\GraphFactory;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\OS;
use LibreNMS\OS\Junos;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Tests\Mocks\SnmprecSnmpBackend;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class JunosDhcpTest extends DBTestCase
{
    use DatabaseTransactions;

    /** Counters of an MX960 running Junos 22.4R3, a DHCP server that also drops relay packets */
    private const array MX960 = [
        'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerBootRequestReceived.0' => '8038',
        'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpDeclineReceived.0' => '0',
        'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpDiscoverReceived.0' => '289',
        'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpInformReceived.0' => '0',
        'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpReleaseReceived.0' => '74',
        'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpRequestReceived.0' => '7675',
        'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpOfferSent.0' => '211',
        'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpAckSent.0' => '7493',
        'JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpNakSent.0' => '119',
        'JUNIPER-JDHCP-MIB::jnxJdhcpRelayTotalDropped.0' => '38979',
        'JUNIPER-JDHCP-MIB::jnxJdhcpRelayBootRequestReceived.0' => '0',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerDeclineReceived.0' => '0',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerSolicitReceived.0' => '350',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerInformationRequestReceived.0' => '0',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerReleaseReceived.0' => '0',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerRequestReceived.0' => '126',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerConfirmReceived.0' => '14',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerRenewReceived.0' => '6234',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerRebindReceived.0' => '67',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerAdvertiseSent.0' => '142',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerReplySent.0' => '6374',
        'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerReconfigureSent.0' => '0',
    ];

    public function testStoresMessagesOfTheServicesInUse(): void
    {
        $os = $this->os();

        $stored = $this->poll($os, self::MX960);

        $this->assertEquals([
            'junos_dhcpv4_server' => [
                'discover' => 289, 'request' => 7675, 'inform' => 0, 'decline' => 0, 'release' => 74,
                'offer' => 211, 'ack' => 7493, 'nak' => 119,
            ],
            'junos_dhcpv6_server' => [
                'solicit' => 350, 'request' => 126, 'confirm' => 14, 'renew' => 6234, 'rebind' => 67,
                'information_request' => 0, 'decline' => 0, 'release' => 0,
                'advertise' => 142, 'reply' => 6374, 'reconfigure' => 0,
            ],
        ], $stored);
        $this->assertEqualsCanonicalizing(['junos_dhcpv4_server', 'junos_dhcpv6_server'], $this->graphs($os));
    }

    /** The DHCPv6 relay counters were not available in the test setup */
    public function testReadsTheRecordingOfAnMx960(): void
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $os = $this->os('junos_mx960-dhcp-messages');

        $stored = $this->storePoll($os);

        $this->assertEqualsCanonicalizing(['junos_dhcpv4_server', 'junos_dhcpv6_server'], $this->graphs($os));
        $this->assertEquals([
            'junos_dhcpv4_server' => [
                'discover' => 289, 'request' => 7675, 'inform' => 0, 'decline' => 0, 'release' => 74,
                'offer' => 211, 'ack' => 7493, 'nak' => 119,
            ],
            'junos_dhcpv6_server' => [
                'solicit' => 350, 'request' => 126, 'confirm' => 14, 'renew' => 6234, 'rebind' => 67,
                'information_request' => 0, 'decline' => 0, 'release' => 0,
                'advertise' => 142, 'reply' => 6374, 'reconfigure' => 0,
            ],
        ], $stored);
    }

    public function testDeviceWithoutDhcpGetsNoGraphs(): void
    {
        $os = $this->os();

        $this->assertSame([], $this->poll($os, []));
        $this->assertSame([], $this->graphs($os));
    }

    public function testKeepsRecordingAfterTheCountersAreCleared(): void
    {
        $os = $this->os();
        $os->getDevice()->graphs()->create(['graph' => 'junos_dhcpv4_server']);

        $stored = $this->poll($os, array_map(fn (): string => '0', self::MX960));

        $this->assertSame(['junos_dhcpv4_server' => [
            'discover' => '0', 'request' => '0', 'inform' => '0', 'decline' => '0', 'release' => '0',
            'offer' => '0', 'ack' => '0', 'nak' => '0',
        ]], $stored);
        $this->assertSame(['junos_dhcpv4_server'], $this->graphs($os));
    }

    public function testKeepsTheGraphWhenTheDeviceDoesNotAnswer(): void
    {
        $os = $this->os();
        $os->getDevice()->graphs()->create(['graph' => 'junos_dhcpv4_server']);

        $stored = $this->poll($os, [], 'Timeout: No Response from udp:192.0.2.1:161.');

        $this->assertSame([], $stored);
        $this->assertSame(['junos_dhcpv4_server'], $this->graphs($os));
    }

    public function testRemovesTheGraphWhenTheDeviceNoLongerReportsDhcp(): void
    {
        $os = $this->os();
        $os->getDevice()->graphs()->create(['graph' => 'junos_dhcpv4_server']);

        $this->assertSame([], $this->poll($os, []));
        $this->assertSame([], $this->graphs($os));
    }

    public function testMessageTheDeviceDoesNotReportIsUnknown(): void
    {
        $counters = self::MX960;
        unset($counters['JUNIPER-JDHCP-MIB::jnxJdhcpLocalServerDhcpNakSent.0']);

        $stored = $this->poll($this->os(), $counters);

        $this->assertNull($stored['junos_dhcpv4_server']['nak']);
        $this->assertEquals(7493, $stored['junos_dhcpv4_server']['ack']);
    }

    /** @return array<string, array{string, string, list<string>}> */
    public static function graphProvider(): array
    {
        $v4 = 'JUNIPER-JDHCP-MIB::jnxJdhcp%sBootRequestReceived.0';
        $v6 = 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6%sSolicitReceived.0';

        return [
            'v4 server' => ['junos_dhcpv4_server', sprintf($v4, 'LocalServer'), ['offer', 'ack', 'nak']],
            'v4 relay' => ['junos_dhcpv4_relay', sprintf($v4, 'Relay'), ['offer', 'ack', 'nak']],
            'v6 server' => ['junos_dhcpv6_server', sprintf($v6, 'LocalServer'), ['advertise', 'reply', 'reconfigure']],
            'v6 relay' => ['junos_dhcpv6_relay', sprintf($v6, 'Relay'), ['advertise', 'reply', 'reconfigure']],
            'v6 server without solicits' => ['junos_dhcpv6_server', 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6LocalServerInformationRequestReceived.0', ['advertise', 'reply', 'reconfigure']],
            'v6 relay without solicits' => ['junos_dhcpv6_relay', 'JUNIPER-JDHCPV6-MIB::jnxJdhcpv6RelayRenewReceived.0', ['advertise', 'reply', 'reconfigure']],
        ];
    }

    /** @param  list<string>  $sent */
    #[DataProvider('graphProvider')]
    public function testGraphShowsTheStoredMessagesPerMinute(string $graph, string $activityOid, array $sent): void
    {
        $os = $this->os();
        $stored = $this->poll($os, [$activityOid => '1']);

        $deviceGraph = (new GraphFactory)->graphFor(new GraphParameters(['type' => "device_$graph", 'device' => $os->getDeviceId()]));
        $this->assertInstanceOf(JunosDhcpGraph::class, $deviceGraph);
        $series = $deviceGraph->getSeries();

        $this->assertSame([$graph], array_keys($stored));
        $this->assertEqualsCanonicalizing(array_keys($stored[$graph]), array_map(fn (DataSeries $data): string|Formula => $data->field, array_values($series)));
        $this->assertSame([$graph], array_values(array_unique(array_map(fn (DataSeries $data): string => $data->metric->measurement, $series))));
        $this->assertSame([60.0], array_values(array_unique(array_map(fn (DataSeries $data): float => $data->scale, $series))));
        $this->assertEqualsCanonicalizing($sent, array_keys(array_filter($series, fn (DataSeries $data): bool => $data->style->invert)));
    }

    private function os(string $hostname = 'junos'): Junos
    {
        $device = Device::factory()->create(['hostname' => $hostname, 'os' => 'junos']);
        DevicePollingMethod::factory()->for($device)->create();
        DeviceCache::setPrimary($device->device_id);
        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();
        $os = OS::make($deviceArray);
        $this->assertInstanceOf(Junos::class, $os);

        return $os;
    }

    /**
     * @param  array<string, string>  $counters
     * @return array<string, array<string, string|null>> stored fields by measurement
     */
    private function poll(Junos $os, array $counters, string $error = ''): array
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('get')->andReturnUsing(
            fn (array|string $oids): SnmpResponse => new SnmpResponse(array_intersect_key($counters, array_flip((array) $oids)), $error)
        );
        $this->app->instance(SnmpQueryBuilder::class, $query);

        // the flow sessions of SRX firewalls are read with a legacy helper
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->andReturn(new SnmpResponse);
        $this->app->instance(SnmpBackendInterface::class, $backend);

        return $this->storePoll($os);
    }

    /** @return array<string, array<string, string|null>> stored fields by measurement */
    private function storePoll(Junos $os): array
    {
        $stored = [];
        $datastore = Mockery::mock(DataStorageInterface::class);
        $datastore->shouldReceive('put')->andReturnUsing(function ($device, string $measurement, array $tags, array $fields) use (&$stored): void {
            $stored[$measurement] = $fields;
        });

        $os->pollOS($datastore);
        $os->persistGraphs();

        return $stored;
    }

    /** @return list<string> */
    private function graphs(Junos $os): array
    {
        return $os->getDevice()->graphs()->pluck('graph')->all();
    }
}
