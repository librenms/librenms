<?php

/**
 * FieldDefinition.php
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\View\FieldSchema;

use Illuminate\Validation\Rule;
use LibreNMS\Enum\SecretType;

class FieldDefinition
{
    /**
     * @param  array<string|int, mixed>|null  $options
     * @param  array<string, mixed>|null  $visibleIf
     * @param  array<int, string>|string|null  $rules
     * @param  array<string, mixed>|null  $fixedIf
     * @param  SecretType[]|null  $secretTypes
     */
    public function __construct(
        public string $key,
        public string $type = 'text',
        public ?string $label = null,
        public mixed $default = null,
        public ?array $options = null,
        public ?array $visibleIf = null,
        public array|string|null $rules = null,
        public ?string $cast = null,
        public int|float|null $min = null,
        public int|float|null $max = null,
        public ?string $placeholder = null,
        public ?array $secretTypes = null,
        public ?array $fixedIf = null,
        public mixed $fixedValue = null,
    ) {
    }

    public static function make(string $key, string $type = 'text'): static
    {
        return new static(key: $key, type: $type);
    }

    public function label(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function default(mixed $default): static
    {
        $this->default = $default;

        return $this;
    }

    /**
     * @param  array<string|int, mixed>|null  $options
     */
    public function options(?array $options): static
    {
        $this->options = $options;

        return $this;
    }

    /**
     * @param  array<string, mixed>|null  $visibleIf
     */
    public function visibleIf(?array $visibleIf): static
    {
        $this->visibleIf = $visibleIf;

        return $this;
    }

    /**
     * Show the select as the option for $value, disabled, when the conditions match.
     * Its own value is kept and submitted, whatever uses it must ignore it in that case.
     *
     * @param  array<string, mixed>  $conditions
     */
    public function fixedIf(array $conditions, mixed $value): static
    {
        $this->fixedIf = $conditions;
        $this->fixedValue = $value;

        return $this;
    }

    /**
     * @param  array<int, string>|string|null  $rules
     */
    public function rules(array|string|null $rules): static
    {
        $this->rules = $rules;

        return $this;
    }

    public function cast(?string $cast): static
    {
        $this->cast = $cast;

        return $this;
    }

    public function min(int|float|null $min): static
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|float|null $max): static
    {
        $this->max = $max;

        return $this;
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    /**
     * Only used with these types of secret, the form hides the field for other types.
     */
    public function forSecretTypes(SecretType ...$secretTypes): static
    {
        $this->secretTypes = $secretTypes;

        return $this;
    }

    public function getDefault(): mixed
    {
        $val = null;
        if ($this->default !== null) {
            $val = $this->default instanceof \Closure ? ($this->default)() : $this->default; // not is_callable(), 'MD5' is a function name
        } elseif (! empty($this->options)) {
            $val = array_key_first($this->options);
        }

        return $val !== null ? $this->castValue($val) : null;
    }

    /**
     * Return the placeholder string: explicit placeholder takes priority,
     * then a stringified default value if one is defined.
     */
    public function getPlaceholder(): ?string
    {
        if ($this->placeholder !== null) {
            return $this->placeholder;
        }

        $default = $this->getDefault();

        return $default !== null ? (string) $default : null;
    }

    /**
     * Explicit rules, or rules generated from the type, min, max and options.
     *
     * @return array<int, mixed>|string|null
     */
    public function getRules(): array|string|null
    {
        if ($this->rules !== null) {
            return is_array($this->rules) ? $this->rules : [$this->rules];
        }

        $generated = ['nullable'];
        if ($this->type === 'number') {
            $generated[] = $this->allowsDecimals() ? 'numeric' : 'integer';
            if ($this->min !== null) {
                $generated[] = 'min:' . $this->min;
            }
            if ($this->max !== null) {
                $generated[] = 'max:' . $this->max;
            }
        } elseif ($this->type === 'select' && ! empty($this->options)) {
            $generated[] = Rule::in(array_keys($this->options));
        } elseif ($this->type === 'checkbox') {
            $generated[] = 'boolean';
        } elseif (in_array($this->type, ['text', 'password'], true)) {
            $generated[] = 'string';
        }

        return $generated;
    }

    private function allowsDecimals(): bool
    {
        return in_array($this->cast, ['float', 'double'], true);
    }

    /**
     * Cast a value to the type of this field, null if it can't be.
     */
    public function castValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $targetType = $this->cast;

        if ($targetType === null) {
            if ($this->type === 'number') {
                $targetType = 'int';
            } elseif ($this->type === 'checkbox') {
                $targetType = 'bool';
            } elseif (in_array($this->type, ['text', 'password', 'select'], true)) {
                $targetType = 'string';
            }
        }

        return match ($targetType) {
            'int', 'integer' => (int) $value,
            'float', 'double' => (float) $value,
            'bool', 'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            'string' => (string) $value,
            'array' => (array) $value,
            default => $value,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchemaArray(): array
    {
        $array = [
            'type' => $this->type,
        ];

        if ($this->label !== null) {
            $array['label'] = $this->label;
        }

        $default = $this->getDefault();
        if ($default !== null) {
            $array['default'] = $default;
        }

        if ($this->options !== null) {
            $array['options'] = $this->options;
        }

        if ($this->visibleIf !== null) {
            $array['visible_if'] = $this->visibleIf;
        }

        if ($this->min !== null) {
            $array['min'] = $this->min;
        }

        if ($this->max !== null) {
            $array['max'] = $this->max;
        }

        if ($this->type === 'number' && $this->allowsDecimals()) {
            $array['step'] = 'any';
        }

        if ($this->getPlaceholder() !== null) {
            $array['placeholder'] = $this->getPlaceholder();
        }

        return $array;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchemaField(string $dataVar = 'formData'): array
    {
        return [
            ...$this->toSchemaArray(),
            'key' => $this->key,
            'field_type' => $this->type,
            'visible_if_expression' => $this->buildVisibleIfExpression($dataVar),
            'fixed_if_expression' => empty($this->fixedIf) ? null : static::buildVisibleIfExpressionFromArray($this->fixedIf, $dataVar),
            'fixed_text' => $this->fixedIf ? ($this->options[$this->fixedValue] ?? null) : null,
        ];
    }

    public function buildVisibleIfExpression(string $dataVar = 'formData'): ?string
    {
        if (empty($this->visibleIf)) {
            return null;
        }

        return static::buildVisibleIfExpressionFromArray($this->visibleIf, $dataVar);
    }

    /**
     * Build a JavaScript expression from a visible_if conditions array.
     *
     * @param  array<string, mixed>  $conditions
     */
    public static function buildVisibleIfExpressionFromArray(array $conditions, string $dataVar = 'formData'): ?string
    {
        if (empty($conditions)) {
            return null;
        }

        return collect($conditions)
            ->map(function (mixed $condVal, string $condKey) use ($dataVar): string {
                if (is_array($condVal) && isset($condVal['$in'])) {
                    return json_encode(array_values($condVal['$in'])) . '.includes(' . $dataVar . '[' . json_encode($condKey) . '])';
                }

                return $dataVar . '[' . json_encode($condKey) . '] === ' . json_encode($condVal);
            })->implode(' && ');
    }
}
