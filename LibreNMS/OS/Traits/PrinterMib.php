<?php

/**
 * PrinterMib.php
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
 */

namespace LibreNMS\OS\Traits;

use App\Models\PrinterSupply;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Interfaces\PrinterSuppliesContext;
use LibreNMS\Util\Number;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

trait PrinterMib
{
    public function discoverPrinterSupplies(): Collection
    {
        $contexts = $this instanceof PrinterSuppliesContext ? $this->getPrinterSuppliesContexts() : [''];

        return $this->discoverSupplyLevels($contexts)->concat($this->discoverSupplyPapers($contexts));
    }

    public function pollPrinterSupplies(Collection $supplies): Collection
    {
        if ($supplies->isEmpty()) {
            return $supplies;
        }

        $values = [];
        $contexts = $this instanceof PrinterSuppliesContext ? $this->getPrinterSuppliesContexts() : [''];
        foreach ($contexts as $context) {
            $values = SnmpQuery::device($this->getDevice())
                ->numeric()
                ->context($context)
                ->get($supplies->pluck('supply_oid')->all())
                ->values();

            if (! empty($values)) {
                break;
            }
        }

        return $supplies->each(function (PrinterSupply $supply) use ($values): void {
            $supply->supply_current = $this->getTonerLevel($values[$supply->supply_oid] ?? null, $supply->supply_capacity);
        });
    }

    /**
     * @param  string[]  $contexts
     * @return Collection<int, PrinterSupply>
     */
    private function discoverSupplyLevels(array $contexts): Collection
    {
        $levels = new Collection();

        $oids = [];
        $context = '';
        foreach ($contexts as $context) {
            $oids = SnmpQuery::hideMib()
                ->enumStrings()
                ->context($context)
                ->walk([
                    'Printer-MIB::prtMarkerSuppliesLevel',
                    'Printer-MIB::prtMarkerSuppliesType',
                    'Printer-MIB::prtMarkerSuppliesMaxCapacity',
                    'Printer-MIB::prtMarkerSuppliesDescription',
                ])->valuesByIndex();

            if (! empty($oids)) {
                break;
            }
        }

        foreach ($oids as $index => $data) {
            if (! isset($data['prtMarkerSuppliesDescription'], $data['prtMarkerSuppliesMaxCapacity'], $data['prtMarkerSuppliesLevel'])) {
                continue;
            }

            $last_index = substr((string) $index, strrpos((string) $index, '.') + 1);

            // Decode non-ASCII descriptions net-snmp returns as hex (e.g. UTF-8 CJK characters from Fujitsu/Ricoh/Kyocera printers)
            $descr = StringHelpers::decodeSnmpHexText((string) $data['prtMarkerSuppliesDescription']);
            $raw_capacity = $data['prtMarkerSuppliesMaxCapacity'];
            $raw_toner = $data['prtMarkerSuppliesLevel'];
            $supply_oid = ".1.3.6.1.2.1.43.11.1.1.9.$index";
            $capacity_oid = ".1.3.6.1.2.1.43.11.1.1.8.$index";

            // work around weird HP bug where descriptions are on two lines and the second line is hex
            if (Str::contains($descr, "\n")) {
                $new_descr = '';
                foreach (explode("\n", $descr) as $line) {
                    if (preg_match('/^([A-F\d]{2} )*[A-F\d]{1,2} ?$/', $line)) {
                        $line = StringHelpers::hexToAscii($line, ' ');
                    }
                    $new_descr .= $line;
                }
                $descr = trim($new_descr);
            }

            // Ricoh - TONERCurLevel
            if (empty($raw_toner)) {
                $supply_oid = ".1.3.6.1.4.1.367.3.2.1.2.24.1.1.5.$last_index";
                $raw_toner = SnmpQuery::context($context)->get($supply_oid)->value() ?: '0';
            }

            // Ricoh - TONERNameLocal
            if (empty($descr)) {
                $descr_oid = ".1.3.6.1.4.1.367.3.2.1.2.24.1.1.3.$last_index";
                $descr = SnmpQuery::context($context)->get($descr_oid)->value();
            }

            // trim part & serial number from devices that include it
            if (Str::contains($descr, ', PN')) {
                $descr = explode(', PN', (string) $descr)[0];
            }

            $capacity = self::getTonerCapacity($raw_capacity);
            $current = $this->getTonerLevel($raw_toner, $capacity);

            if (is_numeric($current)) {
                $levels->push(new PrinterSupply([
                    'supply_oid' => $supply_oid,
                    'supply_capacity_oid' => $capacity_oid,
                    'supply_index' => $last_index,
                    'supply_type' => $data['prtMarkerSuppliesType'] ?? 'markerSupply',
                    'supply_descr' => $descr,
                    'supply_capacity' => $capacity,
                    'supply_current' => $current,
                ]));
            }
        }

        return $levels;
    }

    /**
     * net-snmp prints prtInputName as text or as hex depending on its bytes, so a tray named "A4" looks like
     * the byte 0xA4. Strings are always requested as hex (-Ox), which net-snmp wraps every 16 bytes, and the
     * name is decoded here: it has no declared charset and some devices send a trailing null byte.
     *
     * @param  string[]  $contexts
     * @return Collection<int, PrinterSupply>
     */
    private function discoverSupplyPapers(array $contexts): Collection
    {
        $papers = new Collection();

        $tray_oids = [];
        foreach ($contexts as $context) {
            $tray_oids = SnmpQuery::options('-OQUXx')
                ->hideMib()
                ->enumStrings()
                ->context($context)
                ->walk([
                    'Printer-MIB::prtInputName',
                    'Printer-MIB::prtInputCurrentLevel',
                    'Printer-MIB::prtInputMaxCapacity',
                ])->valuesByIndex();

            if (! empty($tray_oids)) {
                break;
            }
        }

        foreach ($tray_oids as $index => $data) {
            if (! isset($data['prtInputName'], $data['prtInputCurrentLevel'], $data['prtInputMaxCapacity'])) {
                continue;
            }

            $last_index = substr((string) $index, strrpos((string) $index, '.') + 1);

            $name = (string) preg_replace('/\s+/', '', $data['prtInputName']);
            $descr = StringHelpers::isHex($name) ? (string) StringHelpers::inferEncoding(rtrim((string) hex2bin($name), "\0"), multiline: false) : $data['prtInputName'];

            $capacity = $data['prtInputMaxCapacity'];
            $current = $data['prtInputCurrentLevel'];

            if (! is_numeric($current) || $current == -2) {
                // capacity unsupported
                d_echo('Input Capacity unsupported', 'X');
                continue;
            }
            if ($current == -3) {
                // at least one piece of paper in tray
                $current = 50;
            }
            else {
                $current = Number::calculatePercent($current, $capacity);
            }

            $papers->push(new PrinterSupply([
                'supply_oid' => ".1.3.6.1.2.1.43.8.2.1.10.$index",
                'supply_capacity_oid' => ".1.3.6.1.2.1.43.8.2.1.9.$index",
                'supply_index' => $last_index,
                'supply_type' => 'input',
                'supply_descr' => $descr,
                'supply_capacity' => $capacity,
                'supply_current' => $current,
            ]));
        }

        return $papers;
    }

    /**
     * @param  string|null  $raw_value  The value returned from snmp
     * @param  int  $capacity  the normalized capacity
     * @return int|float|false the toner level as a percentage, false when unknown
     */
    private function getTonerLevel(?string $raw_value, int $capacity): int|float|false
    {
        // -3 means some toner is left
        if ($raw_value == '-3') {
            return 50;
        }

        // -2 means unknown
        if ($raw_value == '-2') {
            return false;
        }

        // -1 mean no restrictions
        if ($raw_value == '-1') {
            return 0;  // FIXME: is 0 what we should return?
        }

        // Non-standard snmp values
        if (in_array($this->getName(), ['ricoh', 'nrg', 'lanier'])) {
            if ($raw_value == '-100') {
                return 0;
            }
        }

        return Number::calculatePercent((int) $raw_value, $capacity, 0);
    }

    /**
     * @param  string  $raw_capacity  The value returned from snmp
     * @return int normalized capacity value
     */
    private static function getTonerCapacity(string $raw_capacity): int
    {
        // unknown or unrestricted capacity, assume 100
        if ($raw_capacity <= 0) {
            return 100;
        }

        return (int) $raw_capacity;
    }
}
