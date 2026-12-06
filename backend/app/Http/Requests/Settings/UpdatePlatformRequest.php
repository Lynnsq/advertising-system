<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePlatformRequest extends FormRequest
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
            'name' => ['sometimes', 'string', 'max:128'],
            'is_enabled' => ['sometimes', 'boolean'],
            'capabilities' => ['sometimes', 'nullable', 'array'],
            'adapter_class' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
