<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Automation\AlertLogController;
use App\Http\Controllers\Api\V1\Automation\AlertRuleController;
use App\Http\Controllers\Api\V1\Automation\AutomationRuleController;
use App\Http\Controllers\Api\V1\Automation\AutomationRuleRunController;
use App\Http\Controllers\Api\V1\Automation\DaypartingScheduleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required'])
    ->group(function (): void {
        Route::prefix('automation')
            ->name('api.v1.automation.')
            ->group(function (): void {
                // Automation Rules
                Route::get('/rules', [AutomationRuleController::class, 'index'])
                    ->middleware('permission:automation.rules.view')
                    ->name('rules.index');
                Route::post('/rules', [AutomationRuleController::class, 'store'])
                    ->middleware('permission:automation.rules.manage')
                    ->name('rules.store');
                Route::get('/rules/{automationRule}', [AutomationRuleController::class, 'show'])
                    ->middleware('permission:automation.rules.view')
                    ->name('rules.show');
                Route::put('/rules/{automationRule}', [AutomationRuleController::class, 'update'])
                    ->middleware('permission:automation.rules.manage')
                    ->name('rules.update');
                Route::delete('/rules/{automationRule}', [AutomationRuleController::class, 'destroy'])
                    ->middleware('permission:automation.rules.manage')
                    ->name('rules.destroy');
                Route::post('/rules/{automationRule}/dry-run', [AutomationRuleController::class, 'dryRun'])
                    ->middleware('permission:automation.rules.manage')
                    ->name('rules.dry_run');
                Route::post('/rules/{automationRule}/execute', [AutomationRuleController::class, 'execute'])
                    ->middleware('permission:automation.rules.manage')
                    ->name('rules.execute');

                // Automation Rule Runs
                Route::get('/rule-runs', [AutomationRuleRunController::class, 'index'])
                    ->middleware('permission:automation.rules.view')
                    ->name('rule_runs.index');
                Route::get('/rule-runs/{ruleRun}', [AutomationRuleRunController::class, 'show'])
                    ->middleware('permission:automation.rules.view')
                    ->name('rule_runs.show');
                Route::post('/rule-runs/{ruleRun}/approve', [AutomationRuleRunController::class, 'approve'])
                    ->middleware('permission:automation.rules.manage')
                    ->name('rule_runs.approve');
                Route::post('/rule-runs/{ruleRun}/reject', [AutomationRuleRunController::class, 'reject'])
                    ->middleware('permission:automation.rules.manage')
                    ->name('rule_runs.reject');

                // Dayparting Schedules
                Route::get('/dayparting', [DaypartingScheduleController::class, 'index'])
                    ->middleware('permission:automation.dayparting.view')
                    ->name('dayparting.index');
                Route::post('/dayparting', [DaypartingScheduleController::class, 'store'])
                    ->middleware('permission:automation.dayparting.manage')
                    ->name('dayparting.store');
                Route::get('/dayparting/{daypartingSchedule}', [DaypartingScheduleController::class, 'show'])
                    ->middleware('permission:automation.dayparting.view')
                    ->name('dayparting.show');
                Route::put('/dayparting/{daypartingSchedule}', [DaypartingScheduleController::class, 'update'])
                    ->middleware('permission:automation.dayparting.manage')
                    ->name('dayparting.update');
                Route::delete('/dayparting/{daypartingSchedule}', [DaypartingScheduleController::class, 'destroy'])
                    ->middleware('permission:automation.dayparting.manage')
                    ->name('dayparting.destroy');
                Route::post('/dayparting/{daypartingSchedule}/apply', [DaypartingScheduleController::class, 'apply'])
                    ->middleware('permission:automation.dayparting.manage')
                    ->name('dayparting.apply');
            });

        Route::prefix('alerts')
            ->name('api.v1.alerts.')
            ->group(function (): void {
                // Alert Rules & DingTalk Actions
                Route::get('/rules', [AlertRuleController::class, 'index'])
                    ->middleware('permission:alerts.rules.view')
                    ->name('rules.index');
                Route::post('/rules', [AlertRuleController::class, 'store'])
                    ->middleware('permission:alerts.rules.manage')
                    ->name('rules.store');
                Route::post('/test-dingtalk', [AlertRuleController::class, 'testDingTalk'])
                    ->middleware('permission:alerts.rules.manage')
                    ->name('test_dingtalk');
                Route::post('/evaluate', [AlertRuleController::class, 'evaluate'])
                    ->middleware('permission:alerts.rules.manage')
                    ->name('evaluate');
                Route::get('/rules/{alertRule}', [AlertRuleController::class, 'show'])
                    ->middleware('permission:alerts.rules.view')
                    ->name('rules.show');
                Route::put('/rules/{alertRule}', [AlertRuleController::class, 'update'])
                    ->middleware('permission:alerts.rules.manage')
                    ->name('rules.update');
                Route::delete('/rules/{alertRule}', [AlertRuleController::class, 'destroy'])
                    ->middleware('permission:alerts.rules.manage')
                    ->name('rules.destroy');

                // Alert Logs
                Route::get('/logs', [AlertLogController::class, 'index'])
                    ->middleware('permission:alerts.logs.view')
                    ->name('logs.index');
                Route::get('/logs/{alertLog}', [AlertLogController::class, 'show'])
                    ->middleware('permission:alerts.logs.view')
                    ->name('logs.show');
            });
    });
