<?php

namespace App\Http\Resources\Api\V1\Fields;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * A resource attribute. The API name is mapped to the column once, here, and the
 * attribute value, sort and filter are all derived from that mapping.
 */
class Field
{
    public private(set) bool $sortable = false;
    public private(set) bool $filterable = false;

    protected function __construct(
        public readonly string $name,
        protected readonly ?string $column,
    ) {
    }

    /**
     * The column's value as is.
     */
    public static function attribute(string $name, string $column): self
    {
        return new self($name, $column);
    }

    /**
     * A true or false value, inverted when the column stores the opposite, such as disabled for isMonitored.
     */
    public static function boolean(string $name, string $column, bool $inverted = false): BooleanField
    {
        return new BooleanField($name, $column, $inverted);
    }

    /**
     * A MAC address stored as 12 hex digits, filters accept any common notation.
     */
    public static function mac(string $name, string $column): MacField
    {
        return new MacField($name, $column);
    }

    /**
     * A value stored as a code and shown as a name, filters accept the names.
     *
     * @param  array<string, int|string>  $values  API name => stored value
     */
    public static function named(string $name, string $column, array $values): NamedValueField
    {
        return new NamedValueField($name, $column, $values);
    }

    /**
     * A computed value, it has no column so it can't be sorted or filtered.
     * The closure belongs to the resource, such as $this->getLabel(...).
     *
     * @param  Closure(): mixed  $value
     */
    public static function computed(string $name, Closure $value): ComputedField
    {
        return new ComputedField($name, $value);
    }

    public function sortable(): static
    {
        $this->column();
        $this->sortable = true;

        return $this;
    }

    public function filterable(): static
    {
        $this->column();
        $this->filterable = true;

        return $this;
    }

    public function column(): string
    {
        return $this->column ?? throw new LogicException("The $this->name field has no column");
    }

    public function value(Model $model): mixed
    {
        return $model->getAttribute($this->column());
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    public function sort(Builder $query, bool $descending): void
    {
        $query->orderBy($query->qualifyColumn($this->column()), $descending ? 'desc' : 'asc');
    }

    /**
     * Apply filter[name][operator]=value with the model's Filterable operators. The resource's
     * filterable fields decide what may be filtered, the model's $filterable list is not used.
     * An empty value, such as filter[name]=, means null for eq and neq. is_empty and is_not_empty
     * ignore the value, other operators need one.
     *
     * @param  Builder<covariant Model>  $query  a query for a model using Filterable
     *
     * @throws ValidationException when the value or the operator is not supported
     */
    public function filter(Builder $query, string $operator, mixed $value): void
    {
        if ($value === null && ! in_array($operator, ['eq', 'neq', 'is_empty', 'is_not_empty'], true)) {
            $this->invalidFilter($operator);
        }

        $query->applyFilter($this->column(), $operator, $this->filterValue($value, $operator)); // @phpstan-ignore method.notFound (Filterable)
    }

    /**
     * The Filterable value for filter[name][operator]=value.
     *
     * @throws ValidationException when the value or the operator is not supported
     */
    protected function filterValue(mixed $value, string $operator): mixed
    {
        return $value;
    }

    /**
     * Convert each value of a set operator, or the single value.
     * Converted values are no longer strings, so set operator lists are split first.
     *
     * @param  Closure(mixed): mixed  $convert  returns null for an invalid value
     */
    protected function convertFilterValue(mixed $value, string $operator, Closure $convert): mixed
    {
        if (in_array($operator, ['in', 'not_in'], true) && is_string($value)) {
            $value = explode(',', $value);
        }

        $converted = is_array($value) ? array_map($convert, array_values($value)) : $convert($value);

        if ($converted === null || (is_array($converted) && in_array(null, $converted, true))) {
            $this->invalidFilter($operator);
        }

        return $converted;
    }

    protected function invalidFilter(string $operator): never
    {
        throw ValidationException::withMessages(["filter.$this->name" => "Invalid $operator filter: $this->name"])->status(400);
    }
}
