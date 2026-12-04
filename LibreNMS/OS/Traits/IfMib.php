<?php

namespace LibreNMS\OS\Traits;

use App\Facades\LibrenmsConfig;
use App\Models\Port;
use LibreNMS\Ports\PortMeasurement;
use LibreNMS\Ports\PortRows;
use SnmpQuery;

trait IfMib
{
    private const array IDENTITY_COLUMNS = ['ifName', 'ifDescr', 'ifAlias'];

    private const array IF_X_FIELDS = [
        'ifName', 'ifInMulticastPkts', 'ifInBroadcastPkts', 'ifOutMulticastPkts', 'ifOutBroadcastPkts',
        'ifHCInOctets', 'ifHCInUcastPkts', 'ifHCInMulticastPkts', 'ifHCInBroadcastPkts',
        'ifHCOutOctets', 'ifHCOutUcastPkts', 'ifHCOutMulticastPkts', 'ifHCOutBroadcastPkts',
        'ifLinkUpDownTrapEnable', 'ifHighSpeed', 'ifPromiscuousMode', 'ifConnectorPresent', 'ifAlias', 'ifCounterDiscontinuityTime',
    ];

    /** @return list<array{ifIndex: int, ...<string, mixed>}> */
    public function discoverPorts(): array
    {
        return array_values($this->transformPortRows($this->readIfMibInventory()));
    }

    public function pollPorts(array $ports, bool $selected): array
    {
        if ($ports === []) {
            return [];
        }

        return PortRows::forKnownPorts($this->transformPortRows($this->readIfMibSamples($ports, $selected)), $ports);
    }

    /**
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $rows
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    protected function transformPortRows(array $rows): array
    {
        return $rows;
    }

    /** @return list<string> */
    private function excludedIfXFields(): array
    {
        $device = $this->getDevice();
        $setting = LibrenmsConfig::getOsSetting($device->os, 'bad_ifXEntry');
        $brokenTable = $setting === true;
        $excluded = [];
        foreach ((array) $setting as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            $field = str_starts_with($entry, 'IF-MIB::') ? substr($entry, 8) : $entry;
            if (in_array($field, self::IF_X_FIELDS, true)) {
                $excluded[] = $field;
            } elseif ($device->hardware !== null && strcasecmp($entry, $device->hardware) === 0) {
                $brokenTable = true;
            }
        }

        if ($brokenTable) {
            array_push($excluded, ...array_diff(self::IF_X_FIELDS, [
                'ifName', 'ifAlias', 'ifConnectorPresent', 'ifInMulticastPkts', 'ifOutMulticastPkts', 'ifInBroadcastPkts', 'ifOutBroadcastPkts',
            ]));
        }

        return array_values(array_unique($excluded));
    }

    /**
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    private function readIfMibInventory(): array
    {
        $excluded = $this->excludedIfXFields();
        $ifX = $excluded === [] ? ['ifXTable'] : array_diff(self::IF_X_FIELDS, $excluded);
        $rows = SnmpQuery::enumStrings()->walk($this->ifMibOids(['ifTable', ...$ifX]))->throwIfFailed()->valuesByIndex();
        // Optional metadata: a failed walk must not block discovery.
        SnmpQuery::enumStrings()->walk(['Q-BRIDGE-MIB::dot1qPvid', 'EtherLike-MIB::dot3StatsDuplexStatus'])->valuesByIndex($rows);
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
        if ($supported !== '' && $supported !== $this->getDevice()->getAttrib('ports_if_mib_columns')) {
            $this->getDevice()->setAttrib('ports_if_mib_columns', $supported);
        }

        return $this->fromIfMibIndexes($rows);
    }

    /**
     * @param  list<Port>  $knownPorts
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    private function readIfMibSamples(array $knownPorts, bool $selected): array
    {
        $knownPorts = array_column($knownPorts, null, 'ifIndex');
        $stored = $this->getDevice()->getAttrib('ports_if_mib_columns');
        $columns = $this->portMetricColumns();
        if ($stored) {
            $columns = array_intersect($columns, explode(',', $stored));
        }
        $rows = $selected
            ? $this->selectedPortData($knownPorts, $columns)
            : $this->regularPortData(array_keys($knownPorts), [...array_diff(self::IDENTITY_COLUMNS, $this->excludedIfXFields()), ...$columns], (bool) $stored);
        $rows = array_intersect_key($rows, $knownPorts);
        foreach ($rows as $index => &$row) {
            $row += $knownPorts[$index]->only('ifType');
        }

        return $this->fromIfMibIndexes($rows);
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $columns
     * @return array<TKey, string>
     */
    private function ifMibOids(array $columns): array
    {
        return array_map(fn ($field) => "IF-MIB::$field", $columns);
    }

    /** @return array<int, string> */
    private function portMetricColumns(): array
    {
        $columns = ['ifOperStatus', 'ifAdminStatus', 'ifLastChange', ...PortMeasurement::COUNTERS];
        if ($this->getDevice()->polling()->snmp()->version !== 'v1') {
            array_push($columns, ...array_values(PortMeasurement::HIGH_CAPACITY_COUNTERS));
        }

        return array_values(array_diff($columns, $this->excludedIfXFields()));
    }

    /**
     * @param  list<int>  $indexes
     * @param  list<string>  $columns
     * @return array<array-key, array<string, mixed>>
     */
    private function regularPortData(array $indexes, array $columns, bool $columnsDiscovered): array
    {
        $snmp = $this->getDevice()->polling()->snmp();
        $query = SnmpQuery::enumStrings();
        if ($columnsDiscovered && (count($indexes) === 1 || ($snmp->version === 'v1' && count($indexes) <= $snmp->maxOid))) {
            return $this->getPortColumns($indexes, $this->ifMibOids($columns));
        }

        // Prefer the 64-bit column when the device supports both widths.
        $fallbacks = array_intersect(PortMeasurement::HIGH_CAPACITY_COUNTERS, $columns);
        $fallbacks = array_intersect_key($fallbacks, array_flip($columns));
        $primary = array_diff($columns, array_keys($fallbacks));
        $rows = $query->walk($this->ifMibOids($primary))->throwIfFailed()->valuesByIndex();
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
     * @return array<array-key, array<string, mixed>>
     */
    private function selectedPortData(array $selected, array $columns): array
    {
        $linkFields = ['ifOperStatus', 'ifAdminStatus'];
        if (in_array('ifLastChange', $columns, true)) {
            $linkFields[] = 'ifLastChange';
        }
        $rows = $this->getPortColumns(array_keys($selected), $this->ifMibOids([...$linkFields, ...array_diff(self::IDENTITY_COLUMNS, $this->excludedIfXFields())]));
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
        $details = $this->getPortColumns($active, $this->ifMibOids($fields));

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

    /**
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    private function fromIfMibIndexes(array $rows): array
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
}
