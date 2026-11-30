<?php

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use SnmpQuery;

class LinksysSs extends OS implements PoePolling
{
    /**
     * @return Collection<int, PortPoe>
     */
    public function pollPoe(): Collection
    {
        $supplies = SnmpQuery::walk([
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable',
            'LINKSYS-POE-MIB::rlPethPsePortPowerLimit',
            'LINKSYS-POE-MIB::rlPethPsePortOutputPower',
        ])->throwIfConnectionError()->valuesByIndex();

        $power = new Collection;
        foreach ($supplies as $index => $supply) {
            $port_id = PortCache::getIdFromIfIndex(explode('.', (string) $index)[1] ?? null, $this->getDevice());
            if ($port_id && isset($supply['POWER-ETHERNET-MIB::pethPsePortAdminEnable'])) {
                $power->push(new PortPoe([
                    'port_id' => $port_id,
                    'available' => isset($supply['LINKSYS-POE-MIB::rlPethPsePortPowerLimit']) ? $supply['LINKSYS-POE-MIB::rlPethPsePortPowerLimit'] / 1000 : null,
                    'consumption' => isset($supply['LINKSYS-POE-MIB::rlPethPsePortOutputPower']) ? $supply['LINKSYS-POE-MIB::rlPethPsePortOutputPower'] / 1000 : null,
                    'enabled' => match ($supply['POWER-ETHERNET-MIB::pethPsePortAdminEnable']) {
                        '1' => true,
                        '2' => false,
                        default => null,
                    },
                ]));
            }
        }

        return $power;
    }
}
