<?php

namespace LibreNMS\OS;

use SnmpQuery;

class NokiaIsam extends Generic
{
    public function discoverPorts(): array
    {
        $ports = parent::discoverPorts();
        $ihub = SnmpQuery::context('ihub')->enumStrings()
            ->walk(['IF-MIB::ifDescr', 'IF-MIB::ifName', 'IF-MIB::ifAlias', 'IF-MIB::ifType', 'IF-MIB::ifOperStatus', 'IF-MIB::ifSpeed', 'IF-MIB::ifHighSpeed'])->throwIfFailed()->valuesByIndex();

        return $this->withCustomerAliases($this->portRowsFromIndexes(array_replace_recursive(array_column($ports, null, 'ifIndex'), $ihub)));
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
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
        $ihub = $this->ihubPortRows($this->ifMibOids([...self::PORT_IDENTITY_COLUMNS, ...$this->portMetricColumns()]));
        $ports = $this->portRowsFromIndexes(array_replace_recursive(array_column($ports, null, 'ifIndex'), $ihub ?? []));
        $ports = $this->withCustomerAliases($ports);
        foreach ($ports as &$port) {
            foreach ($port as $field => &$value) {
                if (str_starts_with($field, 'ifHC') && preg_match('/^(?:[0-9a-f]{2} )+[0-9a-f]{2}$/i', $value)) {
                    $value = (string) \Brick\Math\BigInteger::fromBase(str_replace(' ', '', $value), 16);
                }
            }
        }

        return $this->samplesForKnownPorts($ports, $knownPorts);
    }
}
