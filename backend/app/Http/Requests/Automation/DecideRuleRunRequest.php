<?php

declare(strict_types=1);

namespace App\Http\Requests\Automation;

use Illuminate\Foundation\Http\FormRequest;

class DecideRuleRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('decision_note'))) {
            $trimmed = trim((string) $this->input('decision_note'));
            $this->merge([
                'decision_note' => $trimmed === '' ? null : $trimmed,
            ]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'decision_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
