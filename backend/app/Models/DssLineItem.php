<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DssLineItem extends Model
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
        'billing_model',
        'cpm_bid',
        'budget',
        'audience_segments',
        'placement_slots',
        'creative_id',
        'status',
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
            'ad_account_id' => 'integer',
            'campaign_id' => 'integer',
            'creative_id' => 'integer',
            'cpm_bid' => 'decimal:4',
            'budget' => 'decimal:2',
            'audience_segments' => 'array',
            'placement_slots' => 'array',
            'extra_attributes' => 'array',
            'last_synced_at' => 'datetime',
            'external_updated_at' => 'datetime',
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
     * @return BelongsTo<AdCampaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AdCampaign::class, 'campaign_id');
    }

    /**
     * @return BelongsTo<AdCreative, $this>
     */
    public function creative(): BelongsTo
    {
        return $this->belongsTo(AdCreative::class, 'creative_id');
    }
}
