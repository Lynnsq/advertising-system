<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAdItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['item_id', 'sku', 'title'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim((string) $this->input($field))]);
            }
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
            'campaign_id' => ['sometimes', 'nullable', 'integer'],
            'ad_group_id' => [
                'required',
                'integer',
                Rule::exists('ad_groups', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'catalog_product_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('catalog_products', 'id')->where(
                    static fn ($query) => $query->where('tenant_id', $tenantId),
                ),
            ],
            'item_id' => ['required_without:catalog_product_id', 'nullable', 'string', 'max:64'],
            'sku' => ['required_without:catalog_product_id', 'nullable', 'string', 'max:64'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'bid' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', 'string', 'in:enabled,paused'],
        ];
    }
}
