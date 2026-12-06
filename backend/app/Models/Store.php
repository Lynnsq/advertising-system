<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Store extends Model
{
    use BelongsToTenant, HasAdDataScope, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'platform_id',
        'code',
        'name',
        'marketplace',
        'seller_type',
        'seller_id',
        'currency',
        'timezone',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'platform_id' => 'integer',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'platform_id' => 'platform_id',
            'store_id' => 'id',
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
     * @return HasMany<AdAccount, $this>
     */
    public function adAccounts(): HasMany
    {
        return $this->hasMany(AdAccount::class, 'store_id');
    }
}
