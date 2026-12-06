<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CheckCatalogReadinessRequest extends FormRequest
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
            'product_ids' => ['sometimes', 'array'],
            'product_ids.*' => ['required', 'integer', 'min:1'],
            'store_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('stores', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'item_ids' => ['sometimes', 'array'],
            'item_ids.*' => ['required', 'string', 'max:64'],
        ];
    }
}
