<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAdNegativeKeywordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('keyword_text'))) {
            $this->merge(['keyword_text' => trim((string) $this->input('keyword_text'))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'keyword_text' => ['sometimes', 'string', 'max:255'],
            'match_type' => ['sometimes', 'string', 'in:negative_exact,negative_phrase'],
            'status' => ['sometimes', 'string', 'in:enabled,paused'],
        ];
    }
}
