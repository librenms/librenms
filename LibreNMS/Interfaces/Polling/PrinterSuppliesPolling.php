<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling;

use App\Models\PrinterSupply;
use Illuminate\Support\Collection;

interface PrinterSuppliesPolling
{
    /**
     * Set supply_current, in percent, on the discovered supplies and paper trays.
     *
     * @param  Collection<int, PrinterSupply>  $supplies
     * @return Collection<int, PrinterSupply> the supplies that were read, the others keep their last level
     */
    public function pollPrinterSupplies(Collection $supplies): Collection;
}
