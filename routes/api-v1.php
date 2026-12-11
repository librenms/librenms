<?php

use App\Http\Controllers\Api\V1;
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
| Resources use the jsonApiResource route macro (see AppServiceProvider),
| route names must match the resource type, the resource links use them.
|
*/

Route::get('health', V1\HealthController::class)->middleware('throttle:60,1')->name('health');

Route::middleware(['auth:sanctum', 'can:api.access'])->group(function (): void {
    Route::get('system', V1\SystemController::class)->name('system');

    Route::jsonApiResource('devices', V1\DeviceController::class, ['location']);
    Route::get('devices/{device}/ports', [V1\PortController::class, 'index'])->name('devices.ports');

    Route::jsonApiResource('device-groups', V1\DeviceGroupController::class);
    Route::get('device-groups/{deviceGroup}/devices', [V1\DeviceController::class, 'indexForDeviceGroup'])->name('device-groups.devices');

    Route::jsonApiResource('locations', V1\LocationController::class);
    Route::get('locations/{location}/devices', [V1\DeviceController::class, 'indexForLocation'])->name('locations.devices');

    Route::jsonApiResource('ports', V1\PortController::class, ['device']);
    Route::jsonApiResource('fdb-entries', V1\FdbEntryController::class, ['device', 'port']);
    Route::jsonApiResource('arp-entries', V1\ArpEntryController::class, ['device', 'port']);

    Route::prefix('routing')->group(function (): void {
        Route::jsonApiResource('isis-adjacencies', V1\IsisAdjacencyController::class, ['device', 'port']);
    });
});
