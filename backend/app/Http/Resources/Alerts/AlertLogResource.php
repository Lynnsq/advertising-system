<?php

declare(strict_types=1);

namespace App\Http\Resources\Alerts;

use App\Models\AlertLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AlertLog
 */
class AlertLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rule = $this->relationLoaded('rule') ? $this->rule : null;
        $adAccount = $this->relationLoaded('adAccount') ? $this->adAccount : null;
        $campaign = $this->relationLoaded('campaign') ? $this->campaign : null;

        return [
            'id' => (int) ($this->id ?? 0),
            'tenant_id' => (int) $this->tenant_id,
            'alert_rule_id' => $this->alert_rule_id !== null ? (int) $this->alert_rule_id : null,
            'alert_rule_name' => $rule?->name,
            'ad_account_id' => $this->ad_account_id !== null ? (int) $this->ad_account_id : null,
            'ad_account_name' => $adAccount?->name,
            'campaign_id' => $this->campaign_id !== null ? (int) $this->campaign_id : null,
            'campaign_name' => $campaign?->name,
            'metric_type' => $this->metric_type,
            'severity' => $this->severity,
            'title' => $this->title,
            'message' => $this->message,
            'metric_snapshot' => $this->metric_snapshot,
            'circuit_breaker_applied' => (bool) $this->circuit_breaker_applied,
            'delivery_channel' => $this->delivery_channel,
            'delivery_mode' => $this->delivery_mode,
            'webhook_target_masked' => $this->webhook_target_masked,
            'delivery_status' => $this->delivery_status,
            'http_status' => $this->http_status !== null ? (int) $this->http_status : null,
            'response_receipt' => $this->response_receipt,
            'error_message' => $this->error_message,
            'triggered_at' => $this->triggered_at?->utc()->toIso8601ZuluString(),
            'sent_at' => $this->sent_at?->utc()->toIso8601ZuluString(),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
