<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdDailyMetric extends Model
{
    use BelongsToTenant, HasAdDataScope;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'platform_id',
        'account_id',
        'metric_date',
        'entity_type',
        'entity_id',
        'currency',
        'impressions',
        'clicks',
        'spend',
        'advertised_sales_3d',
        'other_sales_3d',
        'sales_3d',
        'orders_3d',
        'units_3d',
        'advertised_sales_14d',
        'other_sales_14d',
        'sales_14d',
        'orders_14d',
        'units_14d',
        'advertised_sales_30d',
        'other_sales_30d',
        'sales_30d',
        'orders_30d',
        'units_30d',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'platform_id' => 'integer',
            'account_id' => 'integer',
            'metric_date' => 'date',
            'entity_id' => 'integer',
            'impressions' => 'integer',
            'clicks' => 'integer',
            'spend' => 'decimal:2',
            'advertised_sales_3d' => 'decimal:2',
            'other_sales_3d' => 'decimal:2',
            'sales_3d' => 'decimal:2',
            'orders_3d' => 'integer',
            'units_3d' => 'integer',
            'advertised_sales_14d' => 'decimal:2',
            'other_sales_14d' => 'decimal:2',
            'sales_14d' => 'decimal:2',
            'orders_14d' => 'integer',
            'units_14d' => 'integer',
            'advertised_sales_30d' => 'decimal:2',
            'other_sales_30d' => 'decimal:2',
            'sales_30d' => 'decimal:2',
            'orders_30d' => 'integer',
            'units_30d' => 'integer',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'platform_id' => 'platform_id',
            'ad_account_id' => 'account_id',
        ];
    }

    /**
     * @return BelongsTo<AdPlatform, $this>
     */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(AdPlatform::class, 'platform_id');
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'account_id');
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function adAccount(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'account_id');
    }
}
