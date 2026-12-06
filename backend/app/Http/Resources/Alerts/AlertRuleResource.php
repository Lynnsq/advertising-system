<?php

declare(strict_types=1);

namespace App\Http\Resources\Alerts;

use App\Models\AlertRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AlertRule
 */
class AlertRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $adAccount = $this->relationLoaded('adAccount') ? $this->adAccount : null;
        $maskedWebhookUrl = $this->maskedWebhookUrl();
        $hasWebhookUrl = $this->decryptedWebhookUrlSafely() !== null;
        $hasWebhookSecret = $this->hasWebhookSecret();

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'ad_account_id' => $this->ad_account_id !== null ? (int) $this->ad_account_id : null,
            'ad_account_name' => $adAccount?->name,
            'name' => $this->name,
            'metric_type' => $this->metric_type,
            'severity' => $this->severity,
            'threshold_value' => (string) $this->threshold_value,
            'comparison_window_hours' => (int) $this->comparison_window_hours,
            'auto_circuit_break' => (bool) $this->auto_circuit_break,
            'channel' => $this->channel,
            'delivery_mode' => $this->delivery_mode,
            'masked_webhook_url' => $maskedWebhookUrl,
            'webhook_url_masked' => $maskedWebhookUrl,
            'has_webhook_url' => $hasWebhookUrl,
            'has_webhook_secret' => $hasWebhookSecret,
            'cooldown_minutes' => (int) $this->cooldown_minutes,
            'is_enabled' => (bool) $this->is_enabled,
            'last_triggered_at' => $this->last_triggered_at?->utc()->toIso8601ZuluString(),
            'extra_config' => $this->extra_config,
            'logs_count' => isset($this->logs_count) ? (int) $this->logs_count : null,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
