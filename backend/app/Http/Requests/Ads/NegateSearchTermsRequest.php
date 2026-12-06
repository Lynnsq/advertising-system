<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class NegateSearchTermsRequest extends FormRequest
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
        $tenantId = app(TenantContext::class)->tenantId() ?? 0;

        return [
            'level' => ['sometimes', 'nullable', 'string', 'in:campaign,ad_group'],
            'campaign_id' => [
                'sometimes',
                'nullable',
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
            'match_type' => ['sometimes', 'nullable', 'string', 'in:negative_exact,negative_phrase'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.search_term' => ['required', 'string', 'max:255'],
            'items.*.campaign_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_campaigns', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'items.*.ad_group_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_groups', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'items.*.match_type' => ['sometimes', 'nullable', 'string', 'in:negative_exact,negative_phrase'],
        ];
    }
}
