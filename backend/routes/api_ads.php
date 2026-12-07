<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Ads\AdGroupController;
use App\Http\Controllers\Api\V1\Ads\AdItemController;
use App\Http\Controllers\Api\V1\Ads\CampaignController;
use App\Http\Controllers\Api\V1\Ads\CreativeController;
use App\Http\Controllers\Api\V1\Ads\DssLineItemController;
use App\Http\Controllers\Api\V1\Ads\KeywordController;
use App\Http\Controllers\Api\V1\Ads\NegativeKeywordController;
use App\Http\Controllers\Api\V1\Ads\SearchTermController;
use App\Http\Controllers\Api\V1\Catalog\CatalogProductController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required'])
    ->group(function (): void {
        Route::prefix('catalog')
            ->name('api.v1.catalog.')
            ->group(function (): void {
                Route::get('/products', [CatalogProductController::class, 'index'])
                    ->middleware('permission:catalog.products.view')
                    ->name('products.index');
                Route::post('/products/check-readiness', [CatalogProductController::class, 'checkReadiness'])
                    ->middleware('permission:catalog.products.view')
                    ->name('products.check_readiness');
                Route::post('/products/guard/patrol', [CatalogProductController::class, 'patrolGuard'])
                    ->middleware('permission:catalog.products.manage')
                    ->name('products.guard_patrol');
                Route::patch('/products/{catalogProduct}/guard', [CatalogProductController::class, 'updateGuard'])
                    ->middleware('permission:catalog.products.manage')
                    ->name('products.guard');
            });

        Route::prefix('ads')
            ->name('api.v1.ads.')
            ->group(function (): void {
                // Campaigns
                Route::get('/campaigns', [CampaignController::class, 'index'])
                    ->middleware('permission:ads.campaigns.view')
                    ->name('campaigns.index');
                Route::post('/campaigns', [CampaignController::class, 'store'])
                    ->middleware('permission:ads.campaigns.manage')
                    ->name('campaigns.store');
                Route::post('/campaigns/multipliers/preview', [CampaignController::class, 'previewMultipliers'])
                    ->middleware('permission:ads.campaigns.view')
                    ->name('campaigns.multipliers.preview');
                Route::post('/campaigns/batch', [CampaignController::class, 'batch'])
                    ->middleware('permission:ads.campaigns.batch')
                    ->name('campaigns.batch');
                Route::get('/campaigns/{campaign}', [CampaignController::class, 'show'])
                    ->middleware('permission:ads.campaigns.view')
                    ->name('campaigns.show');
                Route::put('/campaigns/{campaign}', [CampaignController::class, 'update'])
                    ->middleware('permission:ads.campaigns.manage')
                    ->name('campaigns.update');
                Route::delete('/campaigns/{campaign}', [CampaignController::class, 'destroy'])
                    ->middleware('permission:ads.campaigns.manage')
                    ->name('campaigns.destroy');
                Route::patch('/campaigns/{campaign}/inline', [CampaignController::class, 'inline'])
                    ->middleware('permission:ads.campaigns.manage')
                    ->name('campaigns.inline');
                Route::post('/campaigns/{campaign}/retry-sync', [CampaignController::class, 'retrySync'])
                    ->middleware('permission:ads.campaigns.manage')
                    ->name('campaigns.retry_sync');
                Route::put('/campaigns/{campaign}/multipliers', [CampaignController::class, 'updateMultipliers'])
                    ->middleware('permission:ads.campaigns.manage')
                    ->name('campaigns.multipliers.update');
                Route::post('/campaigns/{campaign}/multipliers/preview', [CampaignController::class, 'previewMultipliers'])
                    ->middleware('permission:ads.campaigns.view')
                    ->name('campaigns.campaign_multipliers.preview');
                Route::post('/campaigns/{campaign}/preview-multipliers', [CampaignController::class, 'previewMultipliers'])
                    ->middleware('permission:ads.campaigns.view')
                    ->name('campaigns.preview_multipliers_alias');
                Route::post('/campaigns/{campaign}/clone', [CampaignController::class, 'clone'])
                    ->middleware('permission:ads.campaigns.manage')
                    ->name('campaigns.clone');

                // AdGroups
                Route::get('/ad-groups', [AdGroupController::class, 'index'])
                    ->middleware('permission:ads.ad_groups.view')
                    ->name('ad_groups.index');
                Route::post('/ad-groups', [AdGroupController::class, 'store'])
                    ->middleware('permission:ads.ad_groups.manage')
                    ->name('ad_groups.store');
                Route::post('/ad-groups/batch', [AdGroupController::class, 'batch'])
                    ->middleware('permission:ads.ad_groups.manage')
                    ->name('ad_groups.batch');
                Route::get('/ad-groups/{adGroup}', [AdGroupController::class, 'show'])
                    ->middleware('permission:ads.ad_groups.view')
                    ->name('ad_groups.show');
                Route::put('/ad-groups/{adGroup}', [AdGroupController::class, 'update'])
                    ->middleware('permission:ads.ad_groups.manage')
                    ->name('ad_groups.update');
                Route::delete('/ad-groups/{adGroup}', [AdGroupController::class, 'destroy'])
                    ->middleware('permission:ads.ad_groups.manage')
                    ->name('ad_groups.destroy');
                Route::patch('/ad-groups/{adGroup}/inline', [AdGroupController::class, 'inline'])
                    ->middleware('permission:ads.ad_groups.manage')
                    ->name('ad_groups.inline');
                Route::post('/ad-groups/{adGroup}/retry-sync', [AdGroupController::class, 'retrySync'])
                    ->middleware('permission:ads.ad_groups.manage')
                    ->name('ad_groups.retry_sync');

                // Promoted Items
                Route::get('/items', [AdItemController::class, 'index'])
                    ->middleware('permission:ads.items.view')
                    ->name('items.index');
                Route::post('/items', [AdItemController::class, 'store'])
                    ->middleware('permission:ads.items.manage')
                    ->name('items.store');
                Route::post('/items/batch', [AdItemController::class, 'batch'])
                    ->middleware('permission:ads.items.manage')
                    ->name('items.batch');
                Route::get('/items/{adItem}', [AdItemController::class, 'show'])
                    ->middleware('permission:ads.items.view')
                    ->name('items.show');
                Route::put('/items/{adItem}', [AdItemController::class, 'update'])
                    ->middleware('permission:ads.items.manage')
                    ->name('items.update');
                Route::delete('/items/{adItem}', [AdItemController::class, 'destroy'])
                    ->middleware('permission:ads.items.manage')
                    ->name('items.destroy');
                Route::patch('/items/{adItem}/inline', [AdItemController::class, 'inline'])
                    ->middleware('permission:ads.items.manage')
                    ->name('items.inline');
                Route::post('/items/{adItem}/retry-sync', [AdItemController::class, 'retrySync'])
                    ->middleware('permission:ads.items.manage')
                    ->name('items.retry_sync');

                // Keywords
                Route::get('/keywords', [KeywordController::class, 'index'])
                    ->middleware('permission:ads.keywords.view')
                    ->name('keywords.index');
                Route::post('/keywords', [KeywordController::class, 'store'])
                    ->middleware('permission:ads.keywords.manage')
                    ->name('keywords.store');
                Route::post('/keywords/batch', [KeywordController::class, 'batch'])
                    ->middleware('permission:ads.keywords.manage')
                    ->name('keywords.batch');
                Route::get('/keywords/{keyword}', [KeywordController::class, 'show'])
                    ->middleware('permission:ads.keywords.view')
                    ->name('keywords.show');
                Route::put('/keywords/{keyword}', [KeywordController::class, 'update'])
                    ->middleware('permission:ads.keywords.manage')
                    ->name('keywords.update');
                Route::delete('/keywords/{keyword}', [KeywordController::class, 'destroy'])
                    ->middleware('permission:ads.keywords.manage')
                    ->name('keywords.destroy');
                Route::patch('/keywords/{keyword}/inline', [KeywordController::class, 'inline'])
                    ->middleware('permission:ads.keywords.manage')
                    ->name('keywords.inline');
                Route::post('/keywords/{keyword}/retry-sync', [KeywordController::class, 'retrySync'])
                    ->middleware('permission:ads.keywords.manage')
                    ->name('keywords.retry_sync');

                // Negative Keywords
                Route::get('/negative-keywords', [NegativeKeywordController::class, 'index'])
                    ->middleware('permission:ads.negative_keywords.view')
                    ->name('negative_keywords.index');
                Route::post('/negative-keywords', [NegativeKeywordController::class, 'store'])
                    ->middleware('permission:ads.negative_keywords.manage')
                    ->name('negative_keywords.store');
                Route::post('/negative-keywords/batch', [NegativeKeywordController::class, 'batch'])
                    ->middleware('permission:ads.negative_keywords.manage')
                    ->name('negative_keywords.batch');
                Route::get('/negative-keywords/{negativeKeyword}', [NegativeKeywordController::class, 'show'])
                    ->middleware('permission:ads.negative_keywords.view')
                    ->name('negative_keywords.show');
                Route::put('/negative-keywords/{negativeKeyword}', [NegativeKeywordController::class, 'update'])
                    ->middleware('permission:ads.negative_keywords.manage')
                    ->name('negative_keywords.update');
                Route::delete('/negative-keywords/{negativeKeyword}', [NegativeKeywordController::class, 'destroy'])
                    ->middleware('permission:ads.negative_keywords.manage')
                    ->name('negative_keywords.destroy');
                Route::patch('/negative-keywords/{negativeKeyword}/inline', [NegativeKeywordController::class, 'inline'])
                    ->middleware('permission:ads.negative_keywords.manage')
                    ->name('negative_keywords.inline');
                Route::post('/negative-keywords/{negativeKeyword}/retry-sync', [NegativeKeywordController::class, 'retrySync'])
                    ->middleware('permission:ads.negative_keywords.manage')
                    ->name('negative_keywords.retry_sync');

                // Search Term Loop
                Route::get('/search-terms', [SearchTermController::class, 'index'])
                    ->middleware('permission:ads.search_terms.view')
                    ->name('search_terms.index');
                Route::post('/search-terms/harvest', [SearchTermController::class, 'harvest'])
                    ->middleware('permission:ads.search_terms.manage')
                    ->name('search_terms.harvest');
                Route::post('/search-terms/negate', [SearchTermController::class, 'negate'])
                    ->middleware('permission:ads.search_terms.manage')
                    ->name('search_terms.negate');

                // SB / SV Creatives
                Route::get('/creatives', [CreativeController::class, 'index'])
                    ->middleware('permission:ads.creatives.view')
                    ->name('creatives.index');
                Route::post('/creatives', [CreativeController::class, 'store'])
                    ->middleware('permission:ads.creatives.manage')
                    ->name('creatives.store');
                Route::get('/creatives/{creative}', [CreativeController::class, 'show'])
                    ->middleware('permission:ads.creatives.view')
                    ->name('creatives.show');
                Route::put('/creatives/{creative}', [CreativeController::class, 'update'])
                    ->middleware('permission:ads.creatives.manage')
                    ->name('creatives.update');
                Route::delete('/creatives/{creative}', [CreativeController::class, 'destroy'])
                    ->middleware('permission:ads.creatives.manage')
                    ->name('creatives.destroy');
                Route::post('/creatives/{creative}/submit', [CreativeController::class, 'submit'])
                    ->middleware('permission:ads.creatives.manage')
                    ->name('creatives.submit');
                Route::post('/creatives/{creative}/mock-review', [CreativeController::class, 'mockReview'])
                    ->middleware('permission:ads.creatives.manage')
                    ->name('creatives.mock_review');

                // DSS Line Items
                Route::get('/dss/line-items', [DssLineItemController::class, 'index'])
                    ->middleware('permission:ads.dss.view')
                    ->name('dss.line_items.index');
                Route::post('/dss/line-items', [DssLineItemController::class, 'store'])
                    ->middleware('permission:ads.dss.manage')
                    ->name('dss.line_items.store');
                Route::post('/dss/line-items/batch', [DssLineItemController::class, 'batch'])
                    ->middleware('permission:ads.dss.manage')
                    ->name('dss.line_items.batch');
                Route::get('/dss/line-items/{dssLineItem}', [DssLineItemController::class, 'show'])
                    ->middleware('permission:ads.dss.view')
                    ->name('dss.line_items.show');
                Route::put('/dss/line-items/{dssLineItem}', [DssLineItemController::class, 'update'])
                    ->middleware('permission:ads.dss.manage')
                    ->name('dss.line_items.update');
                Route::delete('/dss/line-items/{dssLineItem}', [DssLineItemController::class, 'destroy'])
                    ->middleware('permission:ads.dss.manage')
                    ->name('dss.line_items.destroy');
                Route::patch('/dss/line-items/{dssLineItem}/inline', [DssLineItemController::class, 'inline'])
                    ->middleware('permission:ads.dss.manage')
                    ->name('dss.line_items.inline');
                Route::post('/dss/line-items/{dssLineItem}/retry-sync', [DssLineItemController::class, 'retrySync'])
                    ->middleware('permission:ads.dss.manage')
                    ->name('dss.line_items.retry_sync');
            });
    });
