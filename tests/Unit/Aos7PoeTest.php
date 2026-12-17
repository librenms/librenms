<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\Port;
use App\Models\PortPoe;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\OS;
use LibreNMS\Tests\TestCase;

final class Aos7PoeTest extends TestCase
{
    use DatabaseTransactions;

    private Device $device;

    public function testCapturedPowerIsMappedToVirtualChassisPorts(): void
    {
        $oids = [1 => 'ALCATEL-IND1-INLINE-POWER-MIB::alaPethPsePortPowerMaximum', 2 => 'ALCATEL-IND1-INLINE-POWER-MIB::alaPethPsePortPowerActual'];
        $values = [];
        foreach (file(base_path('tests/snmpsim/aos7.snmprec'), FILE_IGNORE_NEW_LINES) as $record) {
            if (preg_match('/^1\.3\.6\.1\.4\.1\.6486\.801\.1\.2\.1\.27\.1\.1\.1\.1\.([12])\.(\d+\.\d+)\|2\|(\d+)$/', $record, $matches)) {
                $values[$oids[$matches[1]] . '.' . $matches[2]] = $matches[3];
            }
        }
        $this->assertCount(96, $values);

        $query = \Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('walk')->once()->with(['POWER-ETHERNET-MIB::pethPsePortAdminEnable', ...array_values($oids)])->andReturn(new SnmpResponse($values));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        // Deliberately use unrelated ifIndexes to verify mapping by physical port name.
        $ports = $this->ports([
            71 => '1/1/3',
            72 => '2/1/1',
            73 => '1/1/1',
            74 => '1/2/1',
            75 => 'Loopback0',
        ]);
        $power = $this->discoverPoe();

        $this->assertEqualsCanonicalizing([$ports[71], $ports[72], $ports[73]], $power->keys()->all());
        $this->assertEqualsWithDelta(10.0, $power[$ports[71]]->consumption, PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(9.7, $power[$ports[72]]->consumption, PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(95.0, $power[$ports[71]]->available, PHP_FLOAT_EPSILON);
    }

    public function testIdlePortReportsZeroConsumptionAndUnknownUnavailableMetrics(): void
    {
        $query = \Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('walk')->once()->andReturn(new SnmpResponse([
            'ALCATEL-IND1-INLINE-POWER-MIB::alaPethPsePortPowerMaximum.1.1' => '95000',
            'ALCATEL-IND1-INLINE-POWER-MIB::alaPethPsePortPowerActual.1.1' => '0',
        ]));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $ports = $this->ports([71 => '1/1/1']);
        $power = $this->discoverPoe();

        $this->assertSame([
            'allocated' => null,
            'available' => 95.0,
            'consumption' => 0.0,
            'peak' => null,
        ], $power[$ports[71]]->only(['allocated', 'available', 'consumption', 'peak']));
    }

    /**
     * @param  array<int, string>  $ifNames
     * @return array<int, int> port_id by ifIndex
     */
    private function ports(array $ifNames): array
    {
        $this->device = Device::factory()->create(['os' => 'aos7']);
        DeviceCache::setPrimary($this->device->device_id);

        return array_map(fn (string $ifName) => Port::factory()->for($this->device)->create(['ifName' => $ifName])->port_id, $ifNames);
    }

    /**
     * @return Collection<int, PortPoe> by port_id
     */
    private function discoverPoe(): Collection
    {
        $attributes = DeviceCache::refresh($this->device->device_id)->toArray();
        $os = OS::make($attributes);
        $this->assertInstanceOf(OS\Aos7::class, $os);

        return $os->discoverPoe()->whereNotNull('port_id')->keyBy('port_id');
    }
}
