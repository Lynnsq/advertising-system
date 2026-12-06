<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AdGroup extends Model
{
    use BelongsToTenant, HasAdDataScope, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'ad_account_id',
        'campaign_id',
        'external_id',
        'name',
        'status',
        'default_bid',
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
            'default_bid' => 'decimal:4',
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
     * @return HasMany<AdItem, $this>
     */
    public function adItems(): HasMany
    {
        return $this->hasMany(AdItem::class, 'ad_group_id');
    }

    /**
     * @return HasMany<AdKeyword, $this>
     */
    public function adKeywords(): HasMany
    {
        return $this->hasMany(AdKeyword::class, 'ad_group_id');
    }

    /**
     * @return HasMany<AdNegativeKeyword, $this>
     */
    public function negativeKeywords(): HasMany
    {
        return $this->hasMany(AdNegativeKeyword::class, 'ad_group_id');
    }

    /**
     * @return HasMany<AdSearchTermMetric, $this>
     */
    public function searchTermMetrics(): HasMany
    {
        return $this->hasMany(AdSearchTermMetric::class, 'ad_group_id');
    }
}
