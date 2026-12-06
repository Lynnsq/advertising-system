<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Iam\AuditLogController;
use App\Http\Controllers\Api\V1\Iam\DataScopeController;
use App\Http\Controllers\Api\V1\Iam\DepartmentController;
use App\Http\Controllers\Api\V1\Iam\PermissionController;
use App\Http\Controllers\Api\V1\Iam\RoleController;
use App\Http\Controllers\Api\V1\Iam\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required'])
    ->prefix('iam')
    ->group(function (): void {
        Route::get('/departments', [DepartmentController::class, 'index'])
            ->middleware('permission:iam.departments.view')
            ->name('api.v1.iam.departments.index');
        Route::post('/departments', [DepartmentController::class, 'store'])
            ->middleware('permission:iam.departments.manage')
            ->name('api.v1.iam.departments.store');
        Route::get('/departments/{department}', [DepartmentController::class, 'show'])
            ->middleware('permission:iam.departments.view')
            ->name('api.v1.iam.departments.show');
        Route::put('/departments/{department}', [DepartmentController::class, 'update'])
            ->middleware('permission:iam.departments.manage')
            ->name('api.v1.iam.departments.update');
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])
            ->middleware('permission:iam.departments.manage')
            ->name('api.v1.iam.departments.destroy');

        Route::get('/users', [UserController::class, 'index'])
            ->middleware('permission:iam.users.view')
            ->name('api.v1.iam.users.index');
        Route::post('/users', [UserController::class, 'store'])
            ->middleware('permission:iam.users.manage')
            ->name('api.v1.iam.users.store');
        Route::get('/users/{user}', [UserController::class, 'show'])
            ->middleware('permission:iam.users.view')
            ->name('api.v1.iam.users.show');
        Route::put('/users/{user}', [UserController::class, 'update'])
            ->middleware('permission:iam.users.manage')
            ->name('api.v1.iam.users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])
            ->middleware('permission:iam.users.manage')
            ->name('api.v1.iam.users.destroy');

        Route::get('/roles', [RoleController::class, 'index'])
            ->middleware('permission:iam.roles.view')
            ->name('api.v1.iam.roles.index');
        Route::post('/roles', [RoleController::class, 'store'])
            ->middleware('permission:iam.roles.manage')
            ->name('api.v1.iam.roles.store');
        Route::get('/roles/{role}', [RoleController::class, 'show'])
            ->middleware('permission:iam.roles.view')
            ->name('api.v1.iam.roles.show');
        Route::put('/roles/{role}', [RoleController::class, 'update'])
            ->middleware('permission:iam.roles.manage')
            ->name('api.v1.iam.roles.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])
            ->middleware('permission:iam.roles.manage')
            ->name('api.v1.iam.roles.destroy');

        Route::get('/permissions/tree', [PermissionController::class, 'tree'])
            ->middleware('permission:iam.roles.view')
            ->name('api.v1.iam.permissions.tree');

        Route::get('/data-scopes', [DataScopeController::class, 'index'])
            ->middleware('permission:iam.data_scopes.view')
            ->name('api.v1.iam.data_scopes.index');
        Route::put('/data-scopes', [DataScopeController::class, 'upsert'])
            ->middleware('permission:iam.data_scopes.manage')
            ->name('api.v1.iam.data_scopes.upsert');
    });

Route::middleware(['auth:sanctum', 'tenant.context', 'permission:audit.logs.view'])
    ->group(function (): void {
        Route::get('/audit-logs', [AuditLogController::class, 'index'])
            ->name('api.v1.audit_logs.index');
        Route::get('/audit-logs/{auditLog}', [AuditLogController::class, 'show'])
            ->name('api.v1.audit_logs.show');
    });
