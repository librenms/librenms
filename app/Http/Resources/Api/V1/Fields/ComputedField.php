<?php

namespace App\Http\Resources\Api\V1\Fields;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Computed by the resource, without a column to sort or filter on.
 */
final class ComputedField extends Field
{
    /**
     * @param  Closure(): mixed  $compute  bound to the resource, so it already knows the model
     */
    public function __construct(string $name, private readonly Closure $compute)
    {
        parent::__construct($name, null);
    }

    public function value(Model $model): mixed
    {
        return ($this->compute)();
    }
}
