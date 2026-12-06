<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CloneCampaignRequest extends FormRequest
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
            'target_ad_account_id' => [
                'required',
                'integer',
                Rule::exists('ad_accounts', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'string', 'in:enabled,paused,scheduled,ended,proposal'],
            'include_ad_groups' => ['sometimes', 'boolean'],
            'include_items' => ['sometimes', 'boolean'],
            'include_keywords' => ['sometimes', 'boolean'],
            'include_negative_keywords' => ['sometimes', 'boolean'],
            'daily_budget' => ['sometimes', 'numeric', 'min:0'],
            'total_budget' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
