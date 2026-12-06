<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCampaignRequest extends FormRequest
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
        $tenantId = app(TenantContext::class)->tenantId() ?? 0;

        return [
            'ad_account_id' => [
                'required',
                'integer',
                Rule::exists('ad_accounts', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'name' => ['required', 'string', 'max:255'],
            'campaign_type' => ['required', 'string', 'in:sponsored_products,sponsored_brands,sponsored_videos,dss'],
            'targeting_type' => ['required', 'string', 'in:auto,manual,audience'],
            'status' => ['sometimes', 'string', 'in:enabled,paused,scheduled,ended,proposal'],
            'daily_budget' => ['required', 'numeric', 'min:0'],
            'total_budget' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'budget_rollover' => ['sometimes', 'boolean'],
            'start_date' => ['required', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
            'placement_multipliers' => ['sometimes', 'nullable', 'array'],
            'placement_multipliers.*' => ['nullable', 'numeric', 'min:0', 'max:900'],
            'platform_multipliers' => ['sometimes', 'nullable', 'array'],
            'platform_multipliers.*' => ['nullable', 'numeric', 'min:0', 'max:900'],
            'bidding_strategy' => ['sometimes', 'nullable', 'string', 'max:64'],
            'extra_attributes' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
