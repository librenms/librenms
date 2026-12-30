<?php

/**
 * YamlSnmpFetcher.php
 *
 * Fetches SNMP tables and batched scalar OIDs for YAML discovery sections.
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

use App\Models\Eventlog;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Util\Oid;
use SnmpQuery;

class YamlSnmpFetcher
{
    public function __construct(
        private readonly bool $numericEnums = true,
        private readonly bool $throwOnConnectionError = true,
        private readonly bool $resolveReferences = true,
    ) {
    }

    /**
     * Fetch the OIDs of every item across the given YAML sections once, so items can share walked tables
     * and scalar values. Table OIDs are walked; scalar OIDs are fetched in batched gets grouped by SNMP options
     * and MIB. Queries are cached for the device so sections can be fetched separately.
     *
     * @param  iterable<array<string, mixed>>  $sections
     * @param  string[]  $knownOids  OIDs other parts of the YAML walk (may be referenced without a MIB name)
     * @param  string[]  $oidFieldKeys  item keys that hold OIDs when the item has no `oid` (e.g. `value`, `used`, `total`)
     *
     * @throws SnmpConnectionException when throwOnConnectionError is true and the device did not answer
     */
    public function fetch(iterable $sections, array $knownOids = [], array $oidFieldKeys = ['value']): YamlSnmpData
    {
        $data = new YamlSnmpData;
        $items = [];
        $scalars = [];

        foreach ($sections as $section) {
            $this->fetchAdditionalOids($data, $section);

            foreach ($section['data'] ?? [] as $item) {
                $items[] = $item;
                $this->collectItemOids($data, $scalars, $item, $knownOids, $oidFieldKeys);
            }
        }

        $this->getScalars($data, $scalars);

        if ($this->resolveReferences) {
            $this->fetchReferences($data, $items, $knownOids, $oidFieldKeys);
        }

        return $data;
    }

    /**
     * A numeric OID or a textual OID with a numeric instance suffix.
     */
    public static function isScalarOid(string $oid): bool
    {
        return (bool) preg_match('/^([\w-]+::[\w-]+|\.\d+)(\.\d+)+$/', $oid);
    }

    /**
     * Walk section-level `additional_oids` (or deprecated `pre-cache`) used by mempools and processors.
     *
     * @param  array<string, mixed>  $section
     *
     * @throws SnmpConnectionException
     */
    private function fetchAdditionalOids(YamlSnmpData $data, array $section): void
    {
        $extra = $section['additional_oids'] ?? $section['pre-cache'] ?? [];
        if (empty($extra['oids'])) {
            return;
        }

        if (isset($section['pre-cache'])) {
            Eventlog::log('This device discovery yaml is using deprecated pre-cache key, use additional_oids instead.  pre-cache will be removed in a future version.');
        }

        foreach (Arr::wrap($extra['oids']) as $oid) {
            $this->walkOid($data, (string) $oid, $extra);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $scalars
     * @param  array<string, mixed>  $item
     * @param  string[]  $knownOids
     * @param  string[]  $oidFieldKeys
     *
     * @throws SnmpConnectionException
     */
    private function collectItemOids(YamlSnmpData $data, array &$scalars, array $item, array $knownOids, array $oidFieldKeys): void
    {
        if (isset($item['oid'])) {
            foreach (Arr::wrap($item['oid']) as $oid) {
                $oid = (string) $oid;
                if (Oid::of($oid)->isNumeric()) {
                    $scalars[$oid] ??= $item;
                } else {
                    $this->walkOid($data, $oid, $item);
                }
            }

            return;
        }

        foreach ($oidFieldKeys as $key) {
            $oid = $item[$key] ?? null;
            if (! is_string($oid)) {
                continue;
            }

            if (self::isScalarOid($oid)) {
                $scalars[$oid] ??= $item;
            } elseif (str_contains($oid, '::') || in_array($oid, $knownOids, true)) {
                $this->walkOid($data, $oid, $item);
            }
        }
    }

    /**
     * Fetch OIDs referenced in templates, fields, or skip_values for items that returned data.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  string[]  $knownOids
     * @param  string[]  $oidFieldKeys
     *
     * @throws SnmpConnectionException
     */
    private function fetchReferences(YamlSnmpData $data, array $items, array $knownOids, array $oidFieldKeys): void
    {
        $referencedScalars = [];

        foreach ($items as $item) {
            $sources = self::itemSources($item, $oidFieldKeys);

            // without rows there is nothing to reference
            if ($sources !== [] && array_all($sources, fn (string $oid): bool => ! $data->hasData($oid))) {
                continue;
            }

            foreach (self::references($item) as $oid) {
                if ($data->hasOid($oid) || $data->hasColumn($oid)) {
                    continue;
                }

                if (self::isScalarOid($oid)) {
                    $base = Oid::of($oid)->isNumeric() ? null : explode('.', $oid, 2)[0];
                    if ($base === null || (! $data->hasTable($base) && ! $data->hasColumn($base))) {
                        Log::debug("Getting $oid, it is referenced by the yaml");
                        $referencedScalars[$oid] = [];
                    }
                } elseif (str_contains($oid, '::') || in_array($oid, $knownOids, true)) {
                    Log::debug("Walking $oid, it is referenced by the yaml");
                    $this->walkOid($data, $oid, []);
                }
            }
        }

        $this->getScalars($data, $referencedScalars);
    }

    /**
     * @param  array<string, mixed>  $item
     *
     * @throws SnmpConnectionException
     */
    private function walkOid(YamlSnmpData $data, string $oid, array $item): void
    {
        if ($data->hasTable($oid)) {
            return;
        }

        $response = SnmpQuery::cache()
            ->options($this->snmpFlags($oid, $item))
            ->bulk($item['snmp_bulk'] ?? true)
            ->walk($oid);

        if ($this->throwOnConnectionError) {
            $response->throwIfConnectionError();
        }

        $rows = [];
        $response->valuesByIndex($rows);
        $data->setTable($oid, $rows);
    }

    /**
     * Get scalar OIDs in batches grouped by SNMP options and MIB.
     *
     * @param  array<string, array<string, mixed>>  $scalars  the item that defines the SNMP options of each OID
     *
     * @throws SnmpConnectionException
     */
    private function getScalars(YamlSnmpData $data, array $scalars): void
    {
        $batches = [];
        foreach ($scalars as $oid => $item) {
            if ($data->hasOid($oid)) {
                continue;
            }

            $numeric = Oid::of($oid)->isNumeric();
            $flags = $this->snmpFlags($oid, $item);
            // batch textual oids per MIB so overlapping subtrees in different MIBs do not collide
            $group = $numeric ? 'numeric' : (Oid::of($oid)->getMib() ?: 'textual');
            $key = implode(' ', [...$flags, $group]);

            $batches[$key] ??= ['flags' => $flags, 'numeric' => $numeric, 'oids' => []];
            $batches[$key]['oids'][] = $oid;
        }

        foreach ($batches as ['flags' => $flags, 'numeric' => $numeric, 'oids' => $oids]) {
            sort($oids); // the query cache depends on the order
            $response = SnmpQuery::cache()->options($flags)->numeric($numeric)->get($oids);
            if ($this->throwOnConnectionError) {
                $response->throwIfConnectionError();
            }

            $values = $response->values();

            // one unresolvable textual oid makes net-snmp abort the whole batch before sending anything
            if (! $numeric && count($oids) > 1 && $response->getExitCode() !== 0 && preg_match('/Unknown Object Identifier|Cannot find module/', $response->stderr)) {
                Log::warning('SNMP scalar batch failed, retrying missing oids individually: ' . trim($response->stderr));
                foreach ($oids as $oid) {
                    if (! isset($values[$oid]) && ! isset($values["$oid.0"])) {
                        $single = SnmpQuery::cache()->options($flags)->numeric(false)->get($oid);
                        if ($this->throwOnConnectionError) {
                            $single->throwIfConnectionError();
                        }
                        $values += $single->values();
                    }
                }
            }

            foreach ($oids as $oid) {
                $value = $values[$oid] ?? $values["$oid.0"] ?? null;
                $data->setScalar($oid, $value === null ? null : (string) $value);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return string[]
     */
    private function snmpFlags(string $oid, array $item): array
    {
        if (isset($item['snmp_flags'])) {
            $flags = Arr::wrap($item['snmp_flags']);
        } elseif ($this->numericEnums) {
            // mib names are kept in the output when the oid includes one
            $flags = [str_contains($oid, '::') ? '-OteQUSab' : '-OteQUsab', '-Pu'];
        } else {
            // enum strings, extended index, default string format (matches SnmpQuery::enumStrings()->numericIndex())
            $flags = [str_contains($oid, '::') ? '-OtQXUSb' : '-OtQXUsb', '-Pu'];
        }

        if (! isset($item['snmp_no_Ih_flag'])) {
            $flags[] = '-Ih';
        }

        return $flags;
    }

    /**
     * Primary OIDs that determine whether an item produced rows.
     *
     * @param  array<string, mixed>  $item
     * @param  string[]  $oidFieldKeys
     * @return string[]
     */
    private static function itemSources(array $item, array $oidFieldKeys): array
    {
        if (isset($item['oid'])) {
            return Arr::wrap($item['oid']);
        }

        $sources = [];
        foreach ($oidFieldKeys as $key) {
            $oid = $item[$key] ?? null;
            if (is_string($oid) && (self::isScalarOid($oid) || str_contains($oid, '::'))) {
                $sources[] = $oid;
            }
        }

        return $sources;
    }

    /**
     * The OIDs a YAML item uses to fill its fields.
     *
     * @param  array<string, mixed>  $item
     * @return string[]
     */
    private static function references(array $item): array
    {
        $references = [];

        foreach ($item as $key => $value) {
            if (in_array($key, ['oid', 'num_oid', 'states', 'snmp_flags'], true)) {
                continue;
            }

            if ($key === 'skip_values') {
                foreach (Arr::wrap($value) as $skip) {
                    if (is_array($skip) && isset($skip['oid']) && $skip['oid'] !== 'index') {
                        $skipOid = (string) $skip['oid'];
                        // an oid with a non-numeric or templated index is walked by its base name
                        $references[] = self::isScalarOid($skipOid) ? $skipOid : explode('.', $skipOid, 2)[0];
                    }
                }

                continue;
            }

            if (! is_string($value)) {
                continue;
            }

            if (preg_match_all('/{{\s*\$?([^\s}|]+)/', $value, $matches)) {
                foreach ($matches[1] as $name) {
                    if (! preg_match('/^(index|count|subindex\d+|index_string.*|InetAddress_.*)$/', $name)) {
                        $references[] = $name;
                    }
                }
            } elseif ($key !== 'index' && (preg_match('/^[\w-]+::[\w.-]+(:\d+(-\d+)?)?$/', $value) || self::isScalarOid($value))) {
                $references[] = $value;
            }
        }

        // sub index references (name:1-3) are walked by name
        return array_values(array_unique(array_filter(array_map(
            fn (string $reference): ?string => preg_replace('/:\d+(-\d+)?$/', '', $reference),
            $references,
        ))));
    }
}
