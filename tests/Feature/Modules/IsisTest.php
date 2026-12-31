<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Models\Device;
use App\Models\IsisAdjacency;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Modules\Isis;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;

final class IsisTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testPlaceholderIsRemovedWhenAdjacencyReturns(): void
    {
        $device = Device::factory()->create();

        // discovered while the link was down: circuit with no adjacency
        IsisAdjacency::factory()->for($device)->create([
            'ifIndex' => 24,
            'index' => null,
            'isisISAdjState' => 'down',
            'isisISAdjNeighSysID' => null,
        ]);
        IsisAdjacency::factory()->for($device)->create([
            'ifIndex' => 7,
            'index' => '2.1',
            'isisISAdjState' => 'up',
        ]);

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('enumStrings')->andReturnSelf();
        $query->shouldReceive('walk')->with('ISIS-MIB::isisISAdjState')->andReturn(new SnmpResponse([
            'ISIS-MIB::isisISAdjState.2.1' => 'up',
            'ISIS-MIB::isisISAdjState.5.1' => 'up',
        ]));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $module = Mockery::mock(Isis::class)->makePartial();
        $module->shouldReceive('discoverIsIsMib')->once()->andReturn(new Collection([
            new IsisAdjacency(['device_id' => $device->device_id, 'ifIndex' => 7, 'index' => '2.1', 'isisISAdjState' => 'up']),
            new IsisAdjacency(['device_id' => $device->device_id, 'ifIndex' => 24, 'index' => '5.1', 'isisISAdjState' => 'up', 'isisISAdjNeighSysID' => '0591.5302.0065']),
        ]));

        $module->pollIsIsMib($device->isisAdjacencies()->get(), Mockery::mock(OS::class))->each->save();

        $rows = IsisAdjacency::where('device_id', $device->device_id)->orderBy('ifIndex')->get();
        $this->assertSame(['7-2.1', '24-5.1'], $rows->map->getCompositeKey()->all());
        $this->assertSame(['up', 'up'], $rows->pluck('isisISAdjState')->all());
    }

    public function testPlaceholderIsKeptWhileCircuitHasNoAdjacency(): void
    {
        $device = Device::factory()->create();
        IsisAdjacency::factory()->for($device)->create([
            'ifIndex' => 7,
            'index' => '2.1',
            'isisISAdjState' => 'up',
        ]);

        // adjacency on ifIndex 7 dropped, discovery returns a placeholder for its circuit
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('enumStrings')->andReturnSelf();
        $query->shouldReceive('walk')->with('ISIS-MIB::isisISAdjState')->andReturn(new SnmpResponse([]));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $module = Mockery::mock(Isis::class)->makePartial();
        $module->shouldReceive('discoverIsIsMib')->once()->andReturn(new Collection([
            new IsisAdjacency(['device_id' => $device->device_id, 'ifIndex' => 7, 'index' => null, 'isisISAdjState' => 'down']),
        ]));

        $module->pollIsIsMib($device->isisAdjacencies()->get(), Mockery::mock(OS::class))->each->save();

        $rows = IsisAdjacency::where('device_id', $device->device_id)->get();
        $this->assertSame(['7-'], $rows->map->getCompositeKey()->all());
        $this->assertSame('down', $rows->first()->isisISAdjState);
    }
}
