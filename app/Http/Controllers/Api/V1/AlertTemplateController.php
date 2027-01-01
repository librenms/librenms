<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\AlertTemplateResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertTemplate;

class AlertTemplateController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(AlertTemplateResource::class, AlertTemplate::query());
    }

    public function show(ResourceRequest $request, AlertTemplate $alertTemplate): AlertTemplateResource
    {
        return $request->single(AlertTemplateResource::class, $alertTemplate);
    }
}
