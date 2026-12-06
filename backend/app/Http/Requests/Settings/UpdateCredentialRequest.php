<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCredentialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if (is_string($this->input('name'))) {
            $normalized['name'] = trim((string) $this->input('name'));
        }

        if (is_string($this->input('auth_type'))) {
            $normalized['auth_type'] = trim((string) $this->input('auth_type'));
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
        return [
            'platform_id' => ['sometimes', 'integer', Rule::exists('ad_platforms', 'id')],
            'name' => ['sometimes', 'string', 'max:128'],
            'auth_type' => ['sometimes', 'string', 'max:32'],
            'credentials' => ['sometimes', 'nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:2048'],
            'status' => ['sometimes', 'string', 'in:active,invalid,expired,inactive'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
