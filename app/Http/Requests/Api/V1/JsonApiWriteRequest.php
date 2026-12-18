<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Http\Resources\Api\V1\JsonApiResource;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A JSON:API document that creates or updates one resource.
 *
 * The record being updated is the last model bound in the route, creating has none.
 * An update is checked as the record will be after it: attributes the document leaves
 * out keep their current values, and relationships it leaves out are unchanged.
 *
 * Validation errors are 422 with a pointer such as /data/attributes/title. A document
 * for another type, or another id than the URL, is a 409 conflict, and client
 * generated ids are not supported (403), as JSON:API requires.
 */
abstract class JsonApiWriteRequest extends FormRequest
{
    /**
     * The resource this request writes, its fields name the attributes.
     *
     * @return class-string<JsonApiResource>
     */
    abstract protected function resource(): string;

    /**
     * Validation rules by attribute name, such as 'title' => ['required', 'string'].
     *
     * @return array<string, mixed>
     */
    abstract protected function attributeRules(): array;

    /**
     * The resource's to-many relationships a client may replace.
     *
     * @return list<string>
     */
    protected function writableRelationships(): array
    {
        return [];
    }

    /**
     * Attributes the resource shows that can't be written. They are ignored, so a
     * fetched resource can be changed and sent back.
     *
     * @return list<string>
     */
    protected function readOnlyAttributes(): array
    {
        return [];
    }

    /**
     * The record being updated, null when creating.
     */
    public function record(): ?Model
    {
        $route = $this->route();
        $parameters = $route instanceof Route ? $route->parameters() : [];

        $model = array_last(array_filter($parameters, fn (mixed $parameter): bool => $parameter instanceof Model));

        return $model instanceof Model ? $model : null;
    }

    public function type(): string
    {
        return $this->resourceFor($this->resource())->toType($this);
    }

    /**
     * The validated attributes, by attribute name.
     *
     * @return array<string, mixed>
     */
    public function resourceAttributes(): array
    {
        return $this->validated('data.attributes', []);
    }

    /**
     * The validated ids of a relationship, null when the document leaves it unchanged.
     *
     * @return list<string>|null
     */
    public function relatedIds(string $relationship): ?array
    {
        $identifiers = $this->validated("data.relationships.$relationship.data");

        return is_array($identifiers) ? array_column($identifiers, 'id') : null;
    }

    protected function prepareForValidation(): void
    {
        $data = $this->input('data');
        if (! is_array($data)) {
            return;
        }

        $attributes = $data['attributes'] ?? [];
        if (is_array($attributes)) {
            $attributes = Arr::except($attributes, $this->readOnlyAttributes());
            $record = $this->record();
            $data['attributes'] = $record instanceof Model ? array_merge($this->currentAttributes($record), $attributes) : $attributes;
            $this->merge(['data' => $data]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $resource = $this->resourceFor($this->resource());
        $names = array_diff(array_map(fn (Field $field): string => $field->name, $resource->fields()), $this->readOnlyAttributes());

        $rules = [
            'data' => ['required', 'array'],
            'data.type' => ['required', 'string'],
            'data.id' => $this->record() instanceof Model ? ['required', 'string'] : ['prohibited'],
            'data.attributes' => ['array:' . implode(',', $names)],
            'data.relationships' => ['array:' . implode(',', $this->writableRelationships())],
        ];

        foreach ($this->attributeRules() as $name => $attributeRules) {
            $rules["data.attributes.$name"] = $attributeRules;
        }

        foreach ($this->writableRelationships() as $name) {
            $related = $this->resource()::relationship($name)->resource;
            $path = "data.relationships.$name";
            $rules[$path] = ['array:data'];
            $rules["$path.data"] = ["present_with:$path", 'list'];
            $rules["$path.data.*"] = ['array:type,id'];
            $rules["$path.data.*.type"] = ['required', Rule::in([$this->resourceFor($related)->toType($this)])];
            $rules["$path.data.*.id"] = ['bail', 'required', 'string', $this->viewable($related::$model)];
        }

        return $rules;
    }

    /**
     * Runs once the user is authorized, before the rules are checked.
     */
    public function withValidator(Validator $validator): void
    {
        $include = $this->query('include');
        if ($include !== null && ! is_string($include)) {
            throw ValidationException::withMessages(['include' => 'The include parameter must be a string.'])->status(400);
        }

        $includes = array_filter(explode(',', $include ?? ''));
        $unsupported = array_diff($includes, $this->resourceFor($this->resource())->includes());
        if ($unsupported !== []) {
            throw ValidationException::withMessages(['include' => 'Unsupported include: ' . implode(', ', $unsupported)])->status(400);
        }

        $data = $this->input('data');
        if (! is_array($data)) {
            return;
        }

        $type = $this->type();
        if (isset($data['type']) && $data['type'] !== $type) {
            abort(409, "The resource type must be $type.");
        }

        $record = $this->record();
        if (! $record instanceof Model && isset($data['id'])) {
            abort(403, 'Client generated ids are not supported.');
        }

        if ($record instanceof Model && isset($data['id']) && $data['id'] !== (string) $record->getKey()) {
            abort(409, 'The resource id must match the URL.');
        }
    }

    /**
     * The record's writable attributes as the resource shows them.
     *
     * @return array<string, mixed>
     */
    private function currentAttributes(Model $record): array
    {
        $attributes = Arr::except($this->resourceFor($this->resource(), $record)->toAttributes($this), $this->readOnlyAttributes());

        return array_map(function (Closure $value): mixed {
            $value = $value();

            return $value instanceof DateTimeInterface ? $value->format(DATE_RFC3339) : $value;
        }, $attributes);
    }

    /**
     * A related id must name a record the user may view. Missing and hidden records get the
     * same message, so the error doesn't reveal which ids exist.
     *
     * @param  class-string<Model>  $model
     */
    private function viewable(string $model): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($model): void {
            $record = ctype_digit((string) $value) ? $model::query()->find($value) : null;

            if (! $record instanceof Model || Gate::forUser($this->user())->denies('view', $record)) {
                $fail("No related record has id $value.");
            }
        };
    }

    /**
     * @param  class-string<JsonApiResource>  $resource
     */
    private function resourceFor(string $resource, ?Model $model = null): JsonApiResource
    {
        return new $resource($model ?? new ($resource::$model));
    }
}
