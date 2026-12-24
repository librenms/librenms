<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Models\Mempool;
use Illuminate\Support\Collection;
use LibreNMS\OS;

class SonusSbc extends OS
{
    /**
     * Older models have no Sonus memory table, only HOST-RESOURCES-MIB
     *
     * @return Collection<int, Mempool>
     */
    public function discoverMempools(): Collection
    {
        $mempools = $this->discoverYamlMempools();

        return $mempools->isNotEmpty() ? $mempools : $this->discoverHrMempools();
    }
}
