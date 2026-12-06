<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\AdPlatform\MultiplierCalculator;
use App\Domain\AdPlatform\RateLimiter\AccountRateLimiter;
use App\Domain\AdPlatform\RetailReadinessEvaluator;
use App\Domain\AdPlatform\WalmartConnectMockAdapter;
use App\Domain\AdPlatform\WalmartRuleValidator;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\EventAnnotationRecorder;
use App\Domain\Export\AdExportWriterFactory;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\CurrencyConverter;
use App\Support\MetricsCalculator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
        $this->app->singleton(DataScopeResolver::class);
        $this->app->singleton(AuditLogger::class);
        $this->app->singleton(EventAnnotationRecorder::class);

        $this->app->singleton(MetricsCalculator::class);
        $this->app->singleton(CurrencyConverter::class);
        $this->app->singleton(AccountRateLimiter::class);
        $this->app->singleton(MultiplierCalculator::class);
        $this->app->singleton(WalmartRuleValidator::class);
        $this->app->singleton(RetailReadinessEvaluator::class);
        $this->app->singleton(AdExportWriterFactory::class);

        $this->app->singleton(WalmartConnectMockAdapter::class);
        $this->app->bind(AdPlatformAdapterInterface::class, WalmartConnectMockAdapter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::before(static function (mixed $user, string $ability): ?bool {
            if ($user instanceof User && $user->is_platform_admin === true) {
                return true;
            }

            return null;
        });
    }
}
