<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDictionaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['group_code', 'item_key', 'label_zh', 'label_en'] as $field) {
            if (is_string($this->input($field))) {
                $normalized[$field] = trim((string) $this->input($field));
            }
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
            'group_code' => ['sometimes', 'string', 'max:64'],
            'item_key' => ['sometimes', 'string', 'max:64'],
            'label_zh' => ['sometimes', 'string', 'max:128'],
            'label_en' => ['sometimes', 'string', 'max:128'],
            'sort_order' => ['sometimes', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
            'extra' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
