<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOptionalTenant;
use Illuminate\Database\Eloquent\Model;

class SystemDictionary extends Model
{
    use BelongsToOptionalTenant;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'group_code',
        'item_key',
        'label_zh',
        'label_en',
        'sort_order',
        'is_active',
        'extra',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'extra' => 'array',
        ];
    }
}
