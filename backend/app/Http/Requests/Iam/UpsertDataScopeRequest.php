<?php

declare(strict_types=1);

namespace App\Http\Requests\Iam;

use Illuminate\Foundation\Http\FormRequest;

class UpsertDataScopeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_array($this->input('sku_list'))) {
            $normalized = [];
            foreach ($this->input('sku_list') as $item) {
                if (is_string($item)) {
                    $trimmed = trim($item);
                    if ($trimmed !== '') {
                        $normalized[] = $trimmed;
                    }
                } else {
                    $normalized[] = $item;
                }
            }

            $this->merge(['sku_list' => array_values(array_unique($normalized, SORT_REGULAR))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'subject_type' => ['required', 'string', 'in:role,department,user'],
            'subject_id' => ['required', 'integer', 'min:1'],
            'scope_mode' => ['required', 'string', 'in:all,custom'],
            'platform_ids' => ['sometimes', 'nullable', 'array'],
            'platform_ids.*' => ['integer', 'min:1'],
            'store_ids' => ['sometimes', 'nullable', 'array'],
            'store_ids.*' => ['integer', 'min:1'],
            'ad_account_ids' => ['sometimes', 'nullable', 'array'],
            'ad_account_ids.*' => ['integer', 'min:1'],
            'sku_list' => ['sometimes', 'nullable', 'array'],
            'sku_list.*' => ['string', 'max:128'],
            'campaign_ids' => ['sometimes', 'nullable', 'array'],
            'campaign_ids.*' => ['integer', 'min:1'],
        ];
    }
}
