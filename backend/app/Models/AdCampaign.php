<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AdCampaign extends Model
{
    use BelongsToTenant, HasAdDataScope, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'platform_id',
        'ad_account_id',
        'external_id',
        'name',
        'campaign_type',
        'targeting_type',
        'status',
        'daily_budget',
        'total_budget',
        'budget_rollover',
        'start_date',
        'end_date',
        'sync_state',
        'sync_error',
        'last_synced_at',
        'external_updated_at',
        'extra_attributes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'platform_id' => 'integer',
            'ad_account_id' => 'integer',
            'daily_budget' => 'decimal:2',
            'total_budget' => 'decimal:2',
            'budget_rollover' => 'boolean',
            'start_date' => 'date',
            'end_date' => 'date',
            'last_synced_at' => 'datetime',
            'external_updated_at' => 'datetime',
            'extra_attributes' => 'array',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'platform_id' => 'platform_id',
            'ad_account_id' => 'ad_account_id',
            'campaign_id' => 'id',
        ];
    }

    /**
     * @return BelongsTo<AdPlatform, $this>
     */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(AdPlatform::class, 'platform_id');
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
     * @return HasMany<AdGroup, $this>
     */
    public function adGroups(): HasMany
    {
        return $this->hasMany(AdGroup::class, 'campaign_id');
    }

    /**
     * @return HasMany<AdItem, $this>
     */
    public function adItems(): HasMany
    {
        return $this->hasMany(AdItem::class, 'campaign_id');
    }

    /**
     * @return HasMany<AdKeyword, $this>
     */
    public function adKeywords(): HasMany
    {
        return $this->hasMany(AdKeyword::class, 'campaign_id');
    }

    /**
     * @return HasMany<AdNegativeKeyword, $this>
     */
    public function negativeKeywords(): HasMany
    {
        return $this->hasMany(AdNegativeKeyword::class, 'campaign_id');
    }

    /**
     * @return HasMany<AdPlacementDailyMetric, $this>
     */
    public function placementDailyMetrics(): HasMany
    {
        return $this->hasMany(AdPlacementDailyMetric::class, 'campaign_id');
    }

    /**
     * @return HasMany<AdSearchTermMetric, $this>
     */
    public function searchTermMetrics(): HasMany
    {
        return $this->hasMany(AdSearchTermMetric::class, 'campaign_id');
    }

    /**
     * @return HasMany<AdCreative, $this>
     */
    public function creatives(): HasMany
    {
        return $this->hasMany(AdCreative::class, 'campaign_id');
    }

    /**
     * @return HasMany<DaypartingSchedule, $this>
     */
    public function daypartingSchedules(): HasMany
    {
        return $this->hasMany(DaypartingSchedule::class, 'campaign_id');
    }

    /**
     * @return HasMany<DssLineItem, $this>
     */
    public function dssLineItems(): HasMany
    {
        return $this->hasMany(DssLineItem::class, 'campaign_id');
    }
}
