<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces;

use App\Models\PrinterSupply;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface PrinterSuppliesLevels
{
    /**
     * Levels in percent the device reports outside of Printer-MIB, for discovery and polling.
     * Supplies that are not returned keep their Printer-MIB level.
     *
     * @param  Collection<int, PrinterSupply>  $supplies
     * @return array<string, float> keyed by the composite key of the supply
     *
     * @throws SnmpConnectionException when the device did not answer, existing supplies are kept
     */
    public function getPrinterSuppliesLevels(Collection $supplies): array;
}
