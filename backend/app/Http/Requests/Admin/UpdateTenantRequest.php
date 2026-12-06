<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Tenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTenantRequest extends FormRequest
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
        $tenant = $this->route('tenant');
        $tenantId = $tenant instanceof Tenant ? $tenant->id : $tenant;

        return [
            'code' => ['sometimes', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/i', Rule::unique('tenants', 'code')->ignore($tenantId)],
            'name' => ['sometimes', 'string', 'max:128'],
            'status' => ['sometimes', 'string', 'in:active,inactive,suspended'],
            'default_currency' => ['sometimes', 'string', 'size:3'],
            'default_timezone' => ['sometimes', 'string', 'max:64', 'timezone:all'],
            'settings' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
