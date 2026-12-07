<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDssLineItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if (is_string($this->input('name'))) {
            $merged['name'] = trim((string) $this->input('name'));
        }
        if (is_string($this->input('billing_model'))) {
            $merged['billing_model'] = strtolower(trim((string) $this->input('billing_model')));
        }
        if (is_string($this->input('status'))) {
            $merged['status'] = strtolower(trim((string) $this->input('status')));
        }

        if ($merged !== []) {
            $this->merge($merged);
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
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_accounts', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'campaign_id' => [
                'required',
                'integer',
                Rule::exists('ad_campaigns', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'creative_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_creatives', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'name' => ['required', 'string', 'max:255'],
            'billing_model' => ['sometimes', 'nullable', 'string', 'in:cpm'],
            'cpm_bid' => ['required', 'numeric', 'min:0'],
            'budget' => ['required', 'numeric', 'min:0'],
            'audience_segments' => ['sometimes', 'nullable', 'array'],
            'audience_segments.*' => ['string', 'max:128'],
            'placement_slots' => ['sometimes', 'nullable', 'array'],
            'placement_slots.*' => [
                'string',
                'in:homepage_hero,category_banner,search_top_banner,item_page_display,browse_sidebar,app_interstitial',
            ],
            'status' => ['sometimes', 'string', 'in:enabled,paused'],
            'extra_attributes' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
