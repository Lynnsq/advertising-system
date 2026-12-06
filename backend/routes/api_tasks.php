<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Tasks\AsyncTaskController;
use App\Http\Controllers\Api\V1\Tasks\ExportController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required'])
    ->group(function (): void {
        Route::post('/exports', [ExportController::class, 'store'])
            ->middleware('permission:exports.create')
            ->name('api.v1.exports.store');

        Route::get('/tasks', [AsyncTaskController::class, 'index'])
            ->middleware('permission:tasks.view')
            ->name('api.v1.tasks.index');

        Route::get('/tasks/{task}', [AsyncTaskController::class, 'show'])
            ->middleware('permission:tasks.view')
            ->name('api.v1.tasks.show');

        Route::get('/tasks/{task}/download', [AsyncTaskController::class, 'download'])
            ->middleware('permission:tasks.view')
            ->name('api.v1.tasks.download');
    });
