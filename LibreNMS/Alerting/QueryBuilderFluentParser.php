<?php

/**
 * QueryBuilderFluentParser.php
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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2019 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Alerting;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Util\IP;
use Log;

class QueryBuilderFluentParser extends QueryBuilderParser
{
    /**
     * Convert the query builder rules to a Laravel Fluent builder
     */
    public function toQuery(): ?Builder
    {
        if (empty($this->builder) || ! array_key_exists('condition', $this->builder)) {
            return null;
        }

        $query = DB::table('devices');

        $this->joinTables($query);

        $this->parseGroupToQuery($query, $this->builder);

        return $query;
    }

    /**
     * Find the first problem with the CIDR rules, recursing into nested rule groups
     *
     * @return string|null a description of the problem, or null when every CIDR rule is valid
     */
    public static function findInvalidCidrRule(mixed $rules): ?string
    {
        if (! is_array($rules)) {
            return null;
        }

        foreach ($rules['rules'] ?? [] as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            if (array_key_exists('condition', $rule)) {
                $invalid = self::findInvalidCidrRule($rule);
                if ($invalid !== null) {
                    return $invalid;
                }

                continue;
            }

            if (! in_array($rule['operator'] ?? '', ['in_cidr', 'not_in_cidr'], true)) {
                continue;
            }

            $field = is_string($rule['field'] ?? null) ? $rule['field'] : '';

            if (! in_array($field, QueryBuilderFilter::CIDR_FIELDS, true)) {
                return "Field '$field' does not support CIDR matching";
            }

            $value = $rule['value'] ?? null;

            if (! self::isValidCidrValue($value)) {
                return is_string($value)
                    ? "'$value' is not a valid CIDR network or range"
                    : 'CIDR rule value must be a string';
            }
        }

        return null;
    }

    private static function isValidCidrValue(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        try {
            IP::parseRange($value);
        } catch (InvalidIpException) {
            return false;
        }

        return true;
    }

    /**
     * @param  array{condition: string, rules: array<array{field: string, operator: string, value: mixed}>}  $rule
     * @param  string|null  $parent_condition  AND or OR  (for root, this should be null)
     */
    protected function parseGroupToQuery(Builder $query, array $rule, ?string $parent_condition = null): Builder
    {
        return $query->where(function ($query) use ($rule): void {
            foreach ($rule['rules'] as $group_rule) {
                if (array_key_exists('condition', $group_rule)) {
                    $this->parseGroupToQuery($query, $group_rule, $rule['condition']);
                } else {
                    $this->parseRuleToQuery($query, $group_rule, $rule['condition']);
                }
            }
        }, null, null, $parent_condition ?? $rule['condition']);
    }

    /**
     * @param  array{field: string, operator: string, value: mixed}  $rule
     * @param  string  $condition  AND or OR
     */
    protected function parseRuleToQuery(Builder $query, array $rule, string $condition): Builder
    {
        [$field, $op, $value] = $this->expandRule($rule);

        switch ($op) {
            case 'equal':
            case 'not_equal':
            case 'less':
            case 'less_or_equal':
            case 'greater':
            case 'greater_or_equal':
            case 'regex':
            case 'not_regex':
                return $query->where($field, self::$operators[$op], $value, $condition);
            case 'contains':
            case 'not_contains':
                return $query->where($field, self::$operators[$op], "%$value%", $condition);
            case 'begins_with':
            case 'not_begins_with':
                return $query->where($field, self::$operators[$op], "$value%", $condition);
            case 'ends_with':
            case 'not_ends_with':
                return $query->where($field, self::$operators[$op], "%$value", $condition);
            case 'is_empty':
            case 'is_not_empty':
                return $query->where($field, self::$operators[$op], '');
            case 'is_null':
            case 'is_not_null':
                return $query->whereNull($field, $condition, $op === 'is_not_null');
            case 'between':
            case 'not_between':
                return $query->whereBetween($field, $value, $condition, $op === 'not_between');
            case 'in':
            case 'not_in':
                $values = preg_split('/[, ]/', (string) $value);
                if ($values !== false) {
                    return $query->whereIn($field, $values, $condition, $op === 'not_in');
                }
                Log::error('Could not parse in values, use comma or space delimiters');
                break;
            case 'in_cidr':
            case 'not_in_cidr':
                if (! in_array($field, QueryBuilderFilter::CIDR_FIELDS, true)) {
                    Log::error('Invalid field for CIDR operation: ' . (is_string($field) ? $field : gettype($field)));

                    break;
                }

                try {
                    [$first, $last] = IP::parseRange((string) $value);
                } catch (InvalidIpException) {
                    Log::error('Invalid IP value in rule: ' . $value);

                    return $query->whereRaw('1 = 0', [], $condition);
                }

                return $query->whereNested(
                    function (Builder $q) use ($field, $first, $last): void {
                        // devices.ip is varbinary holding packed addresses. OCTET_LENGTH
                        // separates IPv4 (4 bytes) from IPv6 (16 bytes) and has no fluent
                        // equivalent, so the fixed column is inlined here; values are bound.
                        $q->whereRaw('OCTET_LENGTH(devices.ip) = ?', [strlen($first)])
                            ->whereBetween($field, [$first, $last]);
                    },
                    $condition . ($op === 'not_in_cidr' ? ' not' : ''),
                );
            default:
                Log::error('Unhandled QueryBuilderFluentParser operation: ' . $op);
        }

        return $query;
    }

    /**
     * Extract field, operator and value from the rule and expand macros and raw values
     *
     * @param  array{field: string, operator: string, value: mixed}  $rule
     * @return array{0: string, 1: string, 2: mixed} [field, operator, value]
     */
    protected function expandRule(array $rule): array
    {
        $field = $rule['field'];
        if (Str::startsWith($field, 'macros.')) {
            $field = DB::raw($this->expandMacro($field));
        }

        $op = $rule['operator'];

        $value = $rule['value'];
        if (is_string($value) && Str::startsWith($value, '`') && Str::endsWith($value, '`')) {
            $value = DB::raw($this->expandMacro(trim($value, '`')));
        }

        return [$field, $op, $value];
    }

    protected function joinTables(Builder $query): Builder
    {
        if (! isset($this->builder['joins'])) {
            $this->generateJoins();
        }

        foreach ($this->builder['joins'] as $join) {
            [$rightTable, $left, $right] = $join;
            $query->leftJoin($rightTable, $left, $right);
        }

        return $query;
    }

    /**
     * Generate the joins for this rule and store them in the rule.
     * This is an expensive operation.
     */
    public function generateJoins(): static
    {
        $joins = [];
        foreach ($this->generateGlue() as $glue) {
            [$left, $right] = explode(' = ', (string) $glue, 2);
            if (Str::contains($right, '.')) { // last line is devices.device_id = ? for alerting... ignore it
                [$leftTable, $leftKey] = explode('.', $left);
                [$rightTable, $rightKey] = explode('.', $right);
                $target_table = ($rightTable !== 'devices' ? $rightTable : $leftTable);  // don't try to join devices

                $joins[] = [$target_table, $left, $right];
            }
        }

        $this->builder['joins'] = $joins;

        return $this;
    }
}
