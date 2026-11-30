<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use App\Models\PortPoe;
use Illuminate\Support\Collection;
use SnmpQuery;

trait MarvellPowerEthernet
{
    /**
     * @return Collection<int, PortPoe>
     */
    protected function pollMarvellPoe(string $mib): Collection
    {
        $rows = SnmpQuery::walk([
            "$mib::rlPethPsePortOutputPower",
            "$mib::rlPethPsePortOperPowerLimit",
            "$mib::rlPethPsePortPowerLimit",
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable',
        ])->throwIfConnectionError()->table(2);

        $power = new Collection;
        foreach ($rows as $ports) {
            foreach ($ports as $ifIndex => $row) {
                $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
                if ($portId !== null && isset($row["$mib::rlPethPsePortOutputPower"])) {
                    $limit = $row["$mib::rlPethPsePortOperPowerLimit"] ?? $row["$mib::rlPethPsePortPowerLimit"] ?? null;
                    $power->push(new PortPoe([
                        'port_id' => $portId,
                        'available' => $limit === null ? null : $limit / 1000,
                        'consumption' => $row["$mib::rlPethPsePortOutputPower"] / 1000,
                        'enabled' => match ($row['POWER-ETHERNET-MIB::pethPsePortAdminEnable'] ?? null) {
                            '1' => true,
                            '2' => false,
                            default => null,
                        },
                    ]));
                }
            }
        }

        return $power;
    }
}
