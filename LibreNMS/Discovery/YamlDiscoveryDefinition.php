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

use App\View\SimpleTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Device\YamlDiscovery;
use LibreNMS\Discovery\Yaml\YamlDiscoveryField;
use LibreNMS\Discovery\Yaml\YamlSnmpData;
use LibreNMS\Discovery\Yaml\YamlSnmpFetcher;
use LibreNMS\Exceptions\InvalidOidException;
use LibreNMS\Util\Oid;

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
     * When $data is omitted, the section's OIDs are fetched via YamlSnmpFetcher (used by mempools, processors, storage).
     * When $data is provided (see YamlSnmpFetcher::fetch()), items read their rows from it directly.
     *
     * @param  array<string, mixed>  $yaml
     * @param  array<string, mixed>  $attributes  default attributes of the models
     * @param  YamlSnmpData|array<string, mixed>|null  $data
     */
    public function discover($yaml, $attributes = [], YamlSnmpData|array|null $data = null): Collection
    {
        $models = new Collection;
        $oidFieldKeys = array_keys(array_filter($this->fields, fn (YamlDiscoveryField $field): bool => $field->isOid));

        if ($data === null) {
            $fetchedData = new YamlSnmpFetcher(
                numericEnums: false,
                throwOnConnectionError: false,
                resolveReferences: false,
            )->fetch([$yaml], oidFieldKeys: $oidFieldKeys);
        } elseif (is_array($data)) {
            $fetchedData = YamlSnmpData::fromArray($data);
        } else {
            $fetchedData = $data;
        }

        foreach ($yaml['data'] ?? [] as $yamlItem) {
            $snmp_data = $fetchedData->rowsFor($yamlItem, $oidFieldKeys);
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
                        $field->calculateValue($yamlItem, $fetchedData, (string) $index, $count);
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
     * Check the skip rules of the yaml against the value of a row.
     *
     * @param  array<string, mixed>|string  $row
     * @param  array<string, mixed>  $yamlItem
     * @param  array<string, mixed>  $yaml
     * @param  YamlSnmpData|array<int|string, mixed>  $fetchedData
     */
    protected function canSkipItem(array|string $row, int|string $index, array $yamlItem, array $yaml, YamlSnmpData|array $fetchedData): bool
    {
        $value = is_array($row) ? $row[$yamlItem['value'] ?? $yamlItem['oid'] ?? ''] ?? null : null;

        return YamlDiscovery::canSkipItem($value, $index, $yamlItem, $yaml, $fetchedData);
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
                    $oidValue = $yaml[$field->key] ?? ($field->key === 'value' ? ($yaml['oid'] ?? null) : null);

                    if (isset($yaml[$field_name])) {
                        $num_oid = SimpleTemplate::parse($yaml[$field_name], ['index' => $index]);
                        $num_oid_found = true;
                    } elseif (is_string($oidValue)) {
                        if (Oid::of($oidValue)->isNumeric()) {
                            // if numeric, assume it is a scalar, not a table
                            $num_oid = $oidValue;
                            $num_oid_found = true;
                        } else {
                            Log::debug("$field_name should be added to the discovery yaml to increase discovery performance");
                            try {
                                // scalar textual oid already includes its instance suffix
                                if (! isset($yaml['oid']) && str_ends_with($oidValue, '.' . $index)) {
                                    $num_oid = Oid::of($oidValue)->toNumeric();
                                } elseif (Oid::of((string) $index)->isNumeric()) {
                                    // if index is numeric, exclude it so we can cache the translation
                                    $num_oid = Oid::of($oidValue)->toNumeric() . '.' . $index;
                                } else {
                                    $num_oid = Oid::of($oidValue . '.' . $index)->toNumeric();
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
