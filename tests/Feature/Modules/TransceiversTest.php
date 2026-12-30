<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Discovery\Sensor as SensorDiscovery;
use App\Models\Device;
use App\Models\Port;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Modules\Transceivers;
use LibreNMS\OS\Junos;
use LibreNMS\Tests\DBTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;

final class TransceiversTest extends DBTestCase
{
    use DatabaseTransactions;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create(['os' => 'junos']);
    }

    public function testReplacedOpticResetsTheLimitsOfItsSensors(): void
    {
        $sensor = $this->sensor(507);
        $custom = $this->sensor(507, ['sensor_custom' => 'Yes']);
        $notOptic = $this->sensor(507, ['group' => 'VRRP']);
        $otherPort = $this->sensor(508);

        $this->replaceOptic('SERIAL-A', 'SERIAL-B');

        $this->assertSame('Reset', $sensor->refresh()->sensor_custom);
        $this->assertSame('Yes', $custom->refresh()->sensor_custom);
        $this->assertSame('No', $notOptic->refresh()->sensor_custom);
        $this->assertSame('No', $otherPort->refresh()->sensor_custom);
    }

    public function testLimitsTheNewOpticDoesNotReportAreNotKept(): void
    {
        $limits = ['sensor_limit' => 5, 'sensor_limit_warn' => 4, 'sensor_limit_low_warn' => -4, 'sensor_limit_low' => -5];
        $custom = $this->sensor(507, $limits + ['sensor_custom' => 'Yes', 'sensor_class' => 'dbm']);
        $sensor = $this->sensor(507, $limits + ['sensor_class' => 'temperature', 'poller_type' => 'snmp', 'sensor_current' => 34]);

        $this->replaceOptic('SERIAL-A', 'SERIAL-B');
        (new SensorDiscovery($this->device))
            ->discover($sensor->replicate([...array_keys($limits), 'sensor_custom']))
            ->sync(sensor_class: 'temperature', poller_type: 'snmp');

        // guessed from the temperature, which is the same as before the swap
        $this->assertEquals(
            ['sensor_limit' => 54, 'sensor_limit_warn' => null, 'sensor_limit_low_warn' => null, 'sensor_limit_low' => 24, 'sensor_custom' => 'No'],
            $sensor->refresh()->only([...array_keys($limits), 'sensor_custom']),
        );
        $this->assertEquals($limits, $custom->refresh()->only(array_keys($limits)));
    }

    #[TestWith(['SERIAL-A', 'SERIAL-A'])]
    #[TestWith([null, 'SERIAL-B'])]
    #[TestWith(['SERIAL-A', null])]
    public function testLimitsAreKeptWhenTheOpticMayBeTheSame(?string $old, ?string $new): void
    {
        $sensor = $this->sensor(507);

        $this->replaceOptic($old, $new);

        $this->assertSame('No', $sensor->refresh()->sensor_custom);
    }

    private function replaceOptic(?string $old, ?string $new): void
    {
        $port = Port::factory()->for($this->device)->create();
        $transceiver = Transceiver::factory()->create([
            'device_id' => $this->device->device_id,
            'port_id' => $port->port_id,
            'entity_physical_index' => 507,
            'serial' => $old,
        ]);

        $os = Mockery::mock(Junos::class)->makePartial();
        $os->shouldReceive('getDevice')->andReturn($this->device);
        $os->shouldReceive('discoverTransceivers')->andReturn(collect([$transceiver->replicate()->fill(['serial' => $new])]));

        (new Transceivers)->discover($os);
    }

    /**
     * @param  array<string, string|int>  $attributes
     */
    private function sensor(int $entPhysicalIndex, array $attributes = []): Sensor
    {
        return Sensor::factory()->for($this->device)->createQuietly($attributes + [
            'sensor_custom' => 'No',
            'group' => 'transceiver',
            'entPhysicalIndex' => (string) $entPhysicalIndex,
        ]);
    }
}
