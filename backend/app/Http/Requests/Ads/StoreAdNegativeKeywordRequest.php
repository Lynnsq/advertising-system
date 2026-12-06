<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAdNegativeKeywordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('keyword_text'))) {
            $this->merge(['keyword_text' => trim((string) $this->input('keyword_text'))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId() ?? 0;

        return [
            'ad_account_id' => ['sometimes', 'nullable', 'integer'],
            'campaign_id' => [
                'required',
                'integer',
                Rule::exists('ad_campaigns', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'ad_group_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_groups', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'keyword_text' => ['required', 'string', 'max:255'],
            'match_type' => ['required', 'string', 'in:negative_exact,negative_phrase'],
            'status' => ['sometimes', 'string', 'in:enabled,paused'],
        ];
    }
}
