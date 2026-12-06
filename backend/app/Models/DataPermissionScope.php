<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class DataPermissionScope extends Model
{
    use BelongsToTenant;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'subject_type',
        'subject_id',
        'scope_mode',
        'platform_ids',
        'store_ids',
        'ad_account_ids',
        'sku_list',
        'campaign_ids',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'subject_id' => 'integer',
            'platform_ids' => 'array',
            'store_ids' => 'array',
            'ad_account_ids' => 'array',
            'sku_list' => 'array',
            'campaign_ids' => 'array',
        ];
    }
}
