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
    public function discoverPoe(): Collection
    {
        // indexed by group.ifIndex
        return $this->pollPoe()->map(fn (PortPoe $poe, string $index) => $poe->fill([
            'port_id' => PortCache::getIdFromIfIndex(explode('.', $index)[1] ?? null, $this->getDevice()),
            'poe_index' => $index,
        ]))->values();
    }

    /**
     * The power draw is walked first, devices without it have no PoE.
     * Some devices do not answer the columns they lack, so the other columns stop at the first one that is not answered.
     *
     * @return Collection<int|string, PortPoe>
     */
    protected function pollMarvellPoe(string $mib): Collection
    {
        $response = SnmpQuery::walk("$mib::rlPethPsePortOutputPower");
        $response->throwIfConnectionError();
        if ($response->isEmpty()) {
            return new Collection;
        }

        $rows = $response->valuesByIndex();
        foreach ([
            "$mib::rlPethPsePortStatusDescription",
            "$mib::rlPethPsePortOperPowerLimit",
            "$mib::rlPethPsePortPowerLimit",
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable',
        ] as $oid) {
            $column = SnmpQuery::walk($oid);
            if ($column->hasConnectionError()) {
                break;
            }
            $column->valuesByIndex($rows);
        }

        return collect($rows)
            ->filter(fn (array $row): bool => isset($row["$mib::rlPethPsePortOutputPower"]))
            ->map(function (array $row) use ($mib): PortPoe {
                $limit = $row["$mib::rlPethPsePortOperPowerLimit"] ?? $row["$mib::rlPethPsePortPowerLimit"] ?? null;

                return new PortPoe([
                    'available' => $limit === null ? null : $limit / 1000,
                    'consumption' => $row["$mib::rlPethPsePortOutputPower"] / 1000,
                    'status' => $this->marvellPoeStatus($row["$mib::rlPethPsePortStatusDescription"] ?? ''),
                    'enabled' => match ($row['POWER-ETHERNET-MIB::pethPsePortAdminEnable'] ?? null) {
                        '1' => true,
                        '2' => false,
                        default => null,
                    },
                ]);
            });
    }

    /**
     * Such as "Port is on - valid capacitor/resistor detected" or "Port is off. Overload state"
     */
    private function marvellPoeStatus(string $description): ?PoeStatus
    {
        $description = strtolower($description);

        if ($description === '') {
            return null;
        }
        if (str_contains($description, 'overload')) {
            return PoeStatus::Overload;
        }
        if (str_contains($description, 'short')) {
            return PoeStatus::ShortCircuit;
        }
        if (str_contains($description, 'user setting')) {
            return PoeStatus::Disabled;
        }
        if (str_contains($description, 'detection is in process')) {
            return PoeStatus::WaitingForLoad;
        }
        if (str_starts_with($description, 'port is on')) {
            return PoeStatus::On;
        }
        if (str_starts_with($description, 'port is off')) {
            return PoeStatus::Off;
        }

        return PoeStatus::Unknown;
    }
}
