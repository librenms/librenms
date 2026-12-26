<?php

namespace LibreNMS\OS\Traits;

use App\Facades\LibrenmsConfig;
use App\Models\Port;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpException;
use LibreNMS\Ports\IfMibParser;
use LibreNMS\Ports\PortSample;
use SnmpQuery;

trait IfMib
{
    private const array IF_X_COLUMNS = [
        'ifName', 'ifInMulticastPkts', 'ifInBroadcastPkts', 'ifOutMulticastPkts', 'ifOutBroadcastPkts',
        'ifHCInOctets', 'ifHCInUcastPkts', 'ifHCInMulticastPkts', 'ifHCInBroadcastPkts',
        'ifHCOutOctets', 'ifHCOutUcastPkts', 'ifHCOutMulticastPkts', 'ifHCOutBroadcastPkts',
        'ifLinkUpDownTrapEnable', 'ifHighSpeed', 'ifPromiscuousMode', 'ifConnectorPresent', 'ifAlias', 'ifCounterDiscontinuityTime',
    ];

    /** @return Collection<int, Port> */
    public function discoverPorts(): Collection
    {
        return collect($this->modifyPortData($this->discoverPortData()))
            ->map(fn (array $row, int $ifIndex): Port => IfMibParser::toPort($ifIndex, $row));
    }

    /**
     * @param  Collection<int, Port>  $ports
     * @return array<int, PortSample>
     */
    public function pollPorts(Collection $ports): array
    {
        return array_map(IfMibParser::toSample(...), $this->modifyPortData($this->pollPortData($ports)));
    }

    /**
     * Adjust the rows of both discovery and polling.
     *
     * @param  array<int, array<string, mixed>>  $rows  IF-MIB rows, keyed by ifIndex
     * @return array<int, array<string, mixed>>
     */
    protected function modifyPortData(array $rows): array
    {
        return $rows;
    }

    /** @return list<string> */
    private function excludedIfXColumns(): array
    {
        $device = $this->getDevice();
        $excluded = (array) LibrenmsConfig::getOsSetting($device->os, 'ports.ifXTable.unsupported_columns', []);
        $brokenHardware = (array) LibrenmsConfig::getOsSetting($device->os, 'ports.ifXTable.broken_hardware', []);
        if (array_any($brokenHardware, fn ($model): bool => strcasecmp($model, $device->hardware ?? '') === 0)) {
            // These columns still work when the rest of the table is broken.
            array_push($excluded, ...array_diff(self::IF_X_COLUMNS, [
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
    protected function discoverPortData(): array
    {
        $rows = $this->discoverIfMib();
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

        return $rows;
    }

    /**
     * Read an IF-MIB context and record which columns and how many interfaces it exposes.
     *
     * @return array<int, array<string, mixed>> IF-MIB rows, keyed by ifIndex
     */
    protected function discoverIfMib(string $context = ''): array
    {
        $raw = $this->walkPortColumns($this->ifMibOids(['ifTable']), $context);
        if ($raw === []) {
            return [];
        }
        $excluded = $this->excludedIfXColumns();
        $rawX = null;
        if ($excluded === []) {
            try {
                $rawX = $this->walkPortColumns(['IF-MIB::ifXTable'], $context);
            } catch (SnmpException) {
                // One broken column fails the table walk, the others can still be walked.
            }
        }
        $rawX ??= $this->walkPortColumns($this->ifMibOids(array_values(array_diff(self::IF_X_COLUMNS, $excluded))), $context, array_keys($raw));
        $rows = IfMibParser::fromResponse(array_replace_recursive($raw, $rawX));
        // Polling reads the columns an interface reports, a 32-bit counter only where its 64-bit counter is missing or stuck at 0.
        // AirOS stops answering when one request asks for several columns it lacks.
        $reported = array_filter($this->portPollColumns(), function (string $field) use ($rows): bool {
            $wide = IfMibParser::HIGH_CAPACITY_COUNTERS[$field] ?? null;

            return array_any($rows, fn (array $row): bool => isset($row[$field]) && (
                $wide === null
                || ! ctype_digit((string) ($row[$wide] ?? ''))
                || ($row[$wide] === '0' && self::isNonZeroCounter($row[$field]))
            ));
        });
        // The interface count tells polling whether walking or getting the values costs fewer requests.
        $device = $this->getDevice();
        foreach ([
            $this->ifMibAttrib('columns', $context) => implode(',', $reported),
            $this->ifMibAttrib('interfaces', $context) => (string) count($rows),
        ] as $attrib => $value) {
            if ($value !== '' && $value !== $device->getAttrib($attrib)) {
                $device->setAttrib($attrib, $value);
            }
        }

        return $rows;
    }

    /**
     * Read the measurements of known interfaces.
     *
     * @param  Collection<int, Port>  $ports  Keyed by ifIndex
     * @return array<int, array<string, mixed>> IF-MIB rows, keyed by ifIndex
     */
    protected function pollPortData(Collection $ports): array
    {
        return $this->pollIfMib($ports);
    }

    /**
     * Read the measurements of known interfaces from an IF-MIB context.
     *
     * @param  Collection<int, Port>  $ports  Keyed by ifIndex
     * @return array<int, array<string, mixed>> IF-MIB rows, keyed by ifIndex
     */
    protected function pollIfMib(Collection $ports, string $context = ''): array
    {
        $stored = $this->getDevice()->getAttrib($this->ifMibAttrib('columns', $context));
        $columns = $this->portPollColumns();
        if ($stored) {
            $columns = array_values(array_intersect($columns, explode(',', $stored)));
        }
        $rows = $this->getDevice()->selectedPortPolling()->isEnabled()
            ? $this->pollSelectedPorts($ports, $columns, $context)
            : $this->fetchPorts($ports->keys()->all(), $columns, $context);

        return IfMibParser::fromResponse($rows);
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $columns
     * @return array<TKey, string>
     */
    private function ifMibOids(array $columns): array
    {
        return array_map(fn (string $field): string => "IF-MIB::$field", $columns);
    }

    /**
     * The IF-MIB columns to poll, without those the device can't report.
     *
     * @return list<string>
     */
    protected function portPollColumns(): array
    {
        $columns = [...IfMibParser::NAME_COLUMNS, 'ifOperStatus', 'ifAdminStatus', 'ifLastChange', 'ifSpeed', 'ifHighSpeed', ...PortSample::COUNTERS];
        if ($this->getDevice()->polling()->snmp()->version !== 'v1') {
            array_push($columns, ...array_values(IfMibParser::HIGH_CAPACITY_COUNTERS));
        }

        return array_values(array_diff($columns, $this->excludedIfXColumns()));
    }

    /**
     * Read the columns of the given interfaces, preferring the 64-bit counters.
     *
     * @param  list<int>  $indexes
     * @param  array<array-key, string>  $columns
     * @return array<int, array<string, mixed>>
     */
    private function fetchPorts(array $indexes, array $columns, string $context = ''): array
    {
        $fallbacks = array_intersect_key(array_intersect(IfMibParser::HIGH_CAPACITY_COUNTERS, $columns), array_flip($columns));
        $rows = $this->fetchPortColumns($indexes, $this->ifMibOids(array_values(array_diff($columns, array_keys($fallbacks)))), $context);
        // A device may implement 64-bit counters on only some of its interfaces, or leave them at 0 while the 32-bit counter counts.
        $lacks = fn (int $index, string $hc): bool => ! self::isNonZeroCounter($rows[$index]["IF-MIB::$hc"] ?? null);
        $fallback = array_filter($fallbacks, fn (string $hc): bool => array_any($indexes, fn (int $index): bool => $lacks($index, $hc)));
        $missing = array_filter($indexes, fn (int $index): bool => array_any($fallback, fn (string $hc): bool => $lacks($index, $hc)));

        return array_replace_recursive($rows, $this->fetchPortColumns(array_values($missing), $this->ifMibOids(array_keys($fallback)), $context));
    }

    /**
     * @param  Collection<int, Port>  $selected
     * @param  array<int, string>  $columns
     * @return array<array-key, array<string, mixed>>
     */
    private function pollSelectedPorts(Collection $selected, array $columns, string $context = ''): array
    {
        $linkColumns = ['ifOperStatus', 'ifAdminStatus', ...array_intersect(['ifLastChange', ...IfMibParser::NAME_COLUMNS], $columns)];
        $rows = $this->fetchPortColumns($selected->keys()->all(), $this->ifMibOids($linkColumns), $context);
        $active = [];
        foreach ($selected as $index => $port) {
            $row = $rows[$index] ?? [];
            $admin = $row['IF-MIB::ifAdminStatus'] ?? null;
            $oper = $row['IF-MIB::ifOperStatus'] ?? null;
            $adminStillDown = $admin === 'down' && $admin === $port->getRawOriginal('ifAdminStatus');
            $operStillDown = in_array($oper, ['down', 'lowerLayerDown'], true) && $oper === $port->getRawOriginal('ifOperStatus');
            // A port that stays down keeps its counter baseline.
            if (! $port->poll_time || ! $adminStillDown && ! $operStillDown) {
                $active[] = $index;
            }
        }

        return array_replace_recursive($rows, $this->fetchPorts($active, array_diff($columns, $linkColumns), $context));
    }

    /**
     * Read columns of the given interfaces by walking each column or by getting each value, whichever takes fewer requests.
     * Selected port polling set for the device or its OS never walks, a GPON OLT can have thousands of other interfaces.
     *
     * @param  list<int>  $indexes
     * @param  list<string>  $columns
     * @return array<int, array<string, mixed>>
     */
    protected function fetchPortColumns(array $indexes, array $columns, string $context = ''): array
    {
        if ($indexes === [] || $columns === []) {
            return [];
        }
        $selected = $this->getDevice()->selectedPortPolling();
        if ($selected->isEnabled() && ($selected->device ?? $selected->os) !== null) {
            return $this->getPortColumns($indexes, $columns, $context);
        }
        $snmp = $this->getDevice()->polling()->snmp();
        $interfaces = max(count($indexes), (int) $this->getDevice()->getAttrib($this->ifMibAttrib('interfaces', $context)));
        $perRequest = $snmp->bulk && $snmp->version !== 'v1' ? ($snmp->maxRepeaters ?: 10) : 1;
        // Starting a process costs about as much as five requests. A walk ends with a request past the column.
        $walkCost = count($columns) * (intdiv($interfaces, $perRequest) + 1 + 5);
        $getCost = (1 + 5) * (int) ceil(count($indexes) * count($columns) / max($snmp->maxOid, 1));
        $rows = $getCost < $walkCost ? $this->getPortColumns($indexes, $columns, $context) : $this->walkPortColumns($columns, $context, $indexes);

        return array_intersect_key($rows, array_flip($indexes));
    }

    /**
     * Clean raw SNMP column values before counter presence and fallback checks run.
     *
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return array<array-key, array<string, mixed>>
     */
    protected function cleanPortValues(array $rows): array
    {
        return $rows;
    }

    /**
     * Walk each column. After a timeout the rest would likely time out too, so stop at the first one.
     * Some agents repeat an entry forever, a column that fails to walk is read with gets for the given interfaces.
     * A column the device does not have is an empty walk, not a failed one.
     *
     * @param  list<string>  $columns
     * @param  list<int>  $indexes
     * @return array<array-key, array<string, mixed>>
     */
    private function walkPortColumns(array $columns, string $context = '', array $indexes = []): array
    {
        $rows = [];
        $query = SnmpQuery::context($context)->enumStrings();
        foreach ($columns as $column) {
            $response = $query->walk($column)->throwIfConnectionError();
            if ($response->exitCode !== 0 && $indexes !== []) {
                $rows = array_replace_recursive($rows, $this->getPortColumns($indexes, [$column], $context, true));

                continue;
            }
            $response->throwIfFailed()->valuesByIndex($rows);
        }

        return $this->cleanPortValues($rows);
    }

    /**
     * Get each value, one request at a time, so the first timeout stops the poll.
     *
     * @param  list<int>  $indexes
     * @param  list<string>  $columns
     * @param  bool  $complete  throw when any request fails
     * @return array<array-key, array<string, mixed>>
     */
    private function getPortColumns(array $indexes, array $columns, string $context = '', bool $complete = false): array
    {
        $oids = [];
        // An interface index is 1 to 2147483647. Net-snmp rejects a whole request holding another index.
        foreach (array_filter($indexes, fn (int $index): bool => $index > 0 && $index <= 2147483647) as $index) {
            foreach ($columns as $column) {
                $oids[] = "$column.$index";
            }
        }
        $rows = [];
        $query = SnmpQuery::context($context)->enumStrings();
        foreach (array_chunk($oids, max($this->getDevice()->polling()->snmp()->maxOid, 1)) as $chunk) {
            $response = $query->get($chunk)->throwIfConnectionError();
            if ($complete) {
                $response->throwIfFailed();
            }
            $response->valuesByIndex($rows);
        }

        return $this->cleanPortValues($rows);
    }

    private function ifMibAttrib(string $name, string $context = ''): string
    {
        return $context === '' ? "ports_if_mib_$name" : "ports_if_mib_{$context}_$name";
    }

    private static function isNonZeroCounter(mixed $value): bool
    {
        return ctype_digit((string) $value) && $value !== '0';
    }
}
