<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

final readonly class AnalyticsFilterCriteria
{
    public function __construct(
        public ?string $dateFrom = null,
        public ?string $dateTo = null,
        public string $attributionWindow = '14d',
        public string $displayCurrency = 'USD',
        public ?int $platformId = null,
        public ?string $marketplace = null,
        public ?int $storeId = null,
        public ?int $adAccountId = null,
        public ?string $accountType = null,
        public ?string $brand = null,
        public ?string $productLine = null,
        public ?int $ownerUserId = null,
        public ?int $campaignId = null,
        public ?int $adGroupId = null,
        public ?string $campaignType = null,
        public ?string $targetingType = null,
    ) {}

    public function hasCampaignFilter(): bool
    {
        return $this->campaignId !== null
            || $this->adGroupId !== null
            || ($this->campaignType !== null && $this->campaignType !== '')
            || ($this->targetingType !== null && $this->targetingType !== '');
    }
}
