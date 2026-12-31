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

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LibreNMS\Util\Debug;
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
     * Build from legacy pre-cache data where entries may be tables, columns of values by index, or scalar values.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $instance = new self;

        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                $instance->setScalar($key, $value);
            } elseif (is_array(current($value))) {
                $instance->setTable($key, $value);
            } else {
                $instance->setTable($key, array_map(fn ($cell): array => [$key => $cell], $value));
            }
        }

        return $instance;
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rows
     */
    public function setTable(string $oid, array $rows): void
    {
        $this->tables[$oid] = $rows;

        foreach ($rows as $row) {
            foreach (array_keys((array) $row) as $column) {
                $this->columns[(string) $column] = true;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function addTableRow(string $oid, int|string $index, array $row): void
    {
        $this->tables[$oid][$index] = array_merge($this->tables[$oid][$index] ?? [], $row);

        foreach (array_keys($row) as $column) {
            $this->columns[(string) $column] = true;
        }
    }

    public function setScalar(string $oid, int|float|string|null $value): void
    {
        $this->scalars[$oid] = $value;
    }

    /**
     * Merge another YamlSnmpData into this one, with $override taking precedence on matching keys.
     */
    public function merge(self $override): self
    {
        $this->tables = array_replace($this->tables, $override->tables);
        $this->scalars = array_replace($this->scalars, $override->scalars);
        $this->columns += $override->columns;

        return $this;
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
        $table = $item['table'] ?? $item['oid'] ?? null;
        if (is_string($table)) {
            return $this->tables[$table][$index] ?? [];
        }

        return [];
    }

    /**
     * Build the indexed rows to iterate for a YAML discovery item.
     *
     * @param  array<string, mixed>  $item
     * @param  string[]  $oidFieldKeys  OID field keys for items without an explicit table (e.g. mempools/storage)
     * @return array<int|string, array<string, mixed>>
     */
    public function rowsFor(array $item, array $oidFieldKeys = []): array
    {
        // table or legacy numeric oid item
        $table = $item['table'] ?? $item['oid'] ?? null;
        if ($table !== null) {
            $oid = (string) $table;
            if (! Oid::of($oid)->isNumeric()) {
                return $this->tables[$oid] ?? [];
            }

            $value = $this->scalar($oid);

            return $value !== null ? ['0' => [$oid => $value]] : [];
        }

        // single-value item (scalar sensor, or walked column without table)
        if (isset($item['value']) && is_string($item['value'])) {
            $oid = $item['value'];
            if (! str_contains($oid, '.')) {
                return $this->tables[$oid] ?? [];
            }

            $index = Oid::of($oid)->isNumeric() ? Str::afterLast($oid, '.') : Str::after($oid, '.');
            $value = $this->scalarValue($oid, $index);

            return $value !== null ? [$index => [$oid => $value]] : [];
        }

        // multi-OID item without table (mempools, storage)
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
            $textualIndexes = array_unique(array_map(
                fn (string $oid): string => Str::after($oid, '.'),
                array_filter(array_keys($scalarValues), fn (string $oid): bool => ! Oid::of($oid)->isNumeric() && str_contains($oid, '.')),
            ));
            $index = count($textualIndexes) === 1 ? reset($textualIndexes) : '0';

            return [$index => $scalarValues];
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
        $table = $item['table'] ?? $item['oid'] ?? null;
        if ($table !== null) {
            $oid = (string) $table;
            if (isset($this->tables[$oid][$index])) {
                return $this->tables[$oid][$index][$item['value'] ?? $oid] ?? '';
            }

            return $this->scalars[$oid] ?? '';
        }

        if (isset($item['value']) && is_string($item['value'])) {
            $oid = $item['value'];
            if (! str_contains($oid, '.')) {
                return $this->tables[$oid][$index][$oid] ?? '';
            }

            return $this->scalarValue($oid, $index) ?? '';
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
        $table = $item['table'] ?? $item['oid'] ?? null;
        if (is_string($table) && isset($this->tables[$table][$index][$name])) {
            return $this->found($this->tables[$table][$index][$name], "{$table}[$index]", $name);
        }

        // parse sub_index notation (name:pos or name:start-end)
        if (preg_match('/^(.+):(\d+)(?:-(\d+))?$/', $name, $matches)) {
            $name = $matches[1];
            $subIndexes = explode('.', (string) $index);
            $index = isset($matches[3])
                ? implode('.', array_slice($subIndexes, (int) $matches[2], ((int) $matches[3]) - ((int) $matches[2]) + 1))
                : ($subIndexes[(int) $matches[2]] ?? '');
        }

        // direct scalar value fetched by get()
        if (isset($this->scalars[$name]) && ! is_numeric($name)) {
            return $this->found($this->scalars[$name], 'scalars', $name);
        }

        // if index is 0 and this is a walked scalar reference with .0, strip the .0
        if ($index == 0 && str_ends_with($name, '.0') && ! Oid::of($name)->isNumeric()) {
            $name = substr($name, 0, -2);
        }

        // direct table match
        if (isset($this->tables[$name][$index][$name])) {
            return $this->found($this->tables[$name][$index][$name], "{$name}[$index]", $name);
        }

        // search walked tables when this column exists in any walked table
        if (isset($this->columns[$name])) {
            foreach ($this->tables as $tableName => $table) {
                if (isset($table[$index][$name])) {
                    return $this->found($table[$index][$name], "{$tableName}[$index]", $name);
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

    private function found(mixed $value, string $source, string $name): mixed
    {
        // this runs for every field of every row, only build the message when it is shown
        if (Debug::isEnabled()) {
            Log::debug("Using $value from $source for $name");
        }

        return $value;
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
