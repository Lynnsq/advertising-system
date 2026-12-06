<?php

declare(strict_types=1);

namespace App\Http\Requests\Alerts;

use App\Domain\Automation\DingTalkNotifier;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateAlertRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if (is_string($this->input('name'))) {
            $normalized['name'] = trim((string) $this->input('name'));
        }

        if (is_string($this->input('metric_type'))) {
            $normalized['metric_type'] = trim((string) $this->input('metric_type'));
        }

        if (is_string($this->input('severity'))) {
            $normalized['severity'] = trim((string) $this->input('severity'));
        }

        if (is_string($this->input('channel'))) {
            $normalized['channel'] = trim((string) $this->input('channel'));
        }

        if (is_string($this->input('delivery_mode'))) {
            $normalized['delivery_mode'] = trim((string) $this->input('delivery_mode'));
        }

        foreach (['webhook_url', 'webhook_secret'] as $secretField) {
            if (is_string($this->input($secretField))) {
                $trimmed = trim((string) $this->input($secretField));
                $normalized[$secretField] = $trimmed === '' ? null : $trimmed;
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId() ?? 0;

        return [
            'ad_account_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_accounts', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'name' => ['sometimes', 'string', 'max:180'],
            'metric_type' => ['sometimes', 'string', 'in:burn_rate,cpc_spike,cvr_drop,api_failure'],
            'severity' => ['sometimes', 'string', 'in:info,warning,critical'],
            'threshold_value' => ['sometimes', 'numeric', 'min:0'],
            'comparison_window_hours' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'auto_circuit_break' => ['sometimes', 'boolean'],
            'channel' => ['sometimes', 'string', 'in:dingtalk'],
            'delivery_mode' => ['sometimes', 'string', 'in:mock,real'],
            'webhook_url' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'max:512'],
            'clear_webhook' => ['sometimes', 'boolean'],
            'cooldown_minutes' => ['sometimes', 'integer', 'min:0', 'max:10080'],
            'is_enabled' => ['sometimes', 'boolean'],
            'extra_config' => ['sometimes', 'nullable', 'array'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $url = $this->input('webhook_url');
                if (! is_string($url) || trim($url) === '') {
                    return;
                }

                if (app(DingTalkNotifier::class)->isMaskedValue($url)) {
                    return;
                }

                if (filter_var($url, FILTER_VALIDATE_URL) === false || ! preg_match('/^https?:\/\//i', $url)) {
                    $validator->errors()->add('webhook_url', 'webhook_url must be a valid HTTP or HTTPS URL.');
                }
            },
        ];
    }
}
