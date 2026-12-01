<?php

namespace LibreNMS\OS\Traits;

use App\Facades\LibrenmsConfig;
use App\Models\Port;
use LibreNMS\Ports\PortMeasurement;
use SnmpQuery;

trait IfMib
{
    protected const array PORT_IDENTITY_COLUMNS = ['ifName', 'ifDescr', 'ifAlias'];

    /** @return list<array{ifIndex: int, ...<string, mixed>}> */
    public function discoverPorts(): array
    {
        return array_values($this->transformPortRows($this->readIfMibInventory()));
    }

    /** @return list<string> */
    protected function portDiscoveryOids(): array
    {
        return ['Q-BRIDGE-MIB::dot1qPvid', 'EtherLike-MIB::dot3StatsDuplexStatus'];
    }

    /** @return list<array{ifIndex: int, ...<string, mixed>}> */
    private function readIfMibInventory(): array
    {
        $ifX = $this->hasBrokenIfXEntry()
            ? ['ifName', 'ifAlias', 'ifConnectorPresent', 'ifInMulticastPkts', 'ifOutMulticastPkts', 'ifInBroadcastPkts', 'ifOutBroadcastPkts']
            : ['ifXTable'];
        $rows = SnmpQuery::enumStrings()
            ->walk([...$this->ifMibOids(['ifTable', ...$ifX]), ...$this->portDiscoveryOids()])->throwIfFailed()->valuesByIndex();
        $available = [];
        $bridgeIndexes = null;
        foreach ($rows as $bridgePort => $row) {
            $available += $row;
            if (isset($row['Q-BRIDGE-MIB::dot1qPvid'])) {
                $bridgeIndexes ??= $this->bridgePortIfIndexes();
                $index = $bridgeIndexes[$bridgePort] ?? $bridgePort;
                if (isset($rows[$index])) {
                    $rows[$index]['ifVlan'] = $row['Q-BRIDGE-MIB::dot1qPvid'];
                }
            }
        }
        // A counter may only exist on a subset of interfaces.
        $supported = implode(',', array_filter($this->portMetricColumns(), fn (string $field) => isset($available["IF-MIB::$field"])));
        $device = $this->getDevice();
        if ($supported !== '' && $supported !== $device->getAttrib('ports_if_mib_columns')) {
            $device->setAttrib('ports_if_mib_columns', $supported);
        }

        return $this->portRowsFromIndexes($rows);
    }

    public function pollPorts(array $ports, bool $selected): array
    {
        if ($ports === []) {
            return [];
        }

        return $this->samplesForKnownPorts($this->transformPortRows($this->readIfMibSamples($ports, $selected)), $ports);
    }

    /**
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $rows
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    protected function transformPortRows(array $rows): array
    {
        return $rows;
    }

    /**
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $rows
     * @param  list<Port>  $ports
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    final protected function samplesForKnownPorts(array $rows, array $ports): array
    {
        $knownIndexes = array_fill_keys(array_column($ports, 'ifIndex'), true);

        return array_values(array_filter(
            $rows,
            fn ($row) => isset($knownIndexes[$row['ifIndex']]),
        ));
    }

    /**
     * @param  list<Port>  $knownPorts
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    private function readIfMibSamples(array $knownPorts, bool $selected): array
    {
        $knownPorts = array_column($knownPorts, null, 'ifIndex');
        $extraOids = $this->portPollingOids($selected);
        $stored = $this->getDevice()->getAttrib('ports_if_mib_columns');
        $columns = $this->portMetricColumns();
        if ($stored) {
            $columns = array_intersect($columns, explode(',', $stored));
        }
        $rows = $selected
            ? $this->selectedPortData($knownPorts, $columns, $extraOids)
            : $this->regularPortData(array_keys($knownPorts), [...self::PORT_IDENTITY_COLUMNS, ...$columns], $extraOids, (bool) $stored);
        $rows = array_intersect_key($rows, $knownPorts);
        foreach ($rows as $index => &$row) {
            $row += $knownPorts[$index]->only('ifType');
        }

        return $this->portRowsFromIndexes($rows);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    protected function portRowsFromIndexes(array $rows): array
    {
        $ports = [];
        foreach ($rows as $index => $row) {
            if (ctype_digit((string) $index)) {
                $fields = ['ifIndex' => (int) $index];
                foreach ($row as $oid => $value) {
                    $field = str_starts_with($oid, 'IF-MIB::') ? substr($oid, 8) : $oid;
                    if ($field !== 'ifIndex') {
                        $fields[$field] = $value;
                    }
                }
                $ports[] = $fields;
            }
        }

        return $ports;
    }

    private function hasBrokenIfXEntry(): bool
    {
        $hardware = strtolower($this->getDevice()->hardware ?? '');

        return in_array($hardware, array_map(strtolower(...), (array) LibrenmsConfig::getOsSetting($this->getName(), 'bad_ifXEntry', [])), true);
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $columns
     * @return array<TKey, string>
     */
    protected function ifMibOids(array $columns): array
    {
        return array_map(fn ($field) => "IF-MIB::$field", $columns);
    }

    /** @return array<int, string> */
    protected function portMetricColumns(): array
    {
        $columns = ['ifOperStatus', 'ifAdminStatus', 'ifLastChange', ...PortMeasurement::COUNTERS];
        if ($this->hasBrokenIfXEntry() || $this->getDevice()->polling()->snmp()->version === 'v1') {
            return $columns;
        }

        return [...$columns, ...array_values(PortMeasurement::HIGH_CAPACITY_COUNTERS)];
    }

    /**
     * @param  list<int>  $indexes
     * @param  list<string>  $columns
     * @param  list<string>  $extraOids
     * @return array<array-key, array<string, mixed>>
     */
    private function regularPortData(array $indexes, array $columns, array $extraOids, bool $columnsDiscovered): array
    {
        $snmp = $this->getDevice()->polling()->snmp();
        $query = SnmpQuery::enumStrings();
        if ($columnsDiscovered && (count($indexes) === 1 || ($snmp->version === 'v1' && count($indexes) <= $snmp->maxOid))) {
            $rows = $this->getPortColumns($indexes, $this->ifMibOids($columns));
            if ($extraOids) {
                $query->walk($extraOids)->throwIfFailed()->valuesByIndex($rows);
            }

            return $rows;
        }

        // Prefer the 64-bit column when the device supports both widths.
        $fallbacks = array_intersect(PortMeasurement::HIGH_CAPACITY_COUNTERS, $columns);
        $fallbacks = array_intersect_key($fallbacks, array_flip($columns));
        $primary = array_diff($columns, array_keys($fallbacks));
        $rows = $query->walk([...$this->ifMibOids($primary), ...$extraOids])->throwIfFailed()->valuesByIndex();
        // A device may implement 64-bit counters on only some of its interfaces.
        $fallback = [];
        foreach ($fallbacks as $field => $hc) {
            if (array_any($indexes, fn ($index) => ! ctype_digit((string) ($rows[$index]["IF-MIB::$hc"] ?? '')))) {
                $fallback[] = $field;
            }
        }

        if ($fallback) {
            $query->walk($this->ifMibOids($fallback))->throwIfFailed()->valuesByIndex($rows);
        }

        return $rows;
    }

    /**
     * @param  array<int, Port>  $selected
     * @param  array<int, string>  $columns
     * @param  list<string>  $extraOids
     * @return array<array-key, array<string, mixed>>
     */
    private function selectedPortData(array $selected, array $columns, array $extraOids): array
    {
        $linkFields = ['ifOperStatus', 'ifAdminStatus'];
        if (in_array('ifLastChange', $columns, true)) {
            $linkFields[] = 'ifLastChange';
        }
        $rows = $this->getPortColumns(array_keys($selected), $this->ifMibOids([...$linkFields, ...self::PORT_IDENTITY_COLUMNS]));
        $active = [];
        foreach ($selected as $index => $port) {
            $row = $rows[$index] ?? [];
            $admin = $row['IF-MIB::ifAdminStatus'] ?? null;
            $oper = $row['IF-MIB::ifOperStatus'] ?? null;
            $adminStillDown = $admin === 'down' && $admin === $port->getRawOriginal('ifAdminStatus');
            $operStillDown = in_array($oper, ['down', 'lowerLayerDown'], true) && $oper === $port->getRawOriginal('ifOperStatus');
            if ($port->poll_time && ($adminStillDown || $operStillDown)) {
                $rows[$index]['skipCounters'] = true;
            } else {
                $active[] = $index;
            }
        }
        if (! $active) {
            return $rows;
        }
        $fields = array_diff($columns, $linkFields);
        $details = $this->getPortColumns($active, [...$this->ifMibOids($fields), ...$extraOids]);

        return array_replace_recursive($rows, $details);
    }

    /**
     * @param  list<int>  $indexes
     * @param  array<array-key, string>  $columns
     * @return array<array-key, array<string, mixed>>
     */
    private function getPortColumns(array $indexes, array $columns): array
    {
        $rows = [];
        if (! $columns) {
            return $rows;
        }
        $query = SnmpQuery::enumStrings();
        // Bound response aggregation as well as the number of OIDs in each SNMP packet.
        foreach (array_chunk($indexes, 16) as $chunk) {
            $oids = [];
            foreach ($chunk as $index) {
                foreach ($columns as $column) {
                    $oids[] = "$column.$index";
                }
            }
            $query->get($oids)->throwIfConnectionError()->valuesByIndex($rows);
        }

        return $rows;
    }

    /** @return list<string> */
    protected function portPollingOids(bool $selected): array
    {
        return [];
    }

    /**
     * Map available vendor columns to IF-MIB names, retaining genuine zeroes.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $columns
     * @return array<string, mixed>
     */
    protected function mapPortFields(array $row, array $columns): array
    {
        $fields = [];
        foreach ($columns as $field => $column) {
            if (isset($row[$column])) {
                $fields[$field] = $row[$column];
            }
        }

        return $fields;
    }
}
