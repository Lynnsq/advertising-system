<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\TenantController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', [HealthController::class, 'show'])->name('api.v1.health');

    Route::prefix('auth')->group(function (): void {
        Route::post('/login', [AuthController::class, 'login'])->name('api.v1.auth.login');

        Route::middleware(['auth:sanctum', 'tenant.context'])->group(function (): void {
            Route::post('/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
            Route::get('/me', [AuthController::class, 'me'])->name('api.v1.auth.me');
            Route::patch('/preferences', [AuthController::class, 'updatePreferences'])->name('api.v1.auth.preferences');
        });
    });

    Route::middleware(['auth:sanctum', 'tenant.context', 'platform.admin'])
        ->prefix('admin')
        ->group(function (): void {
            Route::apiResource('tenants', TenantController::class)->names('api.v1.admin.tenants');
        });

    require __DIR__.'/api_iam.php';
    require __DIR__.'/api_settings.php';
    require __DIR__.'/api_ads.php';
    require __DIR__.'/api_analytics.php';
    require __DIR__.'/api_tasks.php';
    require __DIR__.'/api_automation.php';
    require __DIR__.'/api_approvals.php';
});
