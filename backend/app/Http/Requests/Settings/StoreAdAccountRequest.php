<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAdAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['external_id', 'name', 'timezone'] as $field) {
            if (is_string($this->input($field))) {
                $normalized[$field] = trim((string) $this->input($field));
            }
        }

        foreach (['brand', 'product_line'] as $nullableField) {
            if (is_string($this->input($nullableField))) {
                $trimmed = trim((string) $this->input($nullableField));
                $normalized[$nullableField] = $trimmed === '' ? null : $trimmed;
            }
        }

        if (is_string($this->input('marketplace'))) {
            $normalized['marketplace'] = strtoupper(trim((string) $this->input('marketplace')));
        }

        if (is_string($this->input('currency'))) {
            $normalized['currency'] = strtoupper(trim((string) $this->input('currency')));
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId() ?? 0;
        $platformId = (int) $this->input('platform_id', 0);

        return [
            'platform_id' => ['required', 'integer', Rule::exists('ad_platforms', 'id')],
            'store_id' => [
                'required',
                'integer',
                Rule::exists('stores', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'credential_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('platform_credentials', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'external_id' => [
                'required',
                'string',
                'max:128',
                Rule::unique('ad_accounts', 'external_id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->where('platform_id', $platformId),
                ),
            ],
            'name' => ['required', 'string', 'max:128'],
            'account_type' => ['required', 'string', 'in:3p_seller,1p_supplier'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:128'],
            'product_line' => ['sometimes', 'nullable', 'string', 'max:128'],
            'owner_user_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'marketplace' => ['required', 'string', 'max:16'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'timezone' => ['required', 'string', 'max:64', 'timezone:all'],
            'status' => ['sometimes', 'string', 'in:active,paused,inactive'],
            'sync_status' => ['sometimes', 'string', 'in:idle,syncing,synced,error'],
            'extra_attributes' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
