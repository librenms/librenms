<?php

namespace App\Http\Resources\Api\V1\Fields;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * A value stored as a code and shown as a name, such as 2 for muteAlerts.
 * Filters accept the names.
 */
final class NamedValueField extends Field
{
    /**
     * @param  array<string, int|string>  $values  API name => stored value
     */
    public function __construct(string $name, string $column, private readonly array $values)
    {
        parent::__construct($name, $column);
    }

    public function value(Model $model): ?string
    {
        $value = parent::value($model);
        $stored = $value instanceof BackedEnum ? $value->value : $value;

        return array_search($stored, $this->values, true) ?: null;
    }

    /**
     * Only equality and set operators, the names have no order.
     */
    protected function filterValue(mixed $value, string $operator): mixed
    {
        if (! in_array($operator, ['eq', 'neq', 'in', 'not_in'], true)) {
            $this->invalidFilter($operator);
        }

        return $this->convertFilterValue($value, $operator, fn (mixed $name): int|string|null => is_string($name) ? $this->values[$name] ?? null : null);
    }
}
