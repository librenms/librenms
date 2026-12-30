<?php

/*
 * YamlDiscoveryDefiniton.php
 *
 * -Description-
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
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 * @package    LibreNMS
 * @link       http://librenms.org
 * @copyright  2025 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Discovery;

use App\Models\Eventlog;
use App\View\SimpleTemplate;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LibreNMS\Data\Source\Snmp\SnmpQueryInterface;
use LibreNMS\Device\YamlDiscovery;
use LibreNMS\Discovery\Yaml\YamlDiscoveryField;
use LibreNMS\Exceptions\InvalidOidException;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Util\Oid;
use SnmpQuery;

class YamlDiscoveryDefinition
{
    /**
     * @var YamlDiscoveryField[]
     */
    private array $fields = [];

    /**
     * @var callable|null
     */
    private $afterEachCallback;

    public function __construct(
        private readonly string $model,
    ) {
    }

    public static function make(string $model): static
    {
        return new static($model);
    }

    public function addField(YamlDiscoveryField $field): static
    {
        $this->fields[$field->key] = $field;

        return $this;
    }

    /**
     * @return YamlDiscoveryField[]
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function getField(string $name): ?YamlDiscoveryField
    {
        return $this->fields[$name] ?? null;
    }

    public function getFieldCurrentValue(string $name): mixed
    {
        return $this->fields[$name]->value;
    }

    public function afterEach(callable $callable): static
    {
        $this->afterEachCallback = $callable;

        return $this;
    }

    protected function resetValues(): void
    {
        foreach ($this->fields as $field) {
            $field->value = null;
        }
    }

    /**
     * Discover models from a yaml section.
     * Without walked data each item fetches its own oids, with walked data (see walkAll()) items read their rows from it.
     *
     * @param  array<string, mixed>  $yaml
     * @param  array<string, mixed>  $attributes  default attributes of the models
     * @param  array<string, array<int|string, mixed>|string>|null  $walked
     */
    public function discover($yaml, $attributes = [], ?array $walked = null): Collection
    {
        $models = new Collection;
        $fetchedData = $walked ?? $this->preFetch($yaml);

        foreach ($yaml['data'] ?? [] as $yamlItem) {
            $snmp_data = $walked === null ? $this->fetchItem($yamlItem, $fetchedData) : $this->walkedRows($yamlItem, $walked);
            $count = 0;

            foreach ($snmp_data as $index => $snmpItem) {
                if ($this->canSkipItem($snmpItem, $index, $yamlItem, $yaml, $fetchedData)) {
                    Log::debug('Data at index ' . $index . ' skipped due to skip_values');
                    Log::info('x');
                    continue;
                }

                $count++;
                $modelAttributes = $attributes; // default attributes

                /** @var YamlDiscoveryField $field */
                foreach ($this->fields as $field) {
                    // fill attributes
                    if ($field->model_column !== null) {
                        $field->calculateValue($yamlItem, $fetchedData, $index, $count);
                        $modelAttributes[$field->model_column] = $field->value;
                    }
                }

                // if no pollable oid found, skip this index
                if (! $this->fillNumericOids($modelAttributes, $yamlItem, $index)) {
                    Log::debug("skipping index $index, no pollable oid found");
                    continue;
                }

                $newModel = new $this->model($modelAttributes);

                if ($this->afterEachCallback) {
                    call_user_func($this->afterEachCallback, $newModel, $this, $yamlItem, $index, $count);
                }

                $models->push($newModel);
            }
        }

        return $models;
    }

    /**
     * Fetch the oids of every item of the given yaml sections once, so items can use the data of other items and sections.
     * Table items (with an oid) are walked; scalar items (with a value and no oid) are fetched in batched gets.
     * Oids that items reference (in templates, fields or skip_values) are fetched too when they are not already present:
     * scalar references (numeric oids or textual oids with an instance suffix) are batched into gets, others are walked.
     * Oids are fetched as snmp_flags of the item define, by default with numeric indexes and enums, without display hints.
     * Queries are cached for the device, so sections can be fetched separately.
     *
     * @param  iterable<array{data?: list<array<string, mixed>>}>  $sections
     * @param  string[]  $knownOids  oids other parts of the yaml walk, they may be referenced without a MIB name
     * @return array<string, array<int|string, mixed>|string> the fetched data of each oid (walked tables by index, scalars by value)
     *
     * @throws SnmpConnectionException when the device did not answer
     */
    public static function walkAll(iterable $sections, array $knownOids = []): array
    {
        $walked = [];
        $items = [];
        $scalars = [];

        foreach ($sections as $section) {
            foreach ($section['data'] ?? [] as $item) {
                $items[] = $item;
                if (self::isScalarItem($item)) {
                    $scalars[$item['value']] ??= $item;
                    continue;
                }

                foreach (Arr::wrap($item['oid'] ?? []) as $oid) {
                    self::walkOid($walked, $oid, $item);
                }
            }
        }

        $columns = [];
        foreach ($walked as $rows) {
            foreach ($rows as $row) {
                $columns += array_flip(array_keys((array) $row));
            }
        }

        self::getScalars($walked, $scalars);

        $referencedScalars = [];
        foreach ($items as $item) {
            $sources = Arr::wrap($item['oid'] ?? $item['value'] ?? []);

            // without rows there is nothing to reference
            if ($sources !== [] && array_all($sources, fn (string $oid): bool => $walked[$oid] === [])) {
                continue;
            }

            foreach (self::references($item) as $oid) {
                if (isset($walked[$oid]) || isset($columns[$oid])) {
                    continue;
                }

                if (self::isScalarOid($oid)) {
                    // items without an oid or value (mempools) get their numeric oids themselves
                    $fetchedByItem = $sources === [] && Oid::of($oid)->isNumeric();
                    $base = explode('.', $oid, 2)[0];
                    if (! $fetchedByItem && ! isset($walked[$base]) && ! isset($columns[$base])) {
                        Log::debug("Getting $oid, it is referenced by the yaml");
                        $referencedScalars[$oid] = [];
                    }
                } elseif (str_contains($oid, '::') || in_array($oid, $knownOids)) {
                    Log::debug("Walking $oid, it is referenced by the yaml");
                    self::walkOid($walked, $oid, []);
                }
            }
        }

        self::getScalars($walked, $referencedScalars);

        return $walked;
    }

    /**
     * @param  array<string, mixed>  $walked
     * @param  array<string, mixed>  $item
     *
     * @throws SnmpConnectionException
     */
    private static function walkOid(array &$walked, string $oid, array $item): void
    {
        if (array_key_exists($oid, $walked)) {
            return;
        }

        $walked[$oid] = [];
        SnmpQuery::cache()->options(self::snmpFlags($oid, $item))->bulk($item['snmp_bulk'] ?? true)->walk($oid)->throwIfConnectionError()->valuesByIndex($walked[$oid]);
    }

    /**
     * Get scalar oids, with one query for all oids that use the same options. Like walks, oids without data are set to [].
     *
     * @param  array<string, mixed>  $walked
     * @param  array<string, array<string, mixed>>  $scalars  the item that defines the snmp options of each oid
     *
     * @throws SnmpConnectionException
     */
    private static function getScalars(array &$walked, array $scalars): void
    {
        $batches = [];
        foreach (array_diff_key($scalars, $walked) as $oid => $item) {
            $numeric = Oid::of($oid)->isNumeric();
            $flags = self::snmpFlags($oid, $item);
            // batch textual oids per MIB so overlapping subtrees in different MIBs do not collide
            $group = $numeric ? 'numeric' : (Oid::of($oid)->getMib() ?: 'textual');
            $key = implode(' ', [...$flags, $group]);

            $batches[$key] ??= ['flags' => $flags, 'numeric' => $numeric, 'oids' => []];
            $batches[$key]['oids'][] = $oid;
        }

        foreach ($batches as ['flags' => $flags, 'numeric' => $numeric, 'oids' => $oids]) {
            sort($oids); // the query cache depends on the order
            $response = SnmpQuery::cache()->options($flags)->numeric($numeric)->get($oids)->throwIfConnectionError();
            $values = $response->values();

            // one unresolvable textual oid makes net-snmp abort the whole batch before sending anything
            if (! $numeric && count($oids) > 1 && $response->getExitCode() !== 0 && preg_match('/Unknown Object Identifier|Cannot find module/', $response->stderr)) {
                Log::warning('SNMP scalar batch failed, retrying missing oids individually: ' . trim($response->stderr));
                foreach ($oids as $oid) {
                    if (! isset($values[$oid]) && ! isset($values["$oid.0"])) {
                        $values += SnmpQuery::cache()->options($flags)->numeric(false)->get($oid)->throwIfConnectionError()->values();
                    }
                }
            }

            foreach ($oids as $oid) {
                $walked[$oid] = $values[$oid] ?? $values["$oid.0"] ?? [];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return string[]
     */
    private static function snmpFlags(string $oid, array $item): array
    {
        if (isset($item['snmp_flags'])) {
            $flags = Arr::wrap($item['snmp_flags']);
        } else {
            // mib names are kept in the output when the oid includes one
            $flags = [str_contains($oid, '::') ? '-OteQUSab' : '-OteQUsab', '-Pu'];
        }

        if (! isset($item['snmp_no_Ih_flag'])) {
            $flags[] = '-Ih';
        }

        return $flags;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function isScalarItem(array $item): bool
    {
        return ! isset($item['oid']) && isset($item['value']);
    }

    /**
     * A numeric oid or a textual oid with a numeric instance suffix
     */
    private static function isScalarOid(string $oid): bool
    {
        return (bool) preg_match('/^([\w-]+::[\w-]+|\.\d+)(\.\d+)+$/', $oid);
    }

    /**
     * The oids a yaml item uses to fill its fields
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
        return array_unique(array_map(fn (string $reference): ?string => preg_replace('/:\d+(-\d+)?$/', '', $reference), $references));
    }

    /**
     * Fetch the rows of a yaml item, loading the data into $fetchedData too.
     *
     * @param  array<string, mixed>  $yamlItem
     * @param  array<int|string, mixed>  $fetchedData
     * @return array<int|string, array<string, mixed>|string> rows by index, the value itself for numeric oids
     */
    private function fetchItem(array $yamlItem, array &$fetchedData): array
    {
        // if a table is given fetch it otherwise, fetch scalar or table columns individually
        if (isset($yamlItem['oid'])) {
            if (Oid::of($yamlItem['oid'])->isNumeric()) {
                $oids = [];
                $numeric_oids = $yamlItem['oid'];
            } else {
                $oids = $yamlItem['oid'];
                $numeric_oids = [];
            }
        } else {
            [$numeric_oids, $oids] = collect($yamlItem)->only(collect($this->fields)->where('isOid')->keys())
                ->partition(fn ($oid): bool => Oid::of($oid)->isNumeric())->toArray();
        }

        $snmp_data = [];
        if (! empty($numeric_oids)) {
            $snmp_data = $this->snmpQuery($yamlItem)->numeric()->get($numeric_oids)->values();
            $fetchedData = array_merge($fetchedData, $snmp_data);
        }

        if (! empty($oids)) {
            $response = $this->snmpQuery($yamlItem, enumStrings: true)->walk($oids);
            $response->valuesByIndex($snmp_data); // load into the $snmp_data array
            $response->valuesByIndex($fetchedData); // load into the $fetchedData array
        }

        return $snmp_data;
    }

    /**
     * The rows of a yaml item from walked/fetched data, the rows of all oids of the item are merged.
     * Scalar items (without oid) produce a single row keyed by their instance suffix.
     *
     * @param  array<string, mixed>  $yamlItem
     * @param  array<string, array<int|string, mixed>|string>  $walked
     * @return array<int|string, array<string, mixed>>
     */
    private function walkedRows(array $yamlItem, array $walked): array
    {
        if (self::isScalarItem($yamlItem)) {
            $oid = $yamlItem['value'];
            $index = Oid::of($oid)->isNumeric() ? Str::afterLast($oid, '.') : Str::after($oid, '.');
            $value = $walked[$oid] ?? null;
            if (is_array($value)) {
                $value = $value[$index][$oid] ?? $value[$index][Str::before($oid, '.')] ?? null;
            }

            return is_scalar($value) ? [$index => [$oid => $value]] : [];
        }

        $rows = [];

        foreach (Arr::wrap($yamlItem['oid'] ?? []) as $oid) {
            foreach ($walked[$oid] ?? [] as $index => $row) {
                $rows[$index] = array_merge($rows[$index] ?? [], (array) $row);
            }
        }

        return $rows;
    }

    /**
     * Check the skip rules of the yaml against the value of a row.
     * Rows of numeric oids are the value itself, they have no value to compare.
     *
     * @param  array<string, mixed>|string  $row
     * @param  array<string, mixed>  $yamlItem
     * @param  array<string, mixed>  $yaml
     * @param  array<int|string, mixed>  $fetchedData
     */
    protected function canSkipItem(array|string $row, int|string $index, array $yamlItem, array $yaml, array $fetchedData): bool
    {
        $value = is_array($row) ? $row[$yamlItem['value'] ?? $yamlItem['oid'] ?? ''] ?? null : null;

        return YamlDiscovery::canSkipItem($value, $index, $yamlItem, $yaml, $fetchedData);
    }

    /**
     * @param  array<string, mixed>  $yaml
     */
    private function preFetch(array $yaml): array
    {
        $data = $yaml['additional_oids'] ?? $yaml['pre-cache'] ?? [];

        if (empty($data['oids'])) {
            return [];
        }

        if (isset($yaml['pre-cache'])) {
            Eventlog::log('This device discovery yaml is using deprecated pre-cache key, use additional_oids instead.  pre-cache will be removed in a future version.');
        }

        return $this->snmpQuery($data, enumStrings: true)->walk($data['oids'])->valuesByIndex();
    }

    /**
     * Build an snmp query for a yaml section. Indexes are numeric (so numeric oids can be built from them) unless
     * snmp_flags override the options. Display hints are always disabled to match the raw values seen when polling.
     *
     * @param  array{snmp_flags?: string|string[]}  $yaml
     */
    private function snmpQuery(array $yaml, bool $enumStrings = false): SnmpQueryInterface
    {
        if (isset($yaml['snmp_flags'])) {
            return SnmpQuery::options($yaml['snmp_flags'])->displayHints(false);
        }

        $query = $enumStrings ? SnmpQuery::enumStrings() : SnmpQuery::make();

        return $query->numericIndex()->displayHints(false);
    }

    /**
     * @param  array<string, mixed>  $modelAttributes
     * @param  array<string, mixed>  $yaml
     */
    private function fillNumericOids(array &$modelAttributes, array $yaml, int|string $index): bool
    {
        $num_oid_found = false;

        foreach ($this->fields as $field) {
            if ($field->isOid) {
                $num_oid = null;
                [$field_name, $column_name] = $field->getNumericNames();

                if (call_user_func($field->should_poll, $this)) {
                    if (isset($yaml[$field_name])) {
                        $num_oid = SimpleTemplate::parse($yaml[$field_name], ['index' => $index]);
                        $num_oid_found = true;
                    } elseif (isset($yaml[$field->key])) {
                        if (Oid::of($yaml[$field->key])->isNumeric()) {
                            // if numeric, assume it is a scalar, not a table
                            $num_oid = $yaml[$field->key];
                            $num_oid_found = true;
                        } else {
                            Log::debug("$field_name should be added to the discovery yaml to increase discovery performance");
                            try {
                                // scalar textual oid already includes its instance suffix
                                if (! isset($yaml['oid']) && str_ends_with((string) $yaml[$field->key], '.' . $index)) {
                                    $num_oid = Oid::of($yaml[$field->key])->toNumeric();
                                } elseif (Oid::of($index)->isNumeric()) {
                                    // if index is numeric, exclude it so we can cache the translation
                                    $num_oid = Oid::of($yaml[$field->key])->toNumeric() . '.' . $index;
                                } else {
                                    $num_oid = Oid::of($yaml[$field->key] . '.' . $index)->toNumeric();
                                }

                                $num_oid_found = true;
                            } catch (InvalidOidException $e) {
                                Log::critical($e->getMessage());
                            }
                        }
                    }
                }

                $modelAttributes[$column_name] = $num_oid;
            }
        }

        return $num_oid_found;
    }
}
