<?php

declare(strict_types=1);

namespace App\Http\Requests\Alerts;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EvaluateAlertsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('metric_type'))) {
            $trimmed = trim((string) $this->input('metric_type'));
            $this->merge(['metric_type' => $trimmed === '' ? null : $trimmed]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId() ?? 0;

        return [
            'alert_rule_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('alert_rules', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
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
            'metric_type' => ['sometimes', 'nullable', 'string', 'in:burn_rate,cpc_spike,cvr_drop,api_failure'],
            'dry_run' => ['sometimes', 'boolean'],
            'force' => ['sometimes', 'boolean'],
            'simulated_metrics' => ['sometimes', 'nullable', 'array'],
            'simulated_metrics.*' => ['nullable'],
        ];
    }
}
