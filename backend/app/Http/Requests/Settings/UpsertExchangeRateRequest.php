<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpsertExchangeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if (is_string($this->input('from_currency'))) {
            $normalized['from_currency'] = strtoupper(trim((string) $this->input('from_currency')));
        }

        if (is_string($this->input('to_currency'))) {
            $normalized['to_currency'] = strtoupper(trim((string) $this->input('to_currency')));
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
            'from_currency' => ['required', 'string', 'size:3', 'alpha'],
            'to_currency' => ['required', 'string', 'size:3', 'alpha'],
            'rate' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'effective_date' => ['required', 'date'],
            'is_global' => ['sometimes', 'boolean'],
        ];
    }
}
