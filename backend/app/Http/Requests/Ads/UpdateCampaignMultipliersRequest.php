<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCampaignMultipliersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'base_bid' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'placement_multipliers' => ['required', 'array'],
            'placement_multipliers.*' => ['nullable', 'numeric', 'min:0', 'max:900'],
            'platform_multipliers' => ['required', 'array'],
            'platform_multipliers.*' => ['nullable', 'numeric', 'min:0', 'max:900'],
            'bidding_strategy' => ['sometimes', 'nullable', 'string', 'max:64'],
            'warn_threshold' => ['sometimes', 'nullable', 'numeric', 'gte:1'],
        ];
    }
}
