<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Models\PrinterSupply;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SnmpStringOutput;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\PrinterSupplies;
use LibreNMS\Polling\Method\Config\SnmpConfig;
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

    /**
     * "A4" is what net-snmp prints for the byte 0xA4 too. The third name is UTF-8, long enough to be wrapped
     * over two lines and ends in a null byte; the last two are Windows-1252, where 0xDA is a letter.
     */
    public function testDecodesTrayNames(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $this->fakeSnmpTrays([
            1 => 'Tray 1',
            2 => 'A4',
            3 => "Cartulina 250 g/m\u{B2}\0",
            4 => "Introducci\xF3n manual",
            5 => "Bandeja \xDAnica",
        ]);

        (new PrinterSupplies)->discover($os);

        $trays = PrinterSupply::where('device_id', $os->getDeviceId())->where('supply_type', 'input')->orderBy('supply_index')->get();
        $this->assertSame(['Tray 1', 'A4', 'Cartulina 250 g/m²', 'Introducción manual', 'Bandeja Única'], $trays->pluck('supply_descr')->all());
        $this->assertSame([50, 50, 50, 50, 50], $trays->pluck('supply_current')->all());
    }

    /**
     * @param  array<int, string>  $names  tray index => raw name bytes
     */
    private function fakeSnmpTrays(array $names): void
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->zeroOrMoreTimes()->andReturn(new RawSnmpResponse);
        $backend->shouldReceive('walk')->zeroOrMoreTimes()->andReturnUsing(function (string $target, string $oid, SnmpConfig $config, SnmpQueryOptions $options) use ($names): RawSnmpResponse {
            $lines = [];
            foreach ($names as $index => $name) {
                $lines[] = match ($oid) {
                    'Printer-MIB::prtInputName' => "prtInputName.1.$index = " . $this->netSnmpString($name, $options),
                    'Printer-MIB::prtInputCurrentLevel' => "prtInputCurrentLevel.1.$index = 250",
                    'Printer-MIB::prtInputMaxCapacity' => "prtInputMaxCapacity.1.$index = 500",
                    default => null,
                };
            }

            return new RawSnmpResponse(implode("\n", array_filter($lines)));
        });

        $this->app->instance(SnmpBackendInterface::class, $backend);
    }

    /**
     * Print an OCTET STRING like net-snmp: as text when it is printable, otherwise (or with -Ox) as hex
     * with a line break every 16 bytes.
     */
    private function netSnmpString(string $bytes, SnmpQueryOptions $options): string
    {
        if ($options->stringFormat !== SnmpStringOutput::Hex && preg_match('/^[\x20-\x7E]*$/', $bytes)) {
            return "\"$bytes\"";
        }

        $hex = str_split(strtoupper(bin2hex($bytes)), 2);

        return implode("\n", array_map(fn (array $line): string => implode(' ', $line) . ' ', array_chunk($hex, 16)));
    }
}
