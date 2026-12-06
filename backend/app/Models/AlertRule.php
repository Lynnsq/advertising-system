<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Throwable;

class AlertRule extends Model
{
    use BelongsToTenant, HasAdDataScope, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'ad_account_id',
        'name',
        'metric_type',
        'severity',
        'threshold_value',
        'comparison_window_hours',
        'auto_circuit_break',
        'channel',
        'delivery_mode',
        'webhook_url_encrypted',
        'webhook_secret_encrypted',
        'cooldown_minutes',
        'is_enabled',
        'last_triggered_at',
        'extra_config',
        'seed_key',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'webhook_url_encrypted',
        'webhook_secret_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'ad_account_id' => 'integer',
            'threshold_value' => 'decimal:4',
            'comparison_window_hours' => 'integer',
            'auto_circuit_break' => 'boolean',
            'webhook_url_encrypted' => 'encrypted',
            'webhook_secret_encrypted' => 'encrypted',
            'cooldown_minutes' => 'integer',
            'is_enabled' => 'boolean',
            'last_triggered_at' => 'datetime',
            'extra_config' => 'array',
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
     * @return BelongsTo<AdAccount, $this>
     */
    public function adAccount(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'ad_account_id');
    }

    /**
     * @return HasMany<AlertLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(AlertLog::class, 'alert_rule_id');
    }

    public function decryptedWebhookUrlSafely(): ?string
    {
        try {
            $value = $this->webhook_url_encrypted;

            if (! is_string($value) || trim($value) === '') {
                return null;
            }

            return $value;
        } catch (Throwable) {
            return null;
        }
    }

    public function decryptedWebhookSecretSafely(): ?string
    {
        try {
            $value = $this->webhook_secret_encrypted;

            if (! is_string($value) || trim($value) === '') {
                return null;
            }

            return $value;
        } catch (Throwable) {
            return null;
        }
    }

    public function maskedWebhookUrl(): ?string
    {
        $url = $this->decryptedWebhookUrlSafely();

        if ($url === null) {
            return null;
        }

        $masked = preg_replace_callback(
            '/([?&](?:access_token|token|secret|sign|key)=)([^&]+)/i',
            fn (array $matches): string => $matches[1].$this->maskSecret($matches[2]),
            $url,
        );

        $result = is_string($masked) ? $masked : $this->maskSecret($url);

        $segmentMasked = preg_replace_callback(
            '/(\/(?:access_token|token|secret|key)\/)([^\/?#]+)/i',
            fn (array $matches): string => $matches[1].$this->maskSecret($matches[2]),
            $result,
        );

        return is_string($segmentMasked) ? $segmentMasked : $result;
    }

    public function hasWebhookSecret(): bool
    {
        return $this->decryptedWebhookSecretSafely() !== null;
    }

    private function maskSecret(string $value): string
    {
        $length = strlen($value);

        if ($length === 0) {
            return '';
        }

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        if ($length <= 8) {
            return substr($value, 0, 2).'****'.substr($value, -2);
        }

        return substr($value, 0, 4).'****'.substr($value, -4);
    }
}
