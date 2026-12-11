<?php

namespace LibreNMS\OS\Traits;

use App\Facades\LibrenmsConfig;
use App\Models\Port;
use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use LibreNMS\Ports\PortSample;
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

    /** @return Collection<int, Port> */
    public function discoverPorts(): Collection
    {
        return collect($this->transformPortRows($this->discoverPortRows()))
            ->map(fn (array $row, int $ifIndex) => IfMibRow::port($ifIndex, $row));
    }

    /**
     * @param  Collection<int, Port>  $ports
     * @return array<int, PortSample>
     */
    public function pollPorts(Collection $ports, bool $selected): array
    {
        return array_map(fn (array $row) => IfMibRow::sample($row), $this->transformPortRows($this->pollPortRows($ports, $selected)));
    }

    /**
     * Adjust the rows of both discovery and polling.
     *
     * @param  array<int, array<string, mixed>>  $rows  IF-MIB rows, keyed by ifIndex
     * @return array<int, array<string, mixed>>
     */
    protected function transformPortRows(array $rows): array
    {
        return $rows;
    }

    /** @return list<string> */
    private function excludedIfXFields(): array
    {
        $device = $this->getDevice();
        $excluded = (array) LibrenmsConfig::getOsSetting($device->os, 'ports.ifXTable.unsupported_columns', []);
        $brokenHardware = (array) LibrenmsConfig::getOsSetting($device->os, 'ports.ifXTable.broken_hardware', []);
        if (array_any($brokenHardware, fn ($model) => strcasecmp($model, $device->hardware ?? '') === 0)) {
            // These columns still work when the rest of the table is broken.
            array_push($excluded, ...array_diff(self::IF_X_FIELDS, [
                'ifName', 'ifAlias', 'ifConnectorPresent', 'ifInMulticastPkts', 'ifOutMulticastPkts', 'ifInBroadcastPkts', 'ifOutBroadcastPkts',
            ]));
        }

        return array_values(array_unique($excluded));
    }

    /**
     * Read the interface inventory.
     *
     * @return array<int, array<string, mixed>> IF-MIB rows, keyed by ifIndex
     */
    protected function discoverPortRows(): array
    {
        $excluded = $this->excludedIfXFields();
        $ifX = $excluded === [] ? ['ifXTable'] : array_diff(self::IF_X_FIELDS, $excluded);
        $rows = $this->fromIfMibIndexes(SnmpQuery::enumStrings()->walk($this->ifMibOids(['ifTable', ...$ifX]))->throwIfFailed()->valuesByIndex());
        // Optional metadata: a failed walk must not block discovery.
        $metadata = SnmpQuery::enumStrings()->walk(['Q-BRIDGE-MIB::dot1qPvid', 'EtherLike-MIB::dot3StatsDuplexStatus'])->valuesByIndex();
        $bridgeIndexes = null;
        foreach ($metadata as $index => $values) {
            if (isset($values['EtherLike-MIB::dot3StatsDuplexStatus'], $rows[$index])) {
                $rows[$index]['ifDuplex'] = $values['EtherLike-MIB::dot3StatsDuplexStatus'];
            }
            if (isset($values['Q-BRIDGE-MIB::dot1qPvid'])) {
                $bridgeIndexes ??= $this->bridgePortIfIndexes();
                $ifIndex = $bridgeIndexes[$index] ?? $index;
                if (isset($rows[$ifIndex])) {
                    $rows[$ifIndex]['ifVlan'] = $values['Q-BRIDGE-MIB::dot1qPvid'];
                }
            }
        }
        // A counter may only exist on a subset of interfaces.
        $available = array_merge(...array_values($rows));
        $supported = implode(',', array_filter($this->portMetricColumns(), fn (string $field) => isset($available[$field])));
        if ($supported !== '' && $supported !== $this->getDevice()->getAttrib('ports_if_mib_columns')) {
            $this->getDevice()->setAttrib('ports_if_mib_columns', $supported);
        }

        return $rows;
    }

    /**
     * Read the measurements of known interfaces.
     *
     * @param  Collection<int, Port>  $ports  Keyed by ifIndex
     * @return array<int, array<string, mixed>> IF-MIB rows, keyed by ifIndex
     */
    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $stored = $this->getDevice()->getAttrib('ports_if_mib_columns');
        $columns = $this->portMetricColumns();
        if ($stored) {
            $columns = array_intersect($columns, explode(',', $stored));
        }
        $rows = $selected
            ? $this->selectedPortData($ports, $columns)
            : $this->regularPortData($ports->keys()->all(), [...array_diff(self::IDENTITY_COLUMNS, $this->excludedIfXFields()), ...$columns], (bool) $stored);

        return $this->fromIfMibIndexes(array_intersect_key($rows, $ports->all()));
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
        $columns = ['ifOperStatus', 'ifAdminStatus', 'ifLastChange', 'ifSpeed', 'ifHighSpeed', ...PortSample::COUNTERS];
        if ($this->getDevice()->polling()->snmp()->version !== 'v1') {
            array_push($columns, ...array_values(IfMibRow::HIGH_CAPACITY_COUNTERS));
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
        $fallbacks = array_intersect(IfMibRow::HIGH_CAPACITY_COUNTERS, $columns);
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
     * @param  Collection<int, Port>  $selected
     * @param  array<int, string>  $columns
     * @return array<array-key, array<string, mixed>>
     */
    private function selectedPortData(Collection $selected, array $columns): array
    {
        $linkFields = ['ifOperStatus', 'ifAdminStatus'];
        if (in_array('ifLastChange', $columns, true)) {
            $linkFields[] = 'ifLastChange';
        }
        $rows = $this->getPortColumns($selected->keys()->all(), $this->ifMibOids([...$linkFields, ...array_diff(self::IDENTITY_COLUMNS, $this->excludedIfXFields())]));
        $active = [];
        foreach ($selected as $index => $port) {
            $row = $rows[$index] ?? [];
            $admin = $row['IF-MIB::ifAdminStatus'] ?? null;
            $oper = $row['IF-MIB::ifOperStatus'] ?? null;
            $adminStillDown = $admin === 'down' && $admin === $port->getRawOriginal('ifAdminStatus');
            $operStillDown = in_array($oper, ['down', 'lowerLayerDown'], true) && $oper === $port->getRawOriginal('ifOperStatus');
            // A port that stays down keeps its counter baseline.
            if (! $port->poll_time || ! ($adminStillDown || $operStillDown)) {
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
     * @return array<int, array<string, mixed>> Keyed by ifIndex, without the IF-MIB prefix
     */
    private function fromIfMibIndexes(array $rows): array
    {
        $ports = [];
        foreach ($rows as $index => $row) {
            if (ctype_digit((string) $index)) {
                $fields = [];
                foreach ($row as $oid => $value) {
                    $fields[str_starts_with($oid, 'IF-MIB::') ? substr($oid, 8) : $oid] = $value;
                }
                unset($fields['ifIndex']);
                $ports[(int) $index] = $fields;
            }
        }

        return $ports;
    }
}
