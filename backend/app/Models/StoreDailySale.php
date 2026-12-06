<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreDailySale extends Model
{
    use BelongsToTenant, HasAdDataScope;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'store_id',
        'metric_date',
        'currency',
        'total_sales',
        'total_orders',
        'organic_sales',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'store_id' => 'integer',
            'metric_date' => 'date',
            'total_sales' => 'decimal:2',
            'total_orders' => 'integer',
            'organic_sales' => 'decimal:2',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'store_id' => 'store_id',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }
}
