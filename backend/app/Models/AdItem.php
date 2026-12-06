<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AdItem extends Model
{
    use BelongsToTenant, HasAdDataScope, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'ad_account_id',
        'campaign_id',
        'ad_group_id',
        'catalog_product_id',
        'external_id',
        'item_id',
        'sku',
        'title',
        'bid',
        'status',
        'paused_by_guard',
        'sync_state',
        'sync_error',
        'extra_attributes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'ad_account_id' => 'integer',
            'campaign_id' => 'integer',
            'ad_group_id' => 'integer',
            'catalog_product_id' => 'integer',
            'bid' => 'decimal:4',
            'paused_by_guard' => 'boolean',
            'extra_attributes' => 'array',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'ad_account_id' => 'ad_account_id',
            'campaign_id' => 'campaign_id',
            'sku' => 'sku',
        ];
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function adAccount(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'ad_account_id');
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'ad_account_id');
    }

    /**
     * @return BelongsTo<AdCampaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AdCampaign::class, 'campaign_id');
    }

    /**
     * @return BelongsTo<AdGroup, $this>
     */
    public function adGroup(): BelongsTo
    {
        return $this->belongsTo(AdGroup::class, 'ad_group_id');
    }

    /**
     * @return BelongsTo<CatalogProduct, $this>
     */
    public function catalogProduct(): BelongsTo
    {
        return $this->belongsTo(CatalogProduct::class, 'catalog_product_id');
    }
}
