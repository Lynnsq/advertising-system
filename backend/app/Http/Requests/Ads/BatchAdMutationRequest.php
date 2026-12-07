<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use Illuminate\Foundation\Http\FormRequest;

class BatchAdMutationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('action'))) {
            $this->merge(['action' => strtolower(trim((string) $this->input('action')))]);
        }
        if (is_string($this->input('value_type'))) {
            $this->merge(['value_type' => strtolower(trim((string) $this->input('value_type')))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'integer', 'min:1'],
            'action' => [
                'required',
                'string',
                'in:enable,pause,delete,set_bid,adjust_bid_pct,adjust_bid_fixed,set_default_bid,adjust_default_bid_pct,adjust_default_bid_fixed,set_daily_budget,adjust_daily_budget_pct,adjust_daily_budget_fixed,set_cpm_bid,adjust_cpm_bid_pct,adjust_cpm_bid_fixed,set_budget,adjust_budget_pct,adjust_budget_fixed',
            ],
            'value_type' => ['sometimes', 'nullable', 'string', 'in:fixed,percent,delta_fixed,delta_percent'],
            'value' => ['sometimes', 'nullable', 'numeric'],
            'force_async' => ['sometimes', 'boolean'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:128'],
        ];
    }
}
