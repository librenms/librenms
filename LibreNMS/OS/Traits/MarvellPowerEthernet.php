<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Enum\PoeStatus;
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
            "$mib::rlPethPsePortStatusDescription",
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable',
        ])->throwIfConnectionError()->table(2);

        $power = new Collection;
        foreach ($rows as $ports) {
            foreach ($ports as $ifIndex => $row) {
                $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
                if ($portId !== null && isset($row["$mib::rlPethPsePortOutputPower"])) {
                    $limit = $row["$mib::rlPethPsePortOperPowerLimit"] ?? $row["$mib::rlPethPsePortPowerLimit"] ?? null;
                    // such as "Port is on - valid capacitor/resistor detected" or "Port is off. Overload state"
                    $description = strtolower($row["$mib::rlPethPsePortStatusDescription"] ?? '');
                    if ($description === '') {
                        $status = null;
                    } elseif (str_contains($description, 'overload')) {
                        $status = PoeStatus::Overload;
                    } elseif (str_contains($description, 'short')) {
                        $status = PoeStatus::ShortCircuit;
                    } elseif (str_contains($description, 'user setting')) {
                        $status = PoeStatus::Disabled;
                    } elseif (str_contains($description, 'detection is in process')) {
                        $status = PoeStatus::WaitingForLoad;
                    } elseif (str_starts_with($description, 'port is on')) {
                        $status = PoeStatus::On;
                    } elseif (str_starts_with($description, 'port is off')) {
                        $status = PoeStatus::Off;
                    } else {
                        $status = PoeStatus::Unknown;
                    }
                    $power->push(new PortPoe([
                        'port_id' => $portId,
                        'available' => $limit === null ? null : $limit / 1000,
                        'consumption' => $row["$mib::rlPethPsePortOutputPower"] / 1000,
                        'status' => $status,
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
