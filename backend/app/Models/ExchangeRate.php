<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOptionalTenant;
use Illuminate\Database\Eloquent\Model;

class ExchangeRate extends Model
{
    use BelongsToOptionalTenant;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'from_currency',
        'to_currency',
        'rate',
        'effective_date',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'rate' => 'decimal:4',
            'effective_date' => 'date:Y-m-d',
        ];
    }
}
