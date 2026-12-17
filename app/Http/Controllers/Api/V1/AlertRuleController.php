<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\AlertRuleResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertRule;

class AlertRuleController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(AlertRuleResource::class, AlertRule::query());
    }

    public function show(ResourceRequest $request, AlertRule $alertRule): AlertRuleResource
    {
        return $request->single(AlertRuleResource::class, $alertRule);
    }
}
