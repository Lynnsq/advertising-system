<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use App\Domain\Tenancy\ResolvedDataScope;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final readonly class AnalyticsScopeContext
{
    /**
     * @param  Collection<int, AdAccount>  $accounts
     * @param  list<int>  $accountIds
     * @param  list<int>  $storeIds
     * @param  Collection<int, AdCampaign>  $campaigns
     * @param  list<int>  $campaignIds
     * @param  Collection<int, AdGroup>  $adGroups
     * @param  list<int>  $adGroupIds
     * @param  list<int>  $metricEntityIds
     * @param  list<int>  $itemIds
     */
    public function __construct(
        public bool $hasAccess,
        public ?int $tenantId,
        public string $currency,
        public string $attributionWindow,
        public CarbonImmutable $fromDate,
        public CarbonImmutable $toDate,
        public CarbonImmutable $previousFromDate,
        public CarbonImmutable $previousToDate,
        public int $days,
        public ResolvedDataScope $dataScope,
        public AnalyticsFilterCriteria $filters,
        public Collection $accounts,
        public array $accountIds,
        public array $storeIds,
        public bool $campaignRestricted,
        public Collection $campaigns,
        public array $campaignIds,
        public Collection $adGroups,
        public array $adGroupIds,
        public string $metricEntityType,
        public array $metricEntityIds,
        public bool $skuRestricted = false,
        public array $itemIds = [],
    ) {}

    /**
     * @return array{
     *     date_from: string,
     *     date_to: string,
     *     days: int,
     *     previous_date_from: string,
     *     previous_date_to: string,
     * }
     */
    public function periodArray(): array
    {
        return [
            'date_from' => $this->fromDate->format('Y-m-d'),
            'date_to' => $this->toDate->format('Y-m-d'),
            'days' => $this->days,
            'previous_date_from' => $this->previousFromDate->format('Y-m-d'),
            'previous_date_to' => $this->previousToDate->format('Y-m-d'),
        ];
    }

    /**
     * @return array{accounts_count: int, stores_count: int}
     */
    public function scopeSummary(): array
    {
        return [
            'accounts_count' => count($this->accountIds),
            'stores_count' => count($this->storeIds),
        ];
    }
}
