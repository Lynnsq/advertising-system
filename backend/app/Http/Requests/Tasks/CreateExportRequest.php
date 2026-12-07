<?php

declare(strict_types=1);

namespace App\Http\Requests\Tasks;

use Illuminate\Foundation\Http\FormRequest;

class CreateExportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if (is_string($this->input('dataset'))) {
            $normalized['dataset'] = strtolower(trim((string) $this->input('dataset')));
        }

        if (is_string($this->input('format'))) {
            $normalized['format'] = strtolower(trim((string) $this->input('format')));
        }

        if ($this->has('attribution_window')) {
            $rawWindow = $this->input('attribution_window');
            if (is_string($rawWindow)) {
                $trimmed = strtolower(trim($rawWindow));
                $normalized['attribution_window'] = $trimmed === '' ? null : $trimmed;
            }
        }

        if ($this->has('display_currency')) {
            $rawCurrency = $this->input('display_currency');
            if (is_string($rawCurrency)) {
                $trimmed = strtoupper(trim($rawCurrency));
                $normalized['display_currency'] = $trimmed === '' ? null : $trimmed;
            }
        }

        if ($this->has('idempotency_key')) {
            $rawKey = $this->input('idempotency_key');
            if (is_string($rawKey)) {
                $trimmed = trim($rawKey);
                $normalized['idempotency_key'] = $trimmed === '' ? null : $trimmed;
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
            'dataset' => ['required', 'string', 'in:campaigns,ad_groups,items,keywords,negative_keywords,search_terms,catalog_products,dss_line_items'],
            'format' => ['required', 'string', 'in:csv,xlsx'],
            'filters' => ['sometimes', 'nullable', 'array'],
            'attribution_window' => ['sometimes', 'nullable', 'string', 'in:3d,14d,30d'],
            'display_currency' => ['sometimes', 'nullable', 'string', 'size:3', 'alpha'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:128'],
        ];
    }
}
