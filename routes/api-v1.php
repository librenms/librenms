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
*/

Route::get('health', V1\HealthController::class)->middleware('throttle:60,1')->name('health');

Route::middleware(['auth:sanctum', 'can:api.access'])->group(function (): void {
    Route::get('system', V1\SystemController::class)->name('system');

    Route::apiResource('devices', V1\DeviceController::class)->only(['index', 'show']);
    Route::get('devices/{device}/ports', [V1\PortController::class, 'index'])->name('devices.ports');

    Route::apiResource('ports', V1\PortController::class)->only(['index', 'show']);
    Route::get('ports/{port}/device', [V1\DeviceController::class, 'showForPort'])->name('ports.device');

    Route::apiResource('fdb-entries', V1\FdbEntryController::class)
        ->only(['index', 'show'])
        ->parameters(['fdb-entries' => 'fdbEntry']);
    Route::get('fdb-entries/{fdbEntry}/device', [V1\DeviceController::class, 'showForFdbEntry'])->name('fdb-entries.device');
    Route::get('fdb-entries/{fdbEntry}/port', [V1\PortController::class, 'showForFdbEntry'])->name('fdb-entries.port');

    Route::apiResource('arp-entries', V1\ArpEntryController::class)
        ->only(['index', 'show'])
        ->parameters(['arp-entries' => 'arpEntry']);
    Route::get('arp-entries/{arpEntry}/device', [V1\DeviceController::class, 'showForArpEntry'])->name('arp-entries.device');
    Route::get('arp-entries/{arpEntry}/port', [V1\PortController::class, 'showForArpEntry'])->name('arp-entries.port');

    Route::prefix('routing')->name('routing.')->group(function (): void {
        Route::apiResource('isis-adjacencies', V1\IsisAdjacencyController::class)
            ->only(['index', 'show'])
            ->parameters(['isis-adjacencies' => 'isisAdjacency']);
        Route::get('isis-adjacencies/{isisAdjacency}/device', [V1\DeviceController::class, 'showForIsisAdjacency'])->name('isis-adjacencies.device');
        Route::get('isis-adjacencies/{isisAdjacency}/port', [V1\PortController::class, 'showForIsisAdjacency'])->name('isis-adjacencies.port');
    });
});
