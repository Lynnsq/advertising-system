<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCredentialRequest extends FormRequest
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
            'platform_id' => ['required', 'integer', Rule::exists('ad_platforms', 'id')],
            'name' => ['required', 'string', 'max:128'],
            'auth_type' => ['required', 'string', 'max:32'],
            'credentials' => ['required', 'array', 'min:1'],
            'credentials.*' => ['nullable', 'string', 'max:2048'],
            'status' => ['sometimes', 'string', 'in:active,invalid,expired,inactive'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $credentials = $this->input('credentials');
            if (! is_array($credentials)) {
                return;
            }

            $hasValue = false;
            foreach ($credentials as $value) {
                if (is_string($value) && trim($value) !== '') {
                    $hasValue = true;
                    break;
                }
            }

            if (! $hasValue) {
                $validator->errors()->add('credentials', 'At least one non-empty credential field is required.');
            }
        });
    }
}
