<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\PrinterSupply;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\PrinterSupplies;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Tests\Traits\FakesPollingMethods;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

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

    /**
     * @param  array<string, int>  $expected
     */
    #[DataProvider('brotherMaintenance')]
    public function testBrotherLevelsComeFromMaintenanceInfo(string $maintenance, int $drumLevel, array $expected): void
    {
        $os = $this->brother();

        $this->mockSnmp(new SnmpResponse(['BROTHER-MIB::brInfoMaintenance.0' => $maintenance]), $drumLevel);
        (new PrinterSupplies)->discover($os);

        $this->assertSame($expected, $os->getDevice()->printerSupplies()->where('supply_type', '!=', 'input')->orderBy('supply_index')->pluck('supply_current', 'supply_type')->all());
    }

    /**
     * @return array<string, array{string, int, array<string, int>}>
     */
    public static function brotherMaintenance(): array
    {
        return [
            'worn out drum' => ["41 01 04 00 00 00 00 11 01 04 00 00 54 D5 6F 01 \n04 00 00 16 A8 FF", 0, ['toner' => 58, 'opc' => 0]],
            'older model with short values' => ['11 01 04 00 00 61 A8 31 01 01 01 41 01 01 01 FF', 6000, ['toner' => 50, 'opc' => 50]],
        ];
    }

    #[DataProvider('brotherFailures')]
    public function testBrotherUpdatesOnlyTheTraysWithoutMaintenanceInfo(string $stderr, int $exitCode): void
    {
        $os = $this->brother();
        $toner = PrinterSupply::factory()->for($os->getDevice())->create(['supply_index' => 1, 'supply_type' => 'toner', 'supply_descr' => 'Black Toner Cartridge', 'supply_current' => 10]);
        $trays = $os->getDevice()->printerSupplies()->where('supply_type', 'input');

        $this->mockSnmp(new SnmpResponse([], $stderr, $exitCode));
        (new PrinterSupplies)->discover($os);
        $this->assertSame(10, $toner->refresh()->supply_current);
        $this->assertSame(['Tray 1' => 50], $trays->pluck('supply_current', 'supply_descr')->all());

        $datastore = Mockery::mock(DataStorageInterface::class);
        $datastore->shouldReceive('put')->once();
        $os->getDevice()->unsetRelation('printerSupplies');
        (new PrinterSupplies)->poll($os, $datastore);
        $this->assertSame(10, $toner->refresh()->supply_current);
        $this->assertSame(['Tray 1' => 20], $trays->pluck('supply_current', 'supply_descr')->all());
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function brotherFailures(): array
    {
        return [
            'no answer' => ['Timeout: No Response from udp:192.0.2.1:161', 1],
            'agent error' => ["Error in packet\nReason: (genError) A general failure occured\nFailed object: BROTHER-MIB::brInfoMaintenance.0\n", 2],
        ];
    }

    public function testBrotherWithoutMaintenanceInfoInSnmpV1UsesPrinterMib(): void
    {
        $os = $this->brother();

        $this->mockSnmp(new SnmpResponse([], "Error in packet\nReason: (noSuchName) There is no such variable name in this MIB.\nFailed object: BROTHER-MIB::brInfoMaintenance.0\n", 2));
        (new PrinterSupplies)->discover($os);

        $this->assertSame(['toner' => 50, 'opc' => 50], $os->getDevice()->printerSupplies()->where('supply_type', '!=', 'input')->orderBy('supply_index')->pluck('supply_current', 'supply_type')->all());
    }

    public function testBrotherTraysArePolledWithoutAskingForMaintenanceInfo(): void
    {
        $os = $this->brother();
        PrinterSupply::factory()->for($os->getDevice())->create(['supply_type' => 'input', 'supply_descr' => 'Tray 1', 'supply_oid' => '.1.3.6.1.2.1.43.8.2.1.10.1.1']);

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('context', 'device', 'numeric')->andReturnSelf();
        $query->shouldReceive('get')->once()->with(['.1.3.6.1.2.1.43.8.2.1.10.1.1'])->andReturn(new SnmpResponse(['.1.3.6.1.2.1.43.8.2.1.10.1.1' => '50']));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $datastore = Mockery::mock(DataStorageInterface::class);
        $datastore->shouldReceive('put')->once();
        (new PrinterSupplies)->poll($os, $datastore);
    }

    private function brother(): OS
    {
        $device = Device::factory()->create(['os' => 'brother']);
        DeviceCache::setPrimary($device->device_id);
        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($deviceArray);
    }

    private function mockSnmp(SnmpResponse $maintenance, int $drumLevel = 6000): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('hideMib', 'enumStrings', 'context', 'device', 'numeric')->andReturnSelf();
        $query->shouldReceive('get')->with('BROTHER-MIB::brInfoMaintenance.0')->andReturn($maintenance);
        $query->shouldReceive('get')->with(Mockery::type('array'))->andReturn(new SnmpResponse(['.1.3.6.1.2.1.43.8.2.1.10.1.1' => '50']));
        $query->shouldReceive('get')->andReturn(new SnmpResponse([]));
        $query->shouldReceive('walk')->andReturn(new SnmpResponse([
            'prtMarkerSuppliesType[1][1]' => 'toner',
            'prtMarkerSuppliesType[1][2]' => 'opc',
            'prtMarkerSuppliesDescription[1][1]' => 'Black Toner Cartridge',
            'prtMarkerSuppliesDescription[1][2]' => 'Drum Unit',
            'prtMarkerSuppliesMaxCapacity[1][1]' => '-2',
            'prtMarkerSuppliesMaxCapacity[1][2]' => '12000',
            'prtMarkerSuppliesLevel[1][1]' => '-3',
            'prtMarkerSuppliesLevel[1][2]' => (string) $drumLevel,
        ]), new SnmpResponse([
            'prtInputName[1][1]' => 'Tray 1',
            'prtInputCurrentLevel[1][1]' => '125',
            'prtInputMaxCapacity[1][1]' => '250',
        ]));
        $this->app->instance(SnmpQueryBuilder::class, $query);
    }
}
