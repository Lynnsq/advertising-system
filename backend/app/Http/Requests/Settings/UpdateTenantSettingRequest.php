<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantSettingRequest extends FormRequest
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

        if (is_string($this->input('default_currency'))) {
            $normalized['default_currency'] = strtoupper(trim((string) $this->input('default_currency')));
        }

        if (is_string($this->input('default_timezone'))) {
            $normalized['default_timezone'] = trim((string) $this->input('default_timezone'));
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
        return [
            'name' => ['sometimes', 'string', 'max:128'],
            'default_currency' => ['sometimes', 'string', 'size:3', 'alpha'],
            'default_timezone' => ['sometimes', 'string', 'max:64', 'timezone:all'],
            'settings' => ['sometimes', 'nullable', 'array'],
            'settings.*' => ['nullable'],
            'settings.approval_enabled' => ['sometimes', 'nullable', 'boolean'],
            'settings.approval_budget_threshold' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'settings.approval_budget_increase_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'settings.max_effective_cpc_multiplier_warn' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'settings.circuit_breaker_daily_spend_pct' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'settings.approval_budget_increase_pct' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'settings.approval_batch_pause_threshold' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'settings.max_effective_bid_warning' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'settings.circuit_breaker_multiplier' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'settings.dingtalk_webhook_url' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'settings.dingtalk_secret' => ['sometimes', 'nullable', 'string', 'max:512'],
        ];
    }
}
