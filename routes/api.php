<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\MigrationController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/datamigrations')->group(function (): void {
    Route::post('/run', [MigrationController::class, 'run']);
    Route::get('/health', [MigrationController::class, 'health']);
    Route::get('/', [MigrationController::class, 'index']);
    Route::get('/{run}', [MigrationController::class, 'show'])->whereNumber('run');
    Route::get('/{run}/targets/{key}', [MigrationController::class, 'showTarget'])->whereNumber('run');
});
