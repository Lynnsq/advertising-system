<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Approvals\ApprovalController;
use App\Http\Controllers\Api\V1\Reconciliation\ReconciliationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required'])
    ->group(function (): void {
        Route::prefix('approvals')
            ->name('api.v1.approvals.')
            ->group(function (): void {
                Route::get('/', [ApprovalController::class, 'index'])
                    ->middleware('permission:approvals.view')
                    ->name('index');
                Route::get('/{approvalRequest}', [ApprovalController::class, 'show'])
                    ->middleware('permission:approvals.view')
                    ->name('show');
                Route::post('/{approvalRequest}/approve', [ApprovalController::class, 'approve'])
                    ->middleware('permission:approvals.manage')
                    ->name('approve');
                Route::post('/{approvalRequest}/reject', [ApprovalController::class, 'reject'])
                    ->middleware('permission:approvals.manage')
                    ->name('reject');
            });

        Route::prefix('reconciliation')
            ->name('api.v1.reconciliation.')
            ->group(function (): void {
                Route::post('/run', [ReconciliationController::class, 'run'])
                    ->middleware('permission:reconciliation.run')
                    ->name('run');
                Route::get('/logs', [ReconciliationController::class, 'logs'])
                    ->middleware('permission:reconciliation.view')
                    ->name('logs');
                Route::get('/logs/{reconciliationLog}', [ReconciliationController::class, 'show'])
                    ->middleware('permission:reconciliation.view')
                    ->name('logs.show');
            });
    });
