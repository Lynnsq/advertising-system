<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Analytics\AnalyticsController;
use App\Http\Controllers\Api\V1\Analytics\DashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required'])
    ->group(function (): void {
        Route::prefix('dashboard')
            ->name('api.v1.dashboard.')
            ->group(function (): void {
                Route::get('/kpi', [DashboardController::class, 'kpi'])
                    ->middleware('permission:dashboard.view')
                    ->name('kpi');
                Route::get('/trends', [DashboardController::class, 'trends'])
                    ->middleware('permission:dashboard.view')
                    ->name('trends');
            });

        Route::prefix('analytics')
            ->name('api.v1.analytics.')
            ->group(function (): void {
                Route::get('/drilldown', [AnalyticsController::class, 'drilldown'])
                    ->middleware('permission:analytics.drilldown.view')
                    ->name('drilldown');
                Route::get('/placements', [AnalyticsController::class, 'placements'])
                    ->middleware('permission:analytics.placements.view')
                    ->name('placements');
                Route::get('/quadrant', [AnalyticsController::class, 'quadrant'])
                    ->middleware('permission:analytics.quadrant.view')
                    ->name('quadrant');
                Route::get('/funnel', [AnalyticsController::class, 'funnel'])
                    ->middleware('permission:analytics.funnel.view')
                    ->name('funnel');
            });
    });
