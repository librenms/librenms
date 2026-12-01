<?php

namespace LibreNMS\OS;

use App\Facades\LibrenmsConfig;
use LibreNMS\Ports\PortMeasurement;
use LibreNMS\Ports\PortRows;
use SnmpQuery;

class NokiaIsam extends Generic
{
    public function discoverPorts(): array
    {
        $ports = parent::discoverPorts();
        $ihub = SnmpQuery::context('ihub')->enumStrings()
            ->walk(['IF-MIB::ifDescr', 'IF-MIB::ifName', 'IF-MIB::ifAlias', 'IF-MIB::ifType', 'IF-MIB::ifOperStatus', 'IF-MIB::ifSpeed', 'IF-MIB::ifHighSpeed'])->throwIfFailed()->valuesByIndex();

        return $this->withCustomerAliases($this->mergeIhubPorts($ports, $ihub));
    }

    /**
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $ports
     * @param  array<array-key, array<string, mixed>>  $ihub
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    private function mergeIhubPorts(array $ports, array $ihub): array
    {
        $ports = array_column($ports, null, 'ifIndex');
        foreach ($ihub as $index => $row) {
            if (! ctype_digit((string) $index)) {
                continue;
            }

            $fields = [];
            foreach ($row as $oid => $value) {
                $field = str_starts_with($oid, 'IF-MIB::') ? substr($oid, 8) : $oid;
                $fields[$field] = $value;
            }
            $ports[$index] = ['ifIndex' => (int) $index] + $fields + ($ports[$index] ?? []);
        }

        return array_values($ports);
    }

    /**
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $ports
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    private function withCustomerAliases(array $ports): array
    {
        $rows = SnmpQuery::walk('ITF-MIB-EXT::asamIfExtCustomerId')->throwIfFailed()->valuesByIndex();
        foreach ($ports as &$port) {
            $alias = $rows[$port['ifIndex']]['ITF-MIB-EXT::asamIfExtCustomerId'] ?? null;
            if ($alias !== null) {
                $port['ifAlias'] = $alias;
            }
        }

        return $ports;
    }

    /**
     * @param  array<int, string>  $oids
     * @return array<array-key, array<string, mixed>>|null
     */
    private function ihubPortRows(array $oids): ?array
    {
        // Some ISAMs expose no ihub context.
        $context = SnmpQuery::context('ihub')->enumStrings()->walk($oids);
        if ($context->hasConnectionError() || $context->exitCode !== 0) {
            return null;
        }

        return $context->valuesByIndex();
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        $ports = parent::pollPorts($knownPorts, $selected);
        $ihub = $this->ihubPortRows($this->ihubPollingOids());
        $ports = $this->withCustomerAliases($this->mergeIhubPorts($ports, $ihub ?? []));
        foreach ($ports as &$port) {
            foreach ($port as $field => &$value) {
                if (str_starts_with($field, 'ifHC') && is_string($value) && preg_match('/^(?:[0-9a-f]{2} )+[0-9a-f]{2}$/i', $value)) {
                    $value = (string) \Brick\Math\BigInteger::fromBase(str_replace(' ', '', $value), 16);
                }
            }
        }

        return PortRows::forKnownPorts($ports, $knownPorts);
    }

    /** @return list<string> */
    private function ihubPollingOids(): array
    {
        $device = $this->getDevice();
        $setting = LibrenmsConfig::getOsSetting($device->os, 'bad_ifXEntry');
        $exclusions = array_filter((array) $setting, is_string(...));
        $brokenIfX = $setting === true || in_array(strtolower($device->hardware ?? ''), array_map(strtolower(...), $exclusions), true);
        $columns = ['ifName', 'ifDescr', 'ifAlias', 'ifOperStatus', 'ifAdminStatus', 'ifLastChange', ...PortMeasurement::COUNTERS];
        if (! $brokenIfX && $device->polling()->snmp()->version !== 'v1') {
            array_push($columns, ...array_values(PortMeasurement::HIGH_CAPACITY_COUNTERS));
        }

        $oids = array_map(fn (string $column) => "IF-MIB::$column", $columns);
        if ($brokenIfX) {
            return $oids;
        }

        $excludedOids = array_map(fn (string $field) => str_starts_with($field, 'IF-MIB::') ? $field : "IF-MIB::$field", $exclusions);

        return array_values(array_diff($oids, $excludedOids));
    }
}
