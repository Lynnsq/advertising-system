<?php

declare(strict_types=1);

namespace App\Http\Requests\Iam;

use App\Domain\Tenancy\TenantContext;
use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoleRequest extends FormRequest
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
        $tenantId = app(TenantContext::class)->tenantId();
        $roleParam = $this->route('role');
        $roleId = match (true) {
            $roleParam instanceof Role => (int) $roleParam->id,
            is_int($roleParam) => $roleParam,
            is_string($roleParam) && ctype_digit($roleParam) => (int) $roleParam,
            default => null,
        };

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:128',
                'regex:/^[a-z0-9][a-z0-9._-]*$/i',
                Rule::unique('roles', 'name')
                    ->where('tenant_id', $tenantId)
                    ->where('guard_name', 'web')
                    ->ignore($roleId),
            ],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:128'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'permission_ids' => ['sometimes', 'array'],
            'permission_ids.*' => ['integer', 'min:1'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'max:128'],
        ];
    }
}
