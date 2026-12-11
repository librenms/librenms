<?php

namespace LibreNMS\OS;

use App\Facades\LibrenmsConfig;
use Brick\Math\BigInteger;
use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use LibreNMS\Ports\PortSample;
use SnmpQuery;

class NokiaIsam extends Generic
{
    protected function discoverPortRows(): array
    {
        $rows = parent::discoverPortRows();
        $ihub = $this->ihubPortRows(['IF-MIB::ifDescr', 'IF-MIB::ifName', 'IF-MIB::ifAlias', 'IF-MIB::ifType', 'IF-MIB::ifOperStatus', 'IF-MIB::ifSpeed', 'IF-MIB::ifHighSpeed']);

        return $this->withCustomerAliases($this->mergeIhubPorts($rows, $ihub));
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $rows = parent::pollPortRows($ports, $selected);
        $rows = $this->withCustomerAliases($this->mergeIhubPorts($rows, $this->ihubPortRows($this->ihubPollingOids())));
        foreach ($rows as &$row) {
            foreach ($row as $field => &$value) {
                if (str_starts_with($field, 'ifHC') && is_string($value) && preg_match('/^(?:[0-9a-f]{2} )+[0-9a-f]{2}$/i', $value)) {
                    $value = (string) BigInteger::fromBase(str_replace(' ', '', $value), 16);
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<array-key, array<string, mixed>>  $ihub
     * @return array<int, array<string, mixed>>
     */
    private function mergeIhubPorts(array $rows, array $ihub): array
    {
        foreach ($ihub as $index => $values) {
            if (! ctype_digit((string) $index)) {
                continue;
            }

            $fields = [];
            foreach ($values as $oid => $value) {
                $fields[str_starts_with($oid, 'IF-MIB::') ? substr($oid, 8) : $oid] = $value;
            }
            $rows[$index] = $fields + ($rows[$index] ?? []);
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function withCustomerAliases(array $rows): array
    {
        $aliases = SnmpQuery::walk('ITF-MIB-EXT::asamIfExtCustomerId')->throwIfFailed()->valuesByIndex();
        foreach ($rows as $index => &$row) {
            $alias = $aliases[$index]['ITF-MIB-EXT::asamIfExtCustomerId'] ?? null;
            if ($alias !== null) {
                $row['ifAlias'] = $alias;
            }
        }

        return $rows;
    }

    /**
     * Some ISAMs expose no ihub context.
     *
     * @param  array<int, string>  $oids
     * @return array<array-key, array<string, mixed>>
     */
    private function ihubPortRows(array $oids): array
    {
        $context = SnmpQuery::context('ihub')->enumStrings()->walk($oids);
        if ($context->hasConnectionError() || $context->exitCode !== 0) {
            return [];
        }

        return $context->valuesByIndex();
    }

    /** @return list<string> */
    private function ihubPollingOids(): array
    {
        $device = $this->getDevice();
        $brokenHardware = (array) LibrenmsConfig::getOsSetting($device->os, 'ports.ifXTable.broken_hardware', []);
        $brokenIfX = array_any($brokenHardware, fn ($model) => strcasecmp($model, $device->hardware ?? '') === 0);
        $columns = ['ifName', 'ifDescr', 'ifAlias', 'ifOperStatus', 'ifAdminStatus', 'ifLastChange', 'ifSpeed', ...PortSample::COUNTERS];
        if (! $brokenIfX && $device->polling()->snmp()->version !== 'v1') {
            array_push($columns, 'ifHighSpeed', ...array_values(IfMibRow::HIGH_CAPACITY_COUNTERS));
        }
        $excluded = (array) LibrenmsConfig::getOsSetting($device->os, 'ports.ifXTable.unsupported_columns', []);

        return array_values(array_map(fn (string $column) => "IF-MIB::$column", array_diff($columns, $excluded)));
    }
}
