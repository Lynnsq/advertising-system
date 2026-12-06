<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTenantRequest extends FormRequest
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
        return [
            'code' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/i', Rule::unique('tenants', 'code')],
            'name' => ['required', 'string', 'max:128'],
            'status' => ['sometimes', 'string', 'in:active,inactive,suspended'],
            'default_currency' => ['sometimes', 'string', 'size:3'],
            'default_timezone' => ['sometimes', 'string', 'max:64', 'timezone:all'],
            'settings' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
