<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AdAccount extends Model
{
    use BelongsToTenant, HasAdDataScope, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'platform_id',
        'store_id',
        'credential_id',
        'external_id',
        'name',
        'account_type',
        'brand',
        'product_line',
        'owner_user_id',
        'marketplace',
        'currency',
        'timezone',
        'status',
        'sync_status',
        'last_synced_at',
        'extra_attributes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'platform_id' => 'integer',
            'store_id' => 'integer',
            'credential_id' => 'integer',
            'owner_user_id' => 'integer',
            'last_synced_at' => 'datetime',
            'extra_attributes' => 'array',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'platform_id' => 'platform_id',
            'store_id' => 'store_id',
            'ad_account_id' => 'id',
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
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /**
     * @return BelongsTo<PlatformCredential, $this>
     */
    public function credential(): BelongsTo
    {
        return $this->belongsTo(PlatformCredential::class, 'credential_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }
}
