<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use LibreNMS\OS\Traits\MarvellPowerEthernet;

class LinksysSs extends OS implements PoeDiscovery, PoePolling
{
    use MarvellPowerEthernet;

    /**
     * @return Collection<int|string, PortPoe>
     */
    public function pollPoe(): Collection
    {
        return $this->pollMarvellPoe('LINKSYS-POE-MIB');
    }
}
