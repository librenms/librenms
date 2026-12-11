<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

/**
 * The related link of every relationship, see the jsonApiResource route macro.
 */
class RelationshipController extends Controller
{
    /**
     * @param  string  $key  the parent's route key
     * @param  class-string<JsonApiResource>  $resource  the parent's resource, a route default
     * @param  string  $relationship  the relationship name, a route default
     */
    public function __invoke(ResourceRequest $request, string $key, string $resource, string $relationship): JsonApiResource|ResourceCollection|JsonResponse
    {
        $parent = (new $resource::$model)->resolveRouteBinding($key)
            ?? throw (new ModelNotFoundException)->setModel($resource::$model, [$key]);

        return $request->related($resource, $parent, $relationship);
    }
}
