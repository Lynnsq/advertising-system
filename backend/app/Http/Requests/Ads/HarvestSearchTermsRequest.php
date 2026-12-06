<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HarvestSearchTermsRequest extends FormRequest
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
            'target_ad_group_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_groups', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'match_type' => ['sometimes', 'nullable', 'string', 'in:exact,phrase,broad'],
            'bid' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.search_term' => ['required', 'string', 'max:255'],
            'items.*.source_ad_group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.ad_group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.target_ad_group_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_groups', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'items.*.match_type' => ['sometimes', 'nullable', 'string', 'in:exact,phrase,broad'],
            'items.*.bid' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ];
    }
}
