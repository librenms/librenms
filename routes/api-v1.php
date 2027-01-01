<?php

use App\Http\Controllers\Api\V1;
use App\Http\Resources\Api\V1\AlertRuleResource;
use App\Http\Resources\Api\V1\AlertTemplateResource;
use App\Http\Resources\Api\V1\ArpEntryResource;
use App\Http\Resources\Api\V1\DeviceGroupResource;
use App\Http\Resources\Api\V1\DeviceResource;
use App\Http\Resources\Api\V1\FdbEntryResource;
use App\Http\Resources\Api\V1\IsisAdjacencyResource;
use App\Http\Resources\Api\V1\LocationResource;
use App\Http\Resources\Api\V1\PortResource;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 Routes
|--------------------------------------------------------------------------
|
| Served under /api/v1, named api.v1.* and wrapped in the api.v1
| middleware group (see bootstrap/app.php). Document the routes in
| resources/openapi/v1.yaml.
|
| Resources use the jsonApiResource route macro (see AppServiceProvider), it
| adds a related route for each of the resource's relationships. Route names
| must match the resource type, the resource links use them.
|
*/

Route::get('health', V1\HealthController::class)->middleware('throttle:60,1')->name('health');

Route::middleware(['auth:sanctum', 'can:api.access'])->group(function (): void {
    Route::get('system', V1\SystemController::class)->name('system');

    Route::jsonApiResource('devices', V1\DeviceController::class, DeviceResource::class);
    Route::jsonApiResource('device-groups', V1\DeviceGroupController::class, DeviceGroupResource::class);
    Route::jsonApiResource('locations', V1\LocationController::class, LocationResource::class);
    Route::jsonApiResource('ports', V1\PortController::class, PortResource::class);
    Route::jsonApiResource('fdb-entries', V1\FdbEntryController::class, FdbEntryResource::class);
    Route::jsonApiResource('arp-entries', V1\ArpEntryController::class, ArpEntryResource::class);
    Route::jsonApiResource('alert-rules', V1\AlertRuleController::class, AlertRuleResource::class);
    Route::jsonApiResource('alert-templates', V1\AlertTemplateController::class, AlertTemplateResource::class);

    Route::prefix('routing')->group(function (): void {
        Route::jsonApiResource('isis-adjacencies', V1\IsisAdjacencyController::class, IsisAdjacencyResource::class);
    });
});
