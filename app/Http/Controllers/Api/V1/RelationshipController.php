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
     * @param  string  $key  the parent's route key, the resource and relationship are route defaults
     */
    public function __invoke(ResourceRequest $request, string $key): JsonApiResource|ResourceCollection|JsonResponse
    {
        /** @var class-string<JsonApiResource> $resource */
        $resource = $request->route('resource');
        $parent = (new $resource::$model)->resolveRouteBinding($key)
            ?? throw (new ModelNotFoundException)->setModel($resource::$model, [$key]);

        return $request->related($resource, $parent, $request->route('relationship'));
    }
}
