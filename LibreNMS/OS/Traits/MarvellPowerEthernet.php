<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use App\Models\Port;
use App\Models\PortPoe;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Exceptions\SnmpConnectionException;
use SnmpQuery;

trait MarvellPowerEthernet
{
    abstract protected function marvellPoeMib(): string;

    /** @return Collection<int, PortPoe> */
    public function discoverPoe(): Collection
    {
        $data = new SnmpResponse;
        $supported = [];
        $failed = [];
        $query = SnmpQuery::mibs([$this->marvellPoeMib(), 'POWER-ETHERNET-MIB'], append: false)->hideMib();

        foreach ($this->marvellPoeColumns() as $column) {
            $response = $query->walk($column);
            if ($response->hasConnectionError()) {
                Log::info("PoE discovery could not read $column");
                $failed[] = $column;
                continue;
            }

            Log::info(sprintf('PoE discovery found %d entries for %s', count($response->values()), $column));
            if (! $response->isEmpty()) {
                $supported[] = $column;
                $data = $data->append($response);
            }
        }

        $ports = $this->marvellPoeReadings($data);
        if ($ports->isNotEmpty()) {
            $this->getDevice()->setAttrib('marvell_poe_columns', implode(',', $supported));
        } else {
            $this->getDevice()->forgetAttrib('marvell_poe_columns');
            if ($failed !== []) {
                throw new SnmpConnectionException(implode(', ', $failed));
            }
        }

        return $ports;
    }

    /** @return Collection<int, PortPoe> */
    public function pollPoe(): Collection
    {
        $supported = Str::of($this->getDevice()->getAttrib('marvell_poe_columns', ''))->explode(',')
            ->map(fn (string $column) => Str::after($column, '::'));
        $columns = collect($this->marvellPoeColumns())->values()->intersect($supported);
        if ($columns->isEmpty()) {
            return new Collection;
        }

        $query = SnmpQuery::mibs([$this->marvellPoeMib(), 'POWER-ETHERNET-MIB'], append: false)->hideMib();
        $data = new SnmpResponse;
        foreach ($columns as $column) {
            $data = $data->append($query->walk($column)->throwIfConnectionError());
        }

        return $this->marvellPoeReadings($data);
    }

    /** @return array{consumption: string, operating_limit: string, configured_limit: string, status: string, enabled: string} */
    private function marvellPoeColumns(): array
    {
        return [
            'consumption' => 'rlPethPsePortOutputPower',
            'operating_limit' => 'rlPethPsePortOperPowerLimit',
            'configured_limit' => 'rlPethPsePortPowerLimit',
            'status' => 'rlPethPsePortStatusDescription',
            'enabled' => 'pethPsePortAdminEnable',
        ];
    }

    /** @return Collection<int, PortPoe> */
    private function marvellPoeReadings(SnmpResponse $data): Collection
    {
        $columns = $this->marvellPoeColumns();
        $enabled = $columns['enabled'];
        $device = $this->getDevice();
        $portsByName = null;

        return $data->mapTable(function (array $row, string $group, ?string $index = null) use ($columns, $enabled, $device, &$portsByName): ?PortPoe {
            if ($index === null) {
                return null;
            }

            $portId = null;
            if (array_diff_key($row, [$enabled => true]) !== []) {
                $portId = PortCache::getIdFromIfIndex($index, $device);
            }

            if ($portId === null && isset($row[$enabled])) {
                // The standard table uses group and port numbers, which may differ from ifIndex.
                $portsByName ??= $device->ports->mapWithKeys(function (Port $port) {
                    return preg_match('#^[a-z]+ethernet(\d+)/0/(\d+)$#i', (string) $port->ifDescr, $matches)
                        ? [$matches[1] . '.' . $matches[2] => $port->port_id]
                        : [];
                });
                $portId = $portsByName->get("$group.$index");
            }

            if ($portId === null) {
                return null;
            }

            $consumption = $row[$columns['consumption']] ?? null;
            $limit = $row[$columns['operating_limit']] ?? $row[$columns['configured_limit']] ?? null;

            return new PortPoe([
                'port_id' => $portId,
                'consumption' => is_numeric($consumption) ? $consumption / 1000 : null,
                'available' => is_numeric($limit) ? $limit / 1000 : null,
                'enabled' => match ($row[$enabled] ?? null) {
                    '1' => true,
                    '2' => false,
                    default => null,
                },
                'status' => $this->marvellPoeStatus($row[$columns['status']] ?? ''),
            ]);
        })->filter()->groupBy('port_id')->map(function (Collection $rows): PortPoe {
            // Vendor columns are walked first. A standard row can supply the enable state at a different index.
            $reading = $rows->firstOrFail();
            $reading->enabled ??= $rows->firstWhere('enabled', '!==', null)?->enabled;

            return $reading;
        })->values();
    }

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
