<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlertLog extends Model
{
    use BelongsToTenant, HasAdDataScope;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'alert_rule_id',
        'ad_account_id',
        'campaign_id',
        'metric_type',
        'severity',
        'title',
        'message',
        'metric_snapshot',
        'circuit_breaker_applied',
        'delivery_channel',
        'delivery_mode',
        'webhook_target_masked',
        'delivery_status',
        'http_status',
        'response_receipt',
        'error_message',
        'triggered_at',
        'sent_at',
        'seed_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'alert_rule_id' => 'integer',
            'ad_account_id' => 'integer',
            'campaign_id' => 'integer',
            'metric_snapshot' => 'array',
            'circuit_breaker_applied' => 'boolean',
            'http_status' => 'integer',
            'response_receipt' => 'array',
            'triggered_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'ad_account_id' => 'ad_account_id',
        ];
    }

    /**
     * @return BelongsTo<AlertRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AlertRule::class, 'alert_rule_id');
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
}
