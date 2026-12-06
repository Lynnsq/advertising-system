<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Settings\AdAccountController;
use App\Http\Controllers\Api\V1\Settings\CredentialController;
use App\Http\Controllers\Api\V1\Settings\DictionaryController;
use App\Http\Controllers\Api\V1\Settings\ExchangeRateController;
use App\Http\Controllers\Api\V1\Settings\PlatformController;
use App\Http\Controllers\Api\V1\Settings\StoreController;
use App\Http\Controllers\Api\V1\Settings\TenantSettingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context'])
    ->prefix('settings')
    ->name('api.v1.settings.')
    ->group(function (): void {
        Route::get('/platforms', [PlatformController::class, 'index'])
            ->middleware('permission:settings.platforms.view')
            ->name('platforms.index');
        Route::patch('/platforms/{platform}', [PlatformController::class, 'update'])
            ->middleware('platform.admin')
            ->name('platforms.update');

        Route::middleware(['tenant.required'])->group(function (): void {
            Route::get('/stores', [StoreController::class, 'index'])
                ->middleware('permission:settings.stores.view')
                ->name('stores.index');
            Route::post('/stores', [StoreController::class, 'store'])
                ->middleware('permission:settings.stores.manage')
                ->name('stores.store');
            Route::get('/stores/{store}', [StoreController::class, 'show'])
                ->middleware('permission:settings.stores.view')
                ->name('stores.show');
            Route::put('/stores/{store}', [StoreController::class, 'update'])
                ->middleware('permission:settings.stores.manage')
                ->name('stores.update');
            Route::delete('/stores/{store}', [StoreController::class, 'destroy'])
                ->middleware('permission:settings.stores.manage')
                ->name('stores.destroy');

            Route::get('/credentials', [CredentialController::class, 'index'])
                ->middleware('permission:settings.credentials.view')
                ->name('credentials.index');
            Route::post('/credentials', [CredentialController::class, 'store'])
                ->middleware('permission:settings.credentials.manage')
                ->name('credentials.store');
            Route::get('/credentials/{credential}', [CredentialController::class, 'show'])
                ->middleware('permission:settings.credentials.view')
                ->name('credentials.show');
            Route::put('/credentials/{credential}', [CredentialController::class, 'update'])
                ->middleware('permission:settings.credentials.manage')
                ->name('credentials.update');
            Route::delete('/credentials/{credential}', [CredentialController::class, 'destroy'])
                ->middleware('permission:settings.credentials.manage')
                ->name('credentials.destroy');
            Route::post('/credentials/{credential}/test', [CredentialController::class, 'test'])
                ->middleware('permission:settings.credentials.test')
                ->name('credentials.test');

            Route::get('/ad-accounts', [AdAccountController::class, 'index'])
                ->middleware('permission:settings.ad_accounts.view')
                ->name('ad_accounts.index');
            Route::post('/ad-accounts', [AdAccountController::class, 'store'])
                ->middleware('permission:settings.ad_accounts.manage')
                ->name('ad_accounts.store');
            Route::get('/ad-accounts/{adAccount}', [AdAccountController::class, 'show'])
                ->middleware('permission:settings.ad_accounts.view')
                ->name('ad_accounts.show');
            Route::put('/ad-accounts/{adAccount}', [AdAccountController::class, 'update'])
                ->middleware('permission:settings.ad_accounts.manage')
                ->name('ad_accounts.update');
            Route::delete('/ad-accounts/{adAccount}', [AdAccountController::class, 'destroy'])
                ->middleware('permission:settings.ad_accounts.manage')
                ->name('ad_accounts.destroy');

            Route::get('/tenant', [TenantSettingController::class, 'show'])
                ->middleware('permission:settings.tenant.view')
                ->name('tenant.show');
            Route::put('/tenant', [TenantSettingController::class, 'update'])
                ->middleware('permission:settings.tenant.manage')
                ->name('tenant.update');
        });

        Route::get('/exchange-rates', [ExchangeRateController::class, 'index'])
            ->middleware('permission:settings.exchange_rates.view')
            ->name('exchange_rates.index');
        Route::put('/exchange-rates', [ExchangeRateController::class, 'upsert'])
            ->middleware('permission:settings.exchange_rates.manage')
            ->name('exchange_rates.upsert');
        Route::delete('/exchange-rates/{exchangeRate}', [ExchangeRateController::class, 'destroy'])
            ->middleware('permission:settings.exchange_rates.manage')
            ->name('exchange_rates.destroy');

        Route::get('/dictionaries', [DictionaryController::class, 'index'])
            ->middleware('permission:settings.dictionaries.view')
            ->name('dictionaries.index');
        Route::post('/dictionaries', [DictionaryController::class, 'store'])
            ->middleware('permission:settings.dictionaries.manage')
            ->name('dictionaries.store');
        Route::put('/dictionaries/{dictionary}', [DictionaryController::class, 'update'])
            ->middleware('permission:settings.dictionaries.manage')
            ->name('dictionaries.update');
        Route::delete('/dictionaries/{dictionary}', [DictionaryController::class, 'destroy'])
            ->middleware('permission:settings.dictionaries.manage')
            ->name('dictionaries.destroy');
    });
