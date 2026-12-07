<?php

declare(strict_types=1);

namespace App\Http\Requests\Reconciliation;

use Illuminate\Foundation\Http\FormRequest;

class RunReconciliationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('sync_mode'))) {
            $this->merge([
                'sync_mode' => strtolower(trim((string) $this->input('sync_mode'))),
            ]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'sync_mode' => ['sometimes', 'string', 'in:incremental,full'],
            'ad_account_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'async' => ['sometimes', 'boolean'],
            'simulated_changes' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
