<?php

/**
 * Brother.php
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
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Device;
use App\Models\PrinterSupply;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Util\Number;
use SnmpQuery;

class Brother extends Shared\Printer implements OSDiscovery
{
    /**
     * brInfoMaintenance codes with the remaining life of a supply, by the first two words of its Printer-MIB description
     */
    private const array MAINTENANCE_LIFE = [
        'Black Toner' => '6F',
        'Cyan Toner' => '70',
        'Magenta Toner' => '71',
        'Yellow Toner' => '72',
        'Black Ink' => '6F',
        'Cyan Ink' => '70',
        'Magenta Ink' => '71',
        'Yellow Ink' => '72',
        'Drum Unit' => '41',
        'Belt Unit' => '69',
    ];

    public function discoverOS(Device $device): void
    {
        $data = snmp_get_multi($this->getDeviceArray(), [
            'brmDNSPrinterName.0', // Brother HL-2070N series
            'brInfoSerialNumber.0', // 000A5J431816
            'brpsFirmwareDescription.0', // Firmware Ver.1.33 (06.07.21)
            'brieee1284id.0', // MFG:Brother;CMD:HBP,PJL,PCL,PCLXL,POSTSCRIPT;MDL:MFC-8440;CLS:PRINTER;
        ], '-OQUs', 'BROTHER-MIB');

        $device->serial = $data[0]['brInfoSerialNumber'] ?? null;

        if (isset($data[0]['brmDNSPrinterName'])) {
            $device->hardware = str_replace(['Brother ', ' series'], '', $data[0]['brmDNSPrinterName']);
        } elseif (isset($data[0]['brieee1284id'])) {
            preg_match('/MDL:([^;]+)/', $data[0]['brieee1284id'], $matches);
            $device->hardware = $matches[1] ?? null;
        }

        if (isset($data[0]['brpsFirmwareDescription'])) {
            preg_match('/Ver\.([^ ]+)/', $data[0]['brpsFirmwareDescription'], $matches);
            $device->version = $matches[1] ?? null;
        }
    }

    public function discoverPrinterSupplies(): Collection
    {
        $supplies = parent::discoverPrinterSupplies();
        $levels = $this->getMaintenanceLevels($supplies) ?? $this->getStoredLevels();

        return $this->fillLevels($supplies, $levels);
    }

    public function pollPrinterSupplies(Collection $supplies): Collection
    {
        $levels = $this->getMaintenanceLevels($supplies);
        if ($levels === null) {
            $supplies = $supplies->reject($this->hasMaintenanceCode(...));
        }

        return $this->fillLevels(parent::pollPrinterSupplies($supplies), $levels ?? []);
    }

    protected function getTonerLevel(?string $raw_value, int $capacity): int|float|false
    {
        if (Str::contains($this->getDevice()->hardware ?? '', 'MFC-L8850')) {
            return parent::getTonerLevel($raw_value, $capacity);
        }

        return match ($raw_value) {
            '0' => 100,
            '1' => 5,
            '2' => 0,
            '3' => 1,
            default => parent::getTonerLevel($raw_value, $capacity),
        };
    }

    /**
     * Printer-MIB only reports that some toner or ink remains (-3), the percentage is in brInfoMaintenance.
     * It is a list of records: code, 0x01, length and value. The life is in hundredths of a percent
     * when values have 4 bytes, older models use shorter values with another meaning.
     * noSuchName is how a printer without brInfoMaintenance answers in SNMPv1, any other error is a failed request.
     *
     * @param  Collection<int, PrinterSupply>  $supplies
     * @return array<string, float>|null by the composite key of the supply, null when the request failed
     */
    private function getMaintenanceLevels(Collection $supplies): ?array
    {
        $codes = $supplies->keyBy->getCompositeKey()->map($this->getMaintenanceCode(...))->filter();
        if ($codes->isEmpty()) {
            return [];
        }

        $response = SnmpQuery::get('BROTHER-MIB::brInfoMaintenance.0');
        if ($response->getExitCode() !== 0 && ! str_contains($response->stderr, '(noSuchName)')) {
            return null;
        }

        preg_match_all('/\G(..)0104(.{8})/', (string) preg_replace('/\s+/', '', $response->value()), $records);
        $values = array_combine($records[1], $records[2]);

        return $codes->intersect(array_keys($values))
            ->map(fn (string $code): float => Number::calculatePercent(hexdec($values[$code]), 10000, 0))
            ->all();
    }

    /**
     * @return array<string, int> by the composite key of the supply
     */
    private function getStoredLevels(): array
    {
        return $this->getDevice()->printerSupplies
            ->filter($this->hasMaintenanceCode(...))
            ->mapWithKeys(fn (PrinterSupply $supply): array => [$supply->getCompositeKey() => $supply->supply_current])
            ->all();
    }

    private function hasMaintenanceCode(PrinterSupply $supply): bool
    {
        return $this->getMaintenanceCode($supply) !== null;
    }

    private function getMaintenanceCode(PrinterSupply $supply): ?string
    {
        return self::MAINTENANCE_LIFE[Str::words($supply->supply_descr, 2, '')] ?? null;
    }

    /**
     * @param  Collection<int, PrinterSupply>  $supplies
     * @param  array<string, float>  $levels
     * @return Collection<int, PrinterSupply>
     */
    private function fillLevels(Collection $supplies, array $levels): Collection
    {
        return $supplies->each(function (PrinterSupply $supply) use ($levels): void {
            $supply->supply_current = $levels[$supply->getCompositeKey()] ?? $supply->supply_current;
        });
    }
}
