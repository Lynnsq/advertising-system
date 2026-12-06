<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCatalogGuardRequest extends FormRequest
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
            'auto_pause_on_stockout' => ['sometimes', 'boolean'],
            'stock_status' => ['sometimes', 'string', 'in:in_stock,low_stock,out_of_stock'],
            'has_buy_box' => ['sometimes', 'boolean'],
            'inventory_qty' => ['sometimes', 'integer', 'min:0'],
            'run_guard_now' => ['sometimes', 'boolean'],
        ];
    }
}
