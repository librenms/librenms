<?php

/**
 * YamlSnmpData.php
 *
 * Container for SNMP table and scalar data fetched for YAML discovery.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Discovery\Yaml;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LibreNMS\Util\Oid;

class YamlSnmpData
{
    /** @var array<string, array<int|string, array<string, mixed>>> */
    private array $tables = [];

    /** @var array<string, int|float|string|null> */
    private array $scalars = [];

    /** @var array<string, true> */
    private array $columns = [];

    /**
     * @param  array<string, array<int|string, array<string, mixed>>>  $tables
     * @param  array<string, int|float|string|null>  $scalars
     */
    public function __construct(array $tables = [], array $scalars = [])
    {
        foreach ($tables as $oid => $rows) {
            $this->setTable($oid, $rows);
        }

        foreach ($scalars as $oid => $value) {
            $this->setScalar($oid, $value);
        }
    }

    /**
     * Build from a legacy pre-cache / walked array where entries may be walked tables or scalar values.
     *
     * @param  array<int|string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $instance = new self;

        foreach ($data as $key => $value) {
            $key = (string) $key;
            if (! is_array($value)) {
                if (is_string($value) || is_int($value) || is_float($value) || $value === null) {
                    $instance->setScalar($key, $value);
                }

                continue;
            }

            if ($value === []) {
                $instance->setTable($key, []);

                continue;
            }

            if (is_array(current($value))) {
                $instance->setTable($key, $value);
            } else {
                // index-keyed row (e.g. ['13' => ['MIB::oid' => 'value']])
                $instance->addTableRow('', $key, $value);
            }
        }

        return $instance;
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rows
     */
    public function setTable(string $oid, array $rows): self
    {
        $this->tables[$oid] = $rows;

        foreach ($rows as $row) {
            foreach (array_keys((array) $row) as $column) {
                $this->columns[(string) $column] = true;
            }
        }

        return $this;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function addTableRow(string $oid, int|string $index, array $row): self
    {
        $this->tables[$oid][$index] = array_merge($this->tables[$oid][$index] ?? [], $row);

        foreach (array_keys($row) as $column) {
            $this->columns[(string) $column] = true;
        }

        return $this;
    }

    public function setScalar(string $oid, int|float|string|null $value): self
    {
        $this->scalars[$oid] = $value;

        return $this;
    }

    /**
     * Merge another YamlSnmpData into this one, with $override taking precedence on matching keys.
     */
    public function merge(self $override): self
    {
        foreach ($override->tables as $oid => $rows) {
            $this->setTable($oid, $rows);
        }

        foreach ($override->scalars as $oid => $value) {
            $this->setScalar($oid, $value);
        }

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->tables === [] && $this->scalars === [];
    }

    public function hasTable(string $oid): bool
    {
        return array_key_exists($oid, $this->tables);
    }

    public function hasScalar(string $oid): bool
    {
        return array_key_exists($oid, $this->scalars);
    }

    public function hasOid(string $oid): bool
    {
        return $this->hasTable($oid) || $this->hasScalar($oid);
    }

    public function hasColumn(string $column): bool
    {
        return isset($this->columns[$column]);
    }

    /**
     * Whether any actual SNMP data was returned for this OID (false for absent scalars or empty walks).
     */
    public function hasData(string $oid): bool
    {
        return isset($this->scalars[$oid]) || ! empty($this->tables[$oid]);
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function table(string $oid): array
    {
        return $this->tables[$oid] ?? [];
    }

    public function scalar(string $oid): int|float|string|null
    {
        return $this->scalars[$oid] ?? null;
    }

    /**
     * Return the row's columns for simple template variable substitution.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public function rowFor(array $item, int|string $index): array
    {
        if (isset($item['oid']) && is_string($item['oid'])) {
            return $this->tables[$item['oid']][$index] ?? [];
        }

        return [];
    }

    /**
     * Build the indexed rows to iterate for a YAML discovery item.
     *
     * @param  array<string, mixed>  $item
     * @param  string[]  $oidFieldKeys  OID field keys for items without an explicit oid (e.g. mempools/storage)
     * @return array<int|string, array<string, mixed>>
     */
    public function rowsFor(array $item, array $oidFieldKeys = []): array
    {
        // table or numeric oid item
        if (isset($item['oid'])) {
            $oids = Arr::wrap($item['oid']);
            if (count($oids) === 1 && Oid::of((string) $oids[0])->isNumeric()) {
                $oid = (string) $oids[0];
                $value = $this->scalar($oid);

                return $value !== null ? [Str::afterLast($oid, '.') => [$oid => $value]] : [];
            }

            $rows = [];
            foreach ($oids as $oid) {
                foreach ($this->tables[$oid] ?? [] as $index => $row) {
                    $rows[$index] = array_merge($rows[$index] ?? [], $row);
                }
            }

            return $rows;
        }

        // single-value scalar item (sensors)
        if (isset($item['value']) && is_string($item['value'])) {
            $oid = $item['value'];
            $index = Oid::of($oid)->isNumeric() ? Str::afterLast($oid, '.') : Str::after($oid, '.');
            $value = $this->scalarValue($oid, $index);

            return $value !== null ? [$index => [$oid => $value]] : [];
        }

        // multi-OID item without oid (mempools, storage)
        $rows = [];
        $scalarValues = [];

        foreach ($oidFieldKeys as $key) {
            $oid = $item[$key] ?? null;
            if (! is_string($oid)) {
                continue;
            }

            if (isset($this->tables[$oid])) {
                foreach ($this->tables[$oid] as $index => $row) {
                    $rows[$index] = array_merge($rows[$index] ?? [], $row);
                }
            } elseif (isset($this->scalars[$oid])) {
                $scalarValues[$oid] = $this->scalars[$oid];
            }
        }

        if ($rows === [] && $scalarValues !== []) {
            return ['0' => $scalarValues];
        }

        return $rows;
    }

    /**
     * Resolve the raw value of a sensor item at the given index.
     *
     * @param  array<string, mixed>  $item
     */
    public function valueFor(array $item, int|string $index): mixed
    {
        if (isset($item['oid'])) {
            $oid = (string) $item['oid'];
            if (isset($this->tables[$oid][$index])) {
                return $this->tables[$oid][$index][$item['value'] ?? $oid] ?? '';
            }

            return $this->scalars[$oid] ?? '';
        }

        if (isset($item['value']) && is_string($item['value'])) {
            return $this->scalarValue($item['value'], $index) ?? '';
        }

        return '';
    }

    /**
     * Look up a field or OID value for an item at the given index.
     *
     * @param  array<string, mixed>  $item
     */
    public function get(string $name, int|string $index, array $item = [], mixed $default = null): mixed
    {
        if (isset($item[$name])) {
            $name = (string) $item[$name];
        }

        // same-table column lookup
        if (isset($item['oid']) && is_string($item['oid']) && isset($this->tables[$item['oid']][$index][$name])) {
            $value = $this->tables[$item['oid']][$index][$name];
            Log::debug("Using $value from \$pre_cache[\$discovery_data['oid']][$index][$name] for $name");

            return $value;
        }

        // direct scalar value fetched by get()
        if (isset($this->scalars[$name]) && ! is_numeric($name)) {
            $value = $this->scalars[$name];
            Log::debug("Using $value from \$pre_cache[$name] for $name");

            return $value;
        }

        // anonymous index-keyed rows (from legacy arrays)
        if (isset($this->tables[''][$index][$name])) {
            $value = $this->tables[''][$index][$name];
            Log::debug("Using $value from \$pre_cache[$index][$name] for $name");

            return $value;
        }

        // parse sub_index notation (name:pos or name:start-end)
        if (preg_match('/^(.+):(\d+)(?:-(\d+))?$/', $name, $matches)) {
            $name = $matches[1];
            $subIndexes = explode('.', (string) $index);
            $index = isset($matches[3])
                ? implode('.', array_slice($subIndexes, (int) $matches[2], ((int) $matches[3]) - ((int) $matches[2]) + 1))
                : ($subIndexes[(int) $matches[2]] ?? '');
        }

        // if index is 0 and this is a walked scalar reference with .0, strip the .0
        if ($index == 0 && str_ends_with($name, '.0') && ! Oid::of($name)->isNumeric()) {
            $name = substr($name, 0, -2);
        }

        // direct table match
        if (isset($this->tables[$name][$index])) {
            if (isset($this->tables[$name][$index][$name])) {
                $value = $this->tables[$name][$index][$name];
                Log::debug("Using $value from \$pre_cache[$name][$index][$name] for $name");

                return $value;
            }
        }

        // search walked tables when this column exists in any walked table
        if (isset($this->columns[$name])) {
            foreach ($this->tables as $tableName => $table) {
                if (isset($table[$index][$name])) {
                    $value = $table[$index][$name];
                    Log::debug("Using $value from walked {$tableName}[$index][$name] for $name");

                    return $value;
                }
            }
        }

        // resolve a fixed-instance textual oid (e.g. MIB::col.1) from walked data
        if (str_contains($name, '::') && str_contains(explode('::', $name, 2)[1], '.')) {
            [$base, $targetIndex] = explode('.', $name, 2);

            return $this->get($base, $targetIndex, $item, $default);
        }

        return $default;
    }

    /**
     * Export to the legacy pre-cache array format for legacy PHP sensor includes.
     *
     * @return array<string, array<int|string, array<string, mixed>>|int|float|string>
     */
    public function toArray(): array
    {
        $result = $this->tables;

        foreach ($this->scalars as $oid => $value) {
            if ($value !== null) {
                $result[$oid] = $value;
            } elseif (! array_key_exists($oid, $result)) {
                $result[$oid] = [];
            }
        }

        return $result;
    }

    /**
     * Read a scalar value, falling back to a walked table under the same OID if another item walked it.
     */
    private function scalarValue(string $oid, int|string $index): int|float|string|null
    {
        if (isset($this->scalars[$oid])) {
            return $this->scalars[$oid];
        }

        if (isset($this->tables[$oid][$index])) {
            $value = $this->tables[$oid][$index][$oid] ?? $this->tables[$oid][$index][Str::before($oid, '.')] ?? null;

            return is_string($value) || is_int($value) || is_float($value) ? $value : null;
        }

        return null;
    }
}
