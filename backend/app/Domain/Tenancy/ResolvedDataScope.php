<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

final readonly class ResolvedDataScope
{
    /**
     * @param  list<int>  $platformIds
     * @param  list<int>  $storeIds
     * @param  list<int>  $adAccountIds
     * @param  list<string>  $skuList
     * @param  list<int>  $campaignIds
     */
    public function __construct(
        public string $mode,
        public string $source,
        public array $platformIds = [],
        public array $storeIds = [],
        public array $adAccountIds = [],
        public array $skuList = [],
        public array $campaignIds = [],
    ) {}

    public function isAll(): bool
    {
        return $this->mode === 'all';
    }

    public function isCustom(): bool
    {
        return $this->mode === 'custom';
    }

    /**
     * @return array{
     *     mode: string,
     *     source: string,
     *     platform_ids: list<int>,
     *     store_ids: list<int>,
     *     ad_account_ids: list<int>,
     *     sku_list: list<string>,
     *     campaign_ids: list<int>
     * }
     */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode,
            'source' => $this->source,
            'platform_ids' => $this->platformIds,
            'store_ids' => $this->storeIds,
            'ad_account_ids' => $this->adAccountIds,
            'sku_list' => $this->skuList,
            'campaign_ids' => $this->campaignIds,
        ];
    }
}
