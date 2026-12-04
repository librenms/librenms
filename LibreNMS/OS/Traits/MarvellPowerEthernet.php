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
        $device = $this->getDevice();
        $data = new SnmpResponse;
        $supported = [];
        $failed = [];
        $query = SnmpQuery::mibs([$this->marvellPoeMib(), 'POWER-ETHERNET-MIB'], append: false)->hideMib();

        foreach ($this->marvellPoeColumns() as $column) {
            $response = $query->walk($column);
            $data = $data->append($response);

            if ($response->hasConnectionError() || $response->getExitCode() !== 0) {
                Log::info("PoE discovery could not read $column");
                $failed[] = $column;
            } elseif (! $response->isEmpty()) {
                $supported[] = $column;
            }
        }

        $ports = $this->marvellPoeReadings($data);
        if ($ports->isEmpty() && $failed !== []) {
            $data->throwIfConnectionError();

            throw new SnmpConnectionException(implode(', ', $failed));
        }

        if ($ports->isNotEmpty() && $supported !== []) {
            $device->setAttrib('marvell_poe_columns', implode(',', $supported));
        } elseif ($failed === []) {
            $device->forgetAttrib('marvell_poe_columns');
        }

        if ($failed === []) {
            return $ports;
        }

        // Keep previously discovered ports when some of the walks failed.
        $existing = $device->portsPoe()->get()->keyBy('port_id');

        return $ports->keyBy('port_id')->union($existing)->values();
    }

    /** @return Collection<int, PortPoe> */
    public function pollPoe(): Collection
    {
        $supported = Str::of($this->getDevice()->getAttrib('marvell_poe_columns', ''))->explode(',')
            ->map(fn (string $column) => Str::after($column, '::'));
        $columns = collect($this->marvellPoeColumns())->intersect($supported);
        if ($columns->isEmpty()) {
            return new Collection;
        }

        // Power draw or port state can stand on its own. A limit is required only when it is all the device reports.
        $required = $columns->first(fn (string $column) => in_array($column, [
            'rlPethPsePortOutputPower',
            'rlPethPsePortStatusDescription',
            'pethPsePortAdminEnable',
        ], true), $columns->first());

        $query = SnmpQuery::mibs([$this->marvellPoeMib(), 'POWER-ETHERNET-MIB'], append: false)->hideMib();
        $data = new SnmpResponse;
        foreach ($columns as $column) {
            $response = $query->walk($column);
            if ($column === $required) {
                $response->throwIfConnectionError();
            }
            $data = $data->append($response);
        }

        return $this->marvellPoeReadings($data);
    }

    /** @return list<string> */
    private function marvellPoeColumns(): array
    {
        return [
            'rlPethPsePortOutputPower',
            'rlPethPsePortOperPowerLimit',
            'rlPethPsePortPowerLimit',
            'rlPethPsePortStatusDescription',
            'pethPsePortAdminEnable',
        ];
    }

    /** @return Collection<int, PortPoe> */
    private function marvellPoeReadings(SnmpResponse $data): Collection
    {
        $device = $this->getDevice();
        $portsByPoeIndex = new Collection;
        if ($data->pluck('pethPsePortAdminEnable') !== []) {
            // The standard table uses group and port numbers, which may differ from ifIndex.
            $portsByPoeIndex = $device->ports->mapWithKeys(fn (Port $port) => preg_match('#^[a-z]+ethernet(\d+)/0/(\d+)$#i', (string) $port->ifDescr, $matches)
                ? [$matches[1] . '.' . $matches[2] => $port->port_id]
                : []);
        }

        $ports = $data->mapTable(function (array $row, string $group, ?string $index = null) use ($device, $portsByPoeIndex): ?PortPoe {
            if ($index === null) {
                return null;
            }

            $portId = null;
            if (array_diff_key($row, ['pethPsePortAdminEnable' => true]) !== []) {
                $portId = PortCache::getIdFromIfIndex($index, $device);
            }

            if ($portId === null && isset($row['pethPsePortAdminEnable'])) {
                $portId = $portsByPoeIndex->get("$group.$index");
            }

            if ($portId === null) {
                return null;
            }

            $consumption = $row['rlPethPsePortOutputPower'] ?? null;
            $limit = $row['rlPethPsePortOperPowerLimit'] ?? $row['rlPethPsePortPowerLimit'] ?? null;

            return new PortPoe([
                'port_id' => $portId,
                'consumption' => is_numeric($consumption) ? $consumption / 1000 : null,
                'available' => is_numeric($limit) ? $limit / 1000 : null,
                'enabled' => match ($row['pethPsePortAdminEnable'] ?? null) {
                    '1' => true,
                    '2' => false,
                    default => null,
                },
                'status' => $this->marvellPoeStatus($row['rlPethPsePortStatusDescription'] ?? ''),
            ]);
        })->filter();

        // Vendor columns are walked first. A standard row can supply the enable state at a different index.
        return $ports->groupBy('port_id')->map(function (Collection $rows): PortPoe {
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
