<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use Illuminate\Foundation\Http\FormRequest;

class MockReviewCreativeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('decision'))) {
            $this->merge([
                'decision' => strtolower(trim((string) $this->input('decision'))),
            ]);
        }

        if ($this->exists('rejection_reason') && is_string($this->input('rejection_reason'))) {
            $trimmed = trim((string) $this->input('rejection_reason'));
            $this->merge([
                'rejection_reason' => $trimmed === '' ? null : $trimmed,
            ]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'rejection_reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:2000'],
        ];
    }
}
