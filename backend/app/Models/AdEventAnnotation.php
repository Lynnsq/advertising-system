<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdEventAnnotation extends Model
{
    use BelongsToTenant, HasAdDataScope;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'account_id',
        'entity_type',
        'entity_id',
        'event_date',
        'event_at',
        'event_type',
        'title',
        'detail',
        'actor_name',
        'seed_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'account_id' => 'integer',
            'entity_id' => 'integer',
            'event_date' => 'date',
            'event_at' => 'datetime',
            'detail' => 'array',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'ad_account_id' => 'account_id',
        ];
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
