<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdSearchTermMetric extends Model
{
    use BelongsToTenant, HasAdDataScope;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'account_id',
        'campaign_id',
        'ad_group_id',
        'metric_date',
        'search_term',
        'source_type',
        'source_keyword_id',
        'currency',
        'impressions',
        'clicks',
        'spend',
        'sales_3d',
        'orders_3d',
        'sales_14d',
        'orders_14d',
        'sales_30d',
        'orders_30d',
        'harvested_status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'account_id' => 'integer',
            'campaign_id' => 'integer',
            'ad_group_id' => 'integer',
            'metric_date' => 'date',
            'source_keyword_id' => 'integer',
            'impressions' => 'integer',
            'clicks' => 'integer',
            'spend' => 'decimal:2',
            'sales_3d' => 'decimal:2',
            'orders_3d' => 'integer',
            'sales_14d' => 'decimal:2',
            'orders_14d' => 'integer',
            'sales_30d' => 'decimal:2',
            'orders_30d' => 'integer',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'ad_account_id' => 'account_id',
            'campaign_id' => 'campaign_id',
        ];
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'account_id');
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function adAccount(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'account_id');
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
     * @return BelongsTo<AdKeyword, $this>
     */
    public function sourceKeyword(): BelongsTo
    {
        return $this->belongsTo(AdKeyword::class, 'source_keyword_id');
    }
}
