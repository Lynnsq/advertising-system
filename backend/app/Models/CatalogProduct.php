<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CatalogProduct extends Model
{
    use BelongsToTenant, HasAdDataScope;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'store_id',
        'item_id',
        'sku',
        'title',
        'brand',
        'product_line',
        'category_name',
        'image_url',
        'price',
        'inventory_qty',
        'stock_status',
        'has_buy_box',
        'buy_box_price',
        'organic_rank',
        'category_match',
        'rating',
        'review_count',
        'listing_score',
        'retail_ready',
        'auto_pause_on_stockout',
        'last_checked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'store_id' => 'integer',
            'price' => 'decimal:2',
            'inventory_qty' => 'integer',
            'has_buy_box' => 'boolean',
            'buy_box_price' => 'decimal:2',
            'organic_rank' => 'integer',
            'category_match' => 'boolean',
            'rating' => 'decimal:2',
            'review_count' => 'integer',
            'listing_score' => 'integer',
            'retail_ready' => 'boolean',
            'auto_pause_on_stockout' => 'boolean',
            'last_checked_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'store_id' => 'store_id',
            'sku' => 'sku',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /**
     * @return HasMany<AdItem, $this>
     */
    public function adItems(): HasMany
    {
        return $this->hasMany(AdItem::class, 'catalog_product_id');
    }
}
