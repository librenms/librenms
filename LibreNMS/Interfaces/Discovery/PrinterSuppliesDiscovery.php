<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use App\Models\PrinterSupply;
use Illuminate\Support\Collection;

interface PrinterSuppliesDiscovery
{
    /**
     * Discover the supplies and paper trays (supply_type input) with their current level in percent.
     *
     * @return Collection<int, PrinterSupply>
     */
    public function discoverPrinterSupplies(): Collection;
}
