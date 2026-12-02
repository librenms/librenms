<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\Port;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Modules\PortsEthernetStats;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\RRD\RrdNaming;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Tests\Mocks\SnmprecSnmpBackend;
use Mockery;

final class PortsEthernetStatsTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testPollingWritesTheDot3RrdOfEachValidEthernetPort(): void
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $os = $this->os('arubaos-cx', 'arubaos-cx_10.18-sim');
        $device = $os->getDevice();
        $port = Port::factory()->for($device)->create(['ifIndex' => 1, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd']);
        Port::factory()->for($device)->create(['ifIndex' => 2, 'ifType' => 'ethernetCsmacd', 'disabled' => 1]);
        Port::factory()->for($device)->create(['ifIndex' => 3, 'ifType' => 'ieee8023adLag']);
        Port::factory()->for($device)->create(['ifIndex' => 4, 'ifType' => 'ethernetCsmacd', 'deleted' => 1]);
        Port::factory()->for($device)->create(['ifIndex' => 9999, 'ifType' => 'ethernetCsmacd']);

        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->once()->withArgs(function (string $measurement, array $fields, array $tags, array $meta) use ($port): bool {
            $this->assertSame('dot3', $measurement);
            $this->assertSame(['ifName' => '1/1/1'], $tags);
            $this->assertSame(RrdNaming::portName($port->port_id, 'dot3'), $meta['rrd_name']);
            $this->assertSame('etherlike-1', $meta['rrd_oldname']);
            $this->assertCount(13, $fields);
            $this->assertSame(['0'], array_values(array_unique($fields)));
            $this->assertGraphCanReadTheRrd($meta['rrd_def']);

            return true;
        });

        (new PortsEthernetStats)->poll($os, $datastore);
    }

    public function testCountersAreStoredInTheRrdDatasetOrder(): void
    {
        $os = $this->os('arubaos-cx', 'arubaos-cx_10.18-sim');
        Port::factory()->for($os->getDevice())->create(['ifIndex' => 7, 'ifType' => 'ethernetCsmacd']);

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('walk')->once()->andReturn(new SnmpResponse([
            // out of order and without dot3StatsSQETestErrors
            'EtherLike-MIB::dot3StatsSymbolErrors.7' => '13',
            'EtherLike-MIB::dot3StatsAlignmentErrors.7' => '1',
            'EtherLike-MIB::dot3StatsFCSErrors.7' => '2',
            'EtherLike-MIB::dot3StatsSingleCollisionFrames.7' => '3',
            'EtherLike-MIB::dot3StatsMultipleCollisionFrames.7' => '4',
            'EtherLike-MIB::dot3StatsDeferredTransmissions.7' => '6',
            'EtherLike-MIB::dot3StatsLateCollisions.7' => '7',
            'EtherLike-MIB::dot3StatsExcessiveCollisions.7' => '8',
            'EtherLike-MIB::dot3StatsInternalMacTransmitErrors.7' => '9',
            'EtherLike-MIB::dot3StatsCarrierSenseErrors.7' => '10',
            'EtherLike-MIB::dot3StatsFrameTooLongs.7' => '11',
            'EtherLike-MIB::dot3StatsInternalMacReceiveErrors.7' => '12',
        ]));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->once()->withArgs(function (string $measurement, array $fields, array $tags, array $meta): bool {
            $this->assertSame(['1', '2', '3', '4', null, '6', '7', '8', '9', '10', '11', '12', '13'], $meta['rrd_def']->orderValues($fields));
            $this->assertSame('2', $fields['dot3StatsFCSErrors']);

            return true;
        });

        (new PortsEthernetStats)->poll($os, $datastore);
    }

    /**
     * The port etherlike graph reads the counter names without the dot3Stats prefix, cut to the rrd name length
     */
    private function assertGraphCanReadTheRrd(RrdDefinition $definition): void
    {
        $arguments = (string) $definition;
        foreach (['AlignmentErrors', 'FCSErrors', 'SingleCollisionFrames', 'MultipleCollisionFrames', 'SQETestErrors', 'DeferredTransmissions',
            'LateCollisions', 'ExcessiveCollisions', 'InternalMacTransmitErrors', 'CarrierSenseErrors', 'FrameTooLongs',
            'InternalMacReceiveErrors', 'SymbolErrors'] as $name) {
            $this->assertStringContainsString('DS:' . substr($name, 0, 19) . ':COUNTER:', $arguments);
        }
    }

    private function os(string $osName, string $snmprec): OS
    {
        $device = Device::factory()->create(['hostname' => $snmprec, 'os' => $osName]);
        DeviceCache::setPrimary($device->device_id);
        $attributes = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($attributes);
    }
}
