<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim((string) $this->input('name'))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'string', 'in:enabled,paused,scheduled,ended,proposal'],
            'daily_budget' => ['sometimes', 'numeric', 'min:0'],
            'total_budget' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'budget_rollover' => ['sometimes', 'boolean'],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'placement_multipliers' => ['sometimes', 'nullable', 'array'],
            'placement_multipliers.*' => ['nullable', 'numeric', 'min:0', 'max:900'],
            'platform_multipliers' => ['sometimes', 'nullable', 'array'],
            'platform_multipliers.*' => ['nullable', 'numeric', 'min:0', 'max:900'],
            'bidding_strategy' => ['sometimes', 'nullable', 'string', 'max:64'],
            'extra_attributes' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
