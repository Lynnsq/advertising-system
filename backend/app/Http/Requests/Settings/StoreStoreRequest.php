<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['code', 'name', 'seller_id'] as $field) {
            if (is_string($this->input($field))) {
                $normalized[$field] = trim((string) $this->input($field));
            }
        }

        if (is_string($this->input('marketplace'))) {
            $normalized['marketplace'] = strtoupper(trim((string) $this->input('marketplace')));
        }

        if (is_string($this->input('currency'))) {
            $normalized['currency'] = strtoupper(trim((string) $this->input('currency')));
        }

        if (is_string($this->input('timezone'))) {
            $normalized['timezone'] = trim((string) $this->input('timezone'));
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
            'code' => [
                'required',
                'string',
                'max:64',
                Rule::unique('stores', 'code')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->where('platform_id', $platformId),
                ),
            ],
            'name' => ['required', 'string', 'max:128'],
            'marketplace' => ['required', 'string', 'max:16'],
            'seller_type' => ['required', 'string', 'in:3p_seller,1p_supplier'],
            'seller_id' => ['sometimes', 'nullable', 'string', 'max:128'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'timezone' => ['required', 'string', 'max:64', 'timezone:all'],
            'status' => ['sometimes', 'string', 'in:active,inactive'],
        ];
    }
}
