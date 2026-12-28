<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Models\PrinterSupply;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\PrinterSupplies;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Tests\Traits\FakesPollingMethods;
use Mockery;

final class PrinterSuppliesTest extends InMemoryDbTestCase
{
    use FakesPollingMethods;

    public function testTonerAndTrayWithTheSameIndexAreSeparateSeries(): void
    {
        $toner_oid = '.1.3.6.1.2.1.43.11.1.1.9.1.2';
        $tray_oid = '.1.3.6.1.2.1.43.8.2.1.10.1.2';

        $os = $this->makeOs([PollingMethodType::Snmp]);
        PrinterSupply::factory()->create(['device_id' => $os->getDeviceId(), 'supply_type' => 'toner', 'supply_index' => 2, 'supply_oid' => $toner_oid]);
        PrinterSupply::factory()->create(['device_id' => $os->getDeviceId(), 'supply_type' => 'input', 'supply_index' => 2, 'supply_oid' => $tray_oid]);

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('device', 'numeric', 'context')->andReturnSelf();
        $query->shouldReceive('get')->andReturn(new SnmpResponse([$toner_oid => '82', $tray_oid => '50']));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $levels = [];
        $datastore = Mockery::mock(DataStorageInterface::class);
        $datastore->shouldReceive('put')->twice()->withArgs(function ($device, string $measurement, array $tags, $level) use (&$levels): bool {
            $levels[$tags['type'] ?? ''][$tags['index']] = $level;

            return $measurement === 'toner';
        });

        (new PrinterSupplies)->poll($os, $datastore);

        $this->assertEquals(['toner' => [2 => 82], 'input' => [2 => 50]], $levels);
    }
}
