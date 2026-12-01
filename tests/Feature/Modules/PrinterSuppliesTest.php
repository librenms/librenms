<?php

namespace LibreNMS\Tests\Feature\Modules;

use App\Models\PrinterSupply;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SnmpStringOutput;
use LibreNMS\Modules\PrinterSupplies;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Tests\Traits\FakesPollingMethods;
use Mockery;

final class PrinterSuppliesTest extends InMemoryDbTestCase
{
    use FakesPollingMethods;

    public function testDecodesTrayNames(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $this->fakeSnmpTrays([
            1 => 'Tray 1',
            2 => 'A4', // net-snmp would print the byte 0xA4 the same way
            3 => "Cartulina 250 g/m\u{B2}\0", // UTF-8, wrapped over two lines, trailing null byte
            4 => "Introducci\xF3n manual", // Windows-1252
        ]);

        (new PrinterSupplies)->discover($os);

        $trays = PrinterSupply::where('device_id', $os->getDeviceId())->where('supply_type', 'input')->orderBy('supply_index')->get();
        $this->assertSame(['Tray 1', 'A4', 'Cartulina 250 g/m²', 'Introducción manual'], $trays->pluck('supply_descr')->all());
        $this->assertSame([50, 50, 50, 50], $trays->pluck('supply_current')->all());
    }

    /**
     * @param  array<int, string>  $names  tray index => raw name bytes
     */
    private function fakeSnmpTrays(array $names): void
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->zeroOrMoreTimes()->andReturn(new RawSnmpResponse);
        $backend->shouldReceive('walk')->zeroOrMoreTimes()->andReturnUsing(function (string $target, string $oid, $config, SnmpQueryOptions $options) use ($names): RawSnmpResponse {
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
