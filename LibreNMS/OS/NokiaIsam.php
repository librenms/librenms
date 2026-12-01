<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortInventory;

class NokiaIsam extends Generic
{
    public function discoverPorts(): PortInventory
    {
        $inventory = parent::discoverPorts();
        $ihub = $this->ihubPortRows(['IF-MIB::ifDescr', 'IF-MIB::ifName', 'IF-MIB::ifAlias', 'IF-MIB::ifType', 'IF-MIB::ifOperStatus', 'IF-MIB::ifSpeed', 'IF-MIB::ifHighSpeed']);
        $ports = array_replace_recursive($inventory->rows, $ihub ?? []);

        return new PortInventory($this->withCustomerAliases($ports), $inventory->complete && ! empty($ihub), $this->portAssociationMode());
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function withCustomerAliases(array $ports): array
    {
        foreach ($this->portTable('ITF-MIB-EXT::asamIfExtCustomerId') as $index => $row) {
            if (isset($ports[$index])) {
                $ports[$index]['ifAlias'] = $row['asamIfExtCustomerId'];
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
        // Some ISAMs expose no ihub context. Its absence must not retire previously seen ports.
        $context = \SnmpQuery::context('ihub')->hideMib()->enumStrings()->walk($oids);
        if ($context->hasConnectionError() || $context->exitCode !== 0) {
            return null;
        }

        return $context->valuesByIndex();
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $ports = parent::pollPortRows($knownPorts, $selected);
        $ihub = $this->ihubPortRows($this->ifMibOids([...$this->portIdentityColumns(), ...$this->portMetricColumns()]));
        $ports = array_replace_recursive($ports, $ihub ?? []);
        if ($this->portAssociationMode() === 'ifAlias') {
            $ports = $this->withCustomerAliases($ports);
        }
        foreach ($ports as &$port) {
            foreach ($port as $field => &$value) {
                if (str_starts_with($field, 'ifHC') && preg_match('/^(?:[0-9a-f]{2} )+[0-9a-f]{2}$/i', $value)) {
                    $value = (string) \Brick\Math\BigInteger::fromBase(str_replace(' ', '', $value), 16);
                }
            }
        }

        return $ports;
    }
}
