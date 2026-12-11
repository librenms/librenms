<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Middleware\EnforceJsonApi;
use App\Http\Resources\Api\V1\Fields\Field;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;

/**
 * JSON:API query parameters for a v1 resource: include, fields, sort, filter and page.
 * Invalid or unsupported parameters are a 400 Bad Request, as JSON:API requires.
 *
 * Controllers hand it a resource class, the supported includes, sorts and filters
 * come from the resource, see JsonApiResource. Authorization uses the model's policy.
 *
 * Filters use the Filterable operators: filter[name][operator]=value,
 * filter[name]=value is short for the eq operator, or contains for search.
 */
class ResourceRequest extends FormRequest
{
    public const int DEFAULT_PAGE_SIZE = 50;
    public const int MAX_PAGE_SIZE = 500;

    protected function prepareForValidation(): void
    {
        $filters = $this->input('filter');

        if (is_array($filters)) {
            $this->merge(['filter' => Arr::map($filters, fn ($value, $name): array => is_array($value) ? $value : [$name === 'search' ? 'contains' : 'eq' => $value])]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'include' => ['sometimes', 'string'],
            'fields' => ['sometimes', 'array'],
            'fields.*' => ['nullable', 'string'],
            'sort' => ['sometimes', 'string'],
            'filter' => ['sometimes', 'array'],
            'page' => ['sometimes', 'array:number,size'],
            'page.number' => ['integer', 'min:1'],
            'page.size' => ['integer', 'min:1', 'max:' . self::MAX_PAGE_SIZE],
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new ValidationException($validator)->status(400);
    }

    /**
     * The resources the user may view, filtered, sorted and paginated.
     * The primary key always breaks ties, so pages are stable.
     *
     * @template TModel of Model
     *
     * @param  class-string<JsonApiResource>  $resource
     * @param  Builder<TModel>  $query  a query for a model using Filterable and the hasAccess scope
     */
    public function collection(string $resource, Builder $query): ResourceCollection
    {
        $model = $query->getModel();
        Gate::forUser($this->user())->authorize('viewAny', $model::class);
        $prototype = new $resource($model);
        $this->validateIncludes($prototype);

        $query->hasAccess($this->user()); // @phpstan-ignore method.notFound (every v1 model has the hasAccess scope)
        $this->applyFilters($query, $prototype->filters());
        $this->applySorts($query, $prototype->sorts());

        $paginator = $query->paginate(
            perPage: $this->integer('page.size', self::DEFAULT_PAGE_SIZE),
            page: $this->integer('page.number', 1),
        );
        $paginator->getCollection()->withRelationshipAutoloading();

        return $resource::collection($paginator);
    }

    /**
     * A single resource, if the user may view it.
     *
     * @template TResource of JsonApiResource
     *
     * @param  class-string<TResource>  $resource
     * @return TResource
     */
    public function single(string $resource, Model $model): JsonApiResource
    {
        Gate::forUser($this->user())->authorize('view', $model);
        $single = new $resource($model);
        $this->validateIncludes($single);

        return $single;
    }

    /**
     * The related resources of a relationship, if the user may view the parent. To-many
     * relationships are a list of the related resources the user may view. An empty to-one
     * relationship is null data, as JSON:API requires, such as the port of an entry learned
     * on an unknown or purged port. A missing required relationship, such as the device of
     * an orphaned port, is not found.
     *
     * @param  class-string<JsonApiResource>  $resource  the parent's resource, its relationships() name the related resource
     */
    public function related(string $resource, Model $parent, string $name): JsonApiResource|ResourceCollection|JsonResponse
    {
        Gate::forUser($this->user())->authorize('view', $parent);
        $relationship = $resource::relationship($name);

        if ($relationship->toMany) {
            return $this->relatedCollection($relationship->resource, $parent->$name());
        }

        $related = $parent->getRelationValue($name);
        if ($related instanceof Model) {
            return $this->single($relationship->resource, $related);
        }

        if ($relationship->required) {
            abort(404);
        }

        $relatedModel = $relationship->resource::$model;
        $this->validateIncludes(new $relationship->resource(new $relatedModel));

        return response()->json([
            'links' => ['self' => $this->fullUrl()],
            'data' => null,
            'jsonapi' => ['version' => EnforceJsonApi::VERSION],
        ]);
    }

    /**
     * @param  class-string<JsonApiResource>  $resource
     * @param  Relation<Model, Model, mixed>  $relation
     */
    private function relatedCollection(string $resource, Relation $relation): ResourceCollection
    {
        $related = $relation->getRelated();
        $key = $related->getQualifiedKeyName();

        // a subquery, the pivot columns of a BelongsToMany join would clash with the related columns
        return $this->collection($resource, $related->newQuery()->whereIn($key, $relation->getQuery()->select($key)));
    }

    private function validateIncludes(JsonApiResource $resource): void
    {
        $unsupported = array_diff($this->listParameter('include'), $resource->includes());

        if ($unsupported) {
            $this->badParameter('include', 'Unsupported include: ' . implode(', ', $unsupported));
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, Field>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $validator = ValidatorFacade::make($this->only('filter'), $query->getModel()::filterValidationRules()); // @phpstan-ignore staticMethod.notFound (Filterable)
        if ($validator->fails()) {
            $this->failedValidation($validator);
        }

        foreach ((array) $this->input('filter', []) as $name => $operators) {
            $field = $filters[$name] ?? $this->badParameter("filter.$name", "Unsupported filter: $name");

            foreach ($operators as $operator => $value) {
                $field->filter($query, $operator, $value);
            }
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, Field>  $sorts
     */
    private function applySorts(Builder $query, array $sorts): void
    {
        foreach ($this->listParameter('sort') as $sort) {
            $descending = str_starts_with($sort, '-');
            $name = $descending ? substr($sort, 1) : $sort;
            $field = $sorts[$name] ?? $this->badParameter('sort', "Unsupported sort: $name");
            $field->sort($query, $descending);
        }

        $query->orderBy($query->getModel()->getQualifiedKeyName());
    }

    /**
     * @return list<string>
     */
    private function listParameter(string $key): array
    {
        return array_values(array_filter(explode(',', $this->string($key)->toString())));
    }

    private function badParameter(string $parameter, string $message): never
    {
        throw ValidationException::withMessages([$parameter => $message])->status(400);
    }
}
