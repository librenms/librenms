<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Middleware\EnforceJsonApi;
use App\Http\Resources\Api\V1\Fields\Field;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiRequest;
use Illuminate\Http\Resources\JsonApi\JsonApiResource as BaseJsonApiResource;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Base for v1 resources.
 *
 * Attributes, sorts and filters come from fields(), includes, related links and their
 * routes from relationships(), and links from the route names, see the jsonApiResource
 * route macro. Every relationship gets a related link, its data is only present when it
 * is included. Included resources are authorized with their own policy's view ability,
 * so a relationship never reveals more than its own endpoint would.
 */
abstract class JsonApiResource extends BaseJsonApiResource
{
    /**
     * The model this resource serves, related links look up their parent with its route binding.
     *
     * @var class-string<Model>
     */
    public static string $model;

    /**
     * The resource's attributes, in output order.
     *
     * @return list<Field>
     */
    abstract public function fields(): array;

    /**
     * The resource's relationships, in output order.
     *
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [];
    }

    public static function relationship(string $name): Relationship
    {
        foreach (static::relationships() as $relationship) {
            if ($relationship->name === $name) {
                return $relationship;
            }
        }

        throw new LogicException(static::class . " has no $name relationship");
    }

    /**
     * The to-one relationships, Laravel loads and includes these.
     *
     * @return array<string, class-string<JsonApiResource>>
     */
    final public function toRelationships(Request $request): array
    {
        $relationships = [];
        foreach (self::toOneRelationships() as $relationship) {
            $relationships[$relationship->name] = $relationship->resource;
        }

        return $relationships;
    }

    /**
     * @return list<Relationship>
     */
    private static function toOneRelationships(): array
    {
        return array_values(array_filter(static::relationships(), fn (Relationship $relationship): bool => ! $relationship->toMany));
    }

    /**
     * Values are resolved lazily, so fields left out by a sparse fieldset are never computed.
     *
     * @return array<string, \Closure(): mixed>
     */
    public function toAttributes(Request $request): array
    {
        $attributes = [];
        foreach ($this->fields() as $field) {
            $attributes[$field->name] = fn (): mixed => $field->value($this->model());
        }

        return $attributes;
    }

    /**
     * Sortable fields by name.
     *
     * @return array<string, Field>
     */
    public function sorts(): array
    {
        $sorts = [];
        foreach ($this->fields() as $field) {
            if ($field->sortable) {
                $sorts[$field->name] = $field;
            }
        }

        return $sorts;
    }

    /**
     * Filterable fields by name. Every resource can also be filtered by id, the key of
     * each to-one relationship, such as filter[device]=1, and search when the model has
     * a filterSearch() method.
     *
     * @return array<string, Field>
     */
    public function filters(): array
    {
        $model = $this->model();
        $filters = ['id' => Field::attribute('id', $model->getKeyName())];
        if (method_exists($model, 'filterSearch')) {
            $filters['search'] = Field::attribute('search', 'search');
        }

        foreach (self::toOneRelationships() as $relationship) {
            $relation = $model->{$relationship->name}();
            if ($relation instanceof BelongsTo) {
                $filters[$relationship->name] = Field::attribute($relationship->name, $relation->getForeignKeyName());
            }
        }

        foreach ($this->fields() as $field) {
            if ($field->filterable) {
                $filters[$field->name] = $field;
            }
        }

        return $filters;
    }

    /**
     * Relationship names that may be included.
     *
     * @return list<string>
     */
    public function includes(): array
    {
        return array_column(self::toOneRelationships(), 'name');
    }

    protected function model(): Model
    {
        assert($this->resource instanceof Model);

        return $this->resource;
    }

    /**
     * @return array<string, string>
     */
    public function toLinks(Request $request): array
    {
        return [
            'self' => route('api.v1.' . $this->toType($request) . '.show', $this->model()->getKey()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveResourceRelationshipIdentifiers(JsonApiRequest $request): array
    {
        $included = parent::resolveResourceRelationshipIdentifiers($request);
        $relationships = [];

        $type = $this->resolveResourceType($request);
        foreach (static::relationships() as $relationship) {
            $url = route("api.v1.$type.$relationship->name", $this->model()->getKey());
            $relationships[$relationship->name] = ['links' => ['related' => $url], ...$included[$relationship->name] ?? []];
        }

        // fieldsets select relationships too, Laravel only applies them to attributes
        if ($this->usesRequestQueryString && $request->hasSparseFieldset($type)) {
            return Arr::only($relationships, $request->sparseFields($type));
        }

        return $relationships;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function resolveIncludedResourceObjects(JsonApiRequest $request): Collection
    {
        $this->compileResourceRelationships($request);

        $user = $request->user();
        $this->loadedRelationshipsMap = array_values(array_filter(
            $this->loadedRelationshipsMap ?? [],
            fn (array $loaded): bool => (bool) $user?->can('view', $loaded[0]->resource),
        ));

        return parent::resolveIncludedResourceObjects($request);
    }

    /**
     * Top-level members of a single resource document.
     *
     * @param  Request  $request
     * @return array<string, mixed>
     */
    public function with($request): array
    {
        return [
            'links' => ['self' => $request->fullUrl()],
            ...parent::with($request),
            'jsonapi' => ['version' => EnforceJsonApi::VERSION],
        ];
    }

    /**
     * @param  mixed  $resource
     */
    public static function collection($resource): ResourceCollection
    {
        $collection = parent::collection($resource);
        assert($collection instanceof ResourceCollection);

        return $collection;
    }

    /**
     * @param  mixed  $resource
     */
    protected static function newCollection($resource): ResourceCollection
    {
        return new ResourceCollection($resource, static::class);
    }
}
