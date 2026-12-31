<?php

namespace App\Models\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

trait Filterable
{
    /**
     * @var array<string, array{operator?: string, wildcard?: string, not?: bool, null?: bool, set?: bool}>
     */
    protected static array $operatorMap = [
        // Standard Comparison
        'eq' => ['operator' => '='],
        'neq' => ['operator' => '=', 'not' => true],
        'gt' => ['operator' => '>'],
        'gte' => ['operator' => '>='],
        'lt' => ['operator' => '<'],
        'lte' => ['operator' => '<='],

        // String Pattern Matching
        'contains' => ['operator' => 'like', 'wildcard' => '%?%'],
        'not_contains' => ['operator' => 'like', 'wildcard' => '%?%', 'not' => true],
        'starts_with' => ['operator' => 'like', 'wildcard' => '?%'],
        'ends_with' => ['operator' => 'like', 'wildcard' => '%?'],

        // Null / Existence Checks
        'is_empty' => ['null' => true],
        'is_not_empty' => ['null' => true, 'not' => true],

        // Set Comparisons
        'in' => ['set' => true],
        'not_in' => ['set' => true, 'not' => true],
    ];

    /**
     * Apply filters from the request to the query, only on the fields listed in $filterable.
     *
     * @param  Builder<static>  $query
     * @param  array<string, array<string, mixed>>  $filters
     * @return Builder<static>
     */
    protected function scopeApplyFilters(Builder $query, array $filters): Builder
    {
        $filterable = property_exists($this, 'filterable') ? $this->filterable : [];

        foreach ($filters as $field => $operators) {
            if (! in_array($field, $filterable)) {
                Log::debug("Field '$field' not filterable in " . $this::class);

                continue;
            }
            if (! is_array($operators)) {
                Log::debug('Invalid operators format ' . $this::class);

                continue;
            }

            foreach ($operators as $op => $value) {
                if (! isset(static::$operatorMap[$op])) {
                    Log::debug("Invalid filter operator '$op' in " . $this::class);

                    continue;
                }

                $this->scopeApplyFilter($query, (string) $field, $op, $value);
            }
        }

        return $query;
    }

    /**
     * Apply one filter to a column, a relation column (relation.column) or a custom filter
     * method such as filterSearch(). The field is not checked against $filterable, the
     * caller decides which fields may be filtered, such as the v1 API resource fields.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     *
     * @throws InvalidArgumentException when the operator is not supported
     */
    protected function scopeApplyFilter(Builder $query, string $field, string $operator, mixed $value): Builder
    {
        $config = static::$operatorMap[$operator] ?? throw new InvalidArgumentException("Invalid filter operator '$operator'");

        // Check for Custom Filter Method (e.g., filterState)
        $customMethod = 'filter' . Str::studly(str_replace('.', '_', $field));
        if (method_exists($this, $customMethod)) {
            $this->{$customMethod}($query, $value, $config);
        } elseif (str_contains($field, '.')) {
            $this->applyRelationFilter($query, $field, $value, $config);
        } else {
            $this->applyQueryLogic($query, $this->qualifyColumn($field), $value, $config);
        }

        return $query;
    }

    /**
     * @param  Builder<static>  $query
     * @param  scalar|scalar[]  $value
     * @param  array{operator?: string, wildcard?: string, not?: bool, null?: bool, set?: bool}  $config
     */
    protected function applyFilterSearch(array $columns, Builder $query, mixed $value, array $config): void
    {
        $not = $config['not'] ?? false;

        $query->where(function (Builder $q) use ($columns, $value, $config, $not): void {
            foreach ($columns as $field) {
                $boolean = $not ? 'and' : 'or';

                str_contains($field, '.')
                    ? $this->applyRelationFilter($q, $field, $value, $config, $boolean)
                    : $this->applyQueryLogic($q, $this->qualifyColumn($field), $value, $config, $boolean);
            }
        });
    }

    /**
     * Helper to build complex filters based on a value-to-logic mapping.
     *
     * @param  Builder<static>  $query
     * @param  scalar|scalar[]  $value
     * @param  array{operator?: string, wildcard?: string, not?: bool, null?: bool, set?: bool}  $config
     * @param  callable  $mapper  Accepts value and modifies the query
     */
    protected function applyMappedFilter(Builder $query, mixed $value, array $config, callable $mapper): void
    {
        $values = is_array($value) ? $value : explode(',', (string) $value);
        $not = $config['not'] ?? false;

        $query->{$not ? 'whereNot' : 'where'}(function (Builder $group) use ($values, $mapper): void {
            foreach ($values as $v) {
                $group->orWhere(fn (Builder $q) => $mapper($q, $v));
            }
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  scalar|scalar[]  $value
     * @param  array{operator?: string, wildcard?: string, not?: bool, null?: bool, set?: bool}  $config
     * @param  'and'|'or'  $boolean
     */
    protected function applyQueryLogic(Builder $query, string $field, mixed $value, array $config, string $boolean = 'and'): void
    {
        $not = $config['not'] ?? false;

        if ($config['null'] ?? false) {
            $query->where(function (Builder $q) use ($field, $not): void {
                $not
                    ? $q->whereNotNull($field)->where($field, '!=', '')
                    : $q->whereNull($field)->orWhere($field, '=', '');
            }, boolean: $boolean);

            return;
        }

        if ($config['set'] ?? false) {
            $values = is_array($value) ? $value : explode(',', (string) $value);
            $query->whereIn($field, $values, $boolean, $not);

            return;
        }

        if (isset($config['wildcard'])) {
            $value = str_replace('?', $value, $config['wildcard']);
        }

        $not ? $query->whereNot($field, $config['operator'], $value, $boolean)
            : $query->where($field, $config['operator'], $value, $boolean);
    }

    /**
     * @param  Builder<static>  $query
     * @param  scalar|scalar[]  $value
     * @param  array{operator?: string, wildcard?: string, not?: bool, null?: bool, set?: bool}  $config
     * @param  'and'|'or'  $boolean
     */
    protected function applyRelationFilter(Builder $query, string $field, mixed $value, array $config, string $boolean = 'and'): void
    {
        $parts = explode('.', $field);
        $column = array_pop($parts);
        $relation = implode('.', $parts);

        $not = $config['not'] ?? false;

        if ($config['null'] ?? false) {
            $not
                ? ($boolean === 'or' ? $query->orWhereHas($relation) : $query->whereHas($relation))
                : ($boolean === 'or' ? $query->orWhereDoesntHave($relation) : $query->whereDoesntHave($relation));

            return;
        }

        // Callback to apply the logic inside the relationship scope
        $callback = function (Builder $q) use ($column, $value, $config): void {
            // When negating a relation (whereDoesntHave), we must use "positive" internal logic
            $internalConfig = $config;
            $internalConfig['not'] = false;
            $this->applyQueryLogic($q, $column, $value, $internalConfig);
        };

        if ($not) {
            $boolean === 'or'
                ? $query->orWhereDoesntHave($relation, $callback)
                : $query->whereDoesntHave($relation, $callback);
        } else {
            $boolean === 'or'
                ? $query->orWhereHas($relation, $callback)
                : $query->whereHas($relation, $callback);
        }
    }

    /**
     * @return array{
     * filter: list<string>,
     * 'filter.*': array{0: string, 1: string, 2: \Closure(string, mixed, \Closure(string): void): void},
     * 'filter.*.*': array{0: string, 1: string, 2: \Closure(string, mixed, \Closure(string): void): void}
     * }
     */
    public static function filterValidationRules(): array
    {
        return [
            'filter' => ['nullable', 'array'],
            'filter.*' => [
                'bail',
                'array',
                function ($attribute, $value, $fail): void {
                    foreach (array_keys($value) as $operator) {
                        if (! isset(static::$operatorMap[$operator])) {
                            $fail("The operator '$operator' is not supported.");
                        }
                    }
                },
            ],
            'filter.*.*' => [
                'nullable',
                'max:255',
                function ($attribute, $value, $fail): void {
                    // only set operators take a list, and only a flat list of scalars
                    $isSet = static::$operatorMap[Str::afterLast($attribute, '.')]['set'] ?? false;
                    if (is_array($value) ? (! $isSet || ! empty(array_filter($value, fn ($v): bool => ! is_scalar($v)))) : ! is_scalar($value)) {
                        $fail("The $attribute value is invalid.");
                    }
                },
            ],
        ];
    }
}
