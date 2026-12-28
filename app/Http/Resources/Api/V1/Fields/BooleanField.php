<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Fields;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Stored as 1 or 0, which may be the opposite of the attribute, such as disabled for isMonitored.
 */
final class BooleanField extends Field
{
    public function __construct(string $name, string $column, private readonly bool $inverted)
    {
        parent::__construct($name, $column);
    }

    public function value(Model $model): bool
    {
        return (bool) parent::value($model) !== $this->inverted;
    }

    public function sort(Builder $query, bool $descending): void
    {
        parent::sort($query, $descending !== $this->inverted);
    }

    /**
     * Only equality and set operators, an ordering of true and false has no meaning.
     */
    protected function filterValue(mixed $value, string $operator): mixed
    {
        if (! in_array($operator, ['eq', 'neq', 'in', 'not_in'], true)) {
            $this->invalidFilter($operator);
        }

        return $this->convertFilterValue($value, $operator, function (mixed $value): ?int {
            $bool = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

            return $bool === null ? null : (int) ($bool !== $this->inverted);
        });
    }
}
