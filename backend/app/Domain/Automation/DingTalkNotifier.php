<?php

declare(strict_types=1);

namespace App\Domain\Automation;

use App\Models\AlertLog;
use App\Models\AlertRule;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class DingTalkNotifier
{
    /**
     * @return array{
     *     webhook_url: ?string,
     *     webhook_secret: ?string,
     *     masked_url: ?string,
     *     source: string,
     * }
     */
    public function resolveTarget(
        ?AlertRule $rule = null,
        ?Tenant $tenant = null,
        ?string $explicitWebhookUrl = null,
        ?string $explicitSecret = null,
    ): array {
        $resolvedUrl = null;
        $urlSource = 'none';

        if ($this->isUsableSecretInput($explicitWebhookUrl)) {
            $resolvedUrl = trim((string) $explicitWebhookUrl);
            $urlSource = 'explicit';
        } elseif ($rule instanceof AlertRule && $rule->decryptedWebhookUrlSafely() !== null) {
            $resolvedUrl = trim((string) $rule->decryptedWebhookUrlSafely());
            $urlSource = 'alert_rule';
        } elseif ($tenant instanceof Tenant && is_array($tenant->settings)) {
            $tenantUrl = $tenant->settings['dingtalk_webhook_url'] ?? null;
            if (is_string($tenantUrl) && trim($tenantUrl) !== '' && ! $this->isMaskedValue($tenantUrl)) {
                $resolvedUrl = trim($tenantUrl);
                $urlSource = 'tenant_settings';
            }
        }

        $resolvedSecret = null;
        if ($this->isUsableSecretInput($explicitSecret)) {
            $resolvedSecret = trim((string) $explicitSecret);
        } elseif ($rule instanceof AlertRule && $rule->decryptedWebhookSecretSafely() !== null) {
            $resolvedSecret = trim((string) $rule->decryptedWebhookSecretSafely());
        } elseif ($tenant instanceof Tenant && is_array($tenant->settings)) {
            $tenantSecret = $tenant->settings['dingtalk_secret'] ?? null;
            if (is_string($tenantSecret) && trim($tenantSecret) !== '' && ! $this->isMaskedValue($tenantSecret)) {
                $resolvedSecret = trim($tenantSecret);
            }
        }

        return [
            'webhook_url' => $resolvedUrl,
            'webhook_secret' => $resolvedSecret,
            'masked_url' => $this->maskWebhookUrl($resolvedUrl),
            'source' => $urlSource,
        ];
    }

    public function maskWebhookUrl(?string $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $trimmed = trim($url);

        $maskedQuery = preg_replace_callback(
            '/([?&](?:access_token|token|secret|sign|key)=)([^&]+)/i',
            fn (array $matches): string => $matches[1].$this->maskSecret($matches[2]),
            $trimmed,
        );

        $result = is_string($maskedQuery) ? $maskedQuery : $this->maskSecret($trimmed);

        $maskedSegment = preg_replace_callback(
            '/(\/(?:access_token|token|secret|key)\/)([^\/?#]+)/i',
            fn (array $matches): string => $matches[1].$this->maskSecret($matches[2]),
            $result,
        );

        return is_string($maskedSegment) ? $maskedSegment : $result;
    }

    public function isMaskedValue(?string $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $trimmed = trim($value);

        return $trimmed !== '' && (str_contains($trimmed, '****') || preg_match('/^\*+$/', $trimmed) === 1);
    }

    public function buildSignedUrl(string $webhookUrl, ?string $secret, ?int $timestampMs = null): string
    {
        if ($secret === null || trim($secret) === '') {
            return $webhookUrl;
        }

        $timestamp = $timestampMs ?? (int) round(microtime(true) * 1000);
        $stringToSign = $timestamp."\n".$secret;
        $hmac = hash_hmac('sha256', $stringToSign, $secret, true);
        $sign = urlencode(base64_encode($hmac));
        $separator = str_contains($webhookUrl, '?') ? '&' : '?';

        return sprintf('%s%stimestamp=%d&sign=%s', $webhookUrl, $separator, $timestamp, $sign);
    }

    /**
     * @return array{msgtype: string, markdown: array{title: string, text: string}}
     */
    public function buildMarkdownPayload(AlertLog $log, ?AlertRule $rule = null): array
    {
        $severityLabel = strtoupper((string) $log->severity);
        $metricLabel = (string) $log->metric_type;
        $triggeredAt = ($log->triggered_at ?? Carbon::now('UTC'))->utc()->toIso8601ZuluString();

        $lines = [
            sprintf('### [%s] %s', $severityLabel, $log->title),
            '',
            sprintf('- **Metric**: `%s`', $metricLabel),
        ];

        if ($rule instanceof AlertRule) {
            $lines[] = sprintf('- **Rule**: %s (#%d)', $rule->name, (int) $rule->id);
        }

        if ($log->ad_account_id !== null) {
            $lines[] = sprintf('- **Ad Account ID**: `%d`', (int) $log->ad_account_id);
        }

        if ($log->campaign_id !== null) {
            $lines[] = sprintf('- **Campaign ID**: `%d`', (int) $log->campaign_id);
        }

        $lines[] = sprintf('- **Circuit Breaker**: %s', $log->circuit_breaker_applied ? 'APPLIED (Paused)' : 'No');
        $lines[] = sprintf('- **Triggered At (UTC)**: `%s`', (string) $triggeredAt);
        $lines[] = '';
        $lines[] = $log->message;

        $snapshot = is_array($log->metric_snapshot) ? $log->metric_snapshot : [];
        if ($snapshot !== []) {
            if (isset($snapshot['observed_value'])) {
                $lines[] = '';
                $lines[] = sprintf(
                    '> Observed: `%s` | Threshold: `%s`',
                    (string) $snapshot['observed_value'],
                    (string) ($snapshot['threshold_value'] ?? ''),
                );
            }
        }

        return [
            'msgtype' => 'markdown',
            'markdown' => [
                'title' => Str::limit($log->title, 120, ''),
                'text' => implode("\n", $lines),
            ],
        ];
    }

    public function deliverLog(
        AlertLog $log,
        ?AlertRule $rule = null,
        ?string $explicitWebhookUrl = null,
        ?string $explicitSecret = null,
    ): AlertLog {
        $tenant = $log->tenant_id !== null
            ? Tenant::query()->find((int) $log->tenant_id)
            : null;

        $target = $this->resolveTarget(
            rule: $rule,
            tenant: $tenant,
            explicitWebhookUrl: $explicitWebhookUrl,
            explicitSecret: $explicitSecret,
        );

        $mode = in_array($log->delivery_mode, ['mock', 'real'], true)
            ? (string) $log->delivery_mode
            : ($rule instanceof AlertRule && in_array($rule->delivery_mode, ['mock', 'real'], true) ? $rule->delivery_mode : 'mock');

        $maskedTarget = $target['masked_url']
            ?? $log->webhook_target_masked
            ?? ($mode === 'mock' ? 'mock://dingtalk-local-sink' : null);

        $markdownPayload = $this->buildMarkdownPayload($log, $rule);
        $now = Carbon::now('UTC');

        if ($mode === 'mock') {
            $log->forceFill([
                'delivery_mode' => 'mock',
                'webhook_target_masked' => $maskedTarget,
                'delivery_status' => 'mock_sent',
                'http_status' => 200,
                'response_receipt' => [
                    'mock_sink' => true,
                    'errcode' => 0,
                    'errmsg' => 'ok (mock sink)',
                    'target_source' => $target['source'],
                    'payload_preview' => $markdownPayload,
                ],
                'error_message' => null,
                'sent_at' => $now,
            ])->save();

            return $log->fresh(['rule', 'adAccount', 'campaign']) ?? $log;
        }

        $webhookUrl = $target['webhook_url'];
        if ($webhookUrl === null || trim($webhookUrl) === '') {
            $log->forceFill([
                'delivery_mode' => 'real',
                'webhook_target_masked' => $maskedTarget,
                'delivery_status' => 'failed',
                'http_status' => null,
                'response_receipt' => [
                    'errcode' => -1,
                    'errmsg' => 'DingTalk webhook URL is not configured',
                ],
                'error_message' => 'DingTalk webhook URL is not configured.',
                'sent_at' => null,
            ])->save();

            return $log->fresh(['rule', 'adAccount', 'campaign']) ?? $log;
        }

        $signedUrl = $this->buildSignedUrl($webhookUrl, $target['webhook_secret']);

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->asJson()
                ->post($signedUrl, $markdownPayload);

            $bodyJson = $response->json();
            $errcode = is_array($bodyJson) && array_key_exists('errcode', $bodyJson)
                ? (int) $bodyJson['errcode']
                : null;
            $ok = $response->successful() && ($errcode === null || $errcode === 0);

            $receipt = is_array($bodyJson)
                ? $this->sanitizeReceipt($bodyJson)
                : [
                    'status' => $response->status(),
                    'raw_body' => Str::limit($this->sanitizeText((string) $response->body()), 500),
                ];

            $errorMessage = null;
            if (! $ok) {
                $rawErr = is_array($bodyJson) && isset($bodyJson['errmsg'])
                    ? (string) $bodyJson['errmsg']
                    : sprintf('DingTalk webhook returned HTTP %d.', $response->status());
                $errorMessage = Str::limit($this->sanitizeText($rawErr), 1000);
            }

            $log->forceFill([
                'delivery_mode' => 'real',
                'webhook_target_masked' => $maskedTarget,
                'delivery_status' => $ok ? 'sent' : 'failed',
                'http_status' => $response->status(),
                'response_receipt' => $receipt,
                'error_message' => $errorMessage,
                'sent_at' => $ok ? $now : null,
            ])->save();
        } catch (Throwable $e) {
            $log->forceFill([
                'delivery_mode' => 'real',
                'webhook_target_masked' => $maskedTarget,
                'delivery_status' => 'failed',
                'http_status' => null,
                'response_receipt' => [
                    'exception' => class_basename($e),
                ],
                'error_message' => Str::limit($this->sanitizeText($e->getMessage()), 1000),
                'sent_at' => null,
            ])->save();
        }

        return $log->fresh(['rule', 'adAccount', 'campaign']) ?? $log;
    }

    public function sendTest(
        int $tenantId,
        ?AlertRule $rule = null,
        ?string $deliveryMode = null,
        ?string $explicitWebhookUrl = null,
        ?string $explicitSecret = null,
        ?string $title = null,
        ?string $message = null,
    ): AlertLog {
        $tenant = Tenant::query()->find($tenantId);
        $resolvedMode = in_array($deliveryMode, ['mock', 'real'], true)
            ? $deliveryMode
            : ($rule instanceof AlertRule && in_array($rule->delivery_mode, ['mock', 'real'], true) ? $rule->delivery_mode : 'mock');

        $target = $this->resolveTarget(
            rule: $rule,
            tenant: $tenant,
            explicitWebhookUrl: $explicitWebhookUrl,
            explicitSecret: $explicitSecret,
        );

        $now = Carbon::now('UTC');
        $resolvedTitle = is_string($title) && trim($title) !== ''
            ? Str::limit(trim($title), 255, '')
            : 'DingTalk Webhook Connectivity Test';
        $resolvedMessage = is_string($message) && trim($message) !== ''
            ? trim($message)
            : sprintf('Test alert dispatched for tenant #%d via %s mode.', $tenantId, $resolvedMode);

        /** @var AlertLog $log */
        $log = AlertLog::query()->create([
            'tenant_id' => $tenantId,
            'alert_rule_id' => $rule?->id,
            'ad_account_id' => $rule?->ad_account_id,
            'campaign_id' => null,
            'metric_type' => $rule?->metric_type ?? 'burn_rate',
            'severity' => $rule?->severity ?? 'info',
            'title' => $resolvedTitle,
            'message' => $resolvedMessage,
            'metric_snapshot' => [
                'is_test' => true,
                'target_source' => $target['source'],
            ],
            'circuit_breaker_applied' => false,
            'delivery_channel' => 'dingtalk',
            'delivery_mode' => $resolvedMode,
            'webhook_target_masked' => $target['masked_url'] ?? ($resolvedMode === 'mock' ? 'mock://dingtalk-local-sink' : null),
            'delivery_status' => 'pending',
            'triggered_at' => $now,
        ]);

        return $this->deliverLog($log, $rule, $explicitWebhookUrl, $explicitSecret);
    }

    public function sanitizeText(string $text): string
    {
        $sanitized = preg_replace_callback(
            '/([?&](?:access_token|token|secret|sign|key)=)([^&\s"\')]+)/i',
            fn (array $matches): string => $matches[1].$this->maskSecret($matches[2]),
            $text,
        );

        $result = is_string($sanitized) ? $sanitized : $text;

        $segmentSanitized = preg_replace_callback(
            '/(\/(?:access_token|token|secret|key)\/)([^\/?#\s"\')]+)/i',
            fn (array $matches): string => $matches[1].$this->maskSecret($matches[2]),
            $result,
        );

        return is_string($segmentSanitized) ? $segmentSanitized : $result;
    }

    /**
     * @param  array<string|int, mixed>  $data
     * @return array<string|int, mixed>
     */
    private function sanitizeReceipt(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeReceipt($value);

                continue;
            }

            if (is_string($value)) {
                if (str_contains($lowerKey, 'secret') || str_contains($lowerKey, 'token') || str_contains($lowerKey, 'sign')) {
                    $sanitized[$key] = $this->maskSecret($value);

                    continue;
                }

                $sanitized[$key] = $this->sanitizeText($value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    private function isUsableSecretInput(?string $value): bool
    {
        return is_string($value) && trim($value) !== '' && ! $this->isMaskedValue($value);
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
