<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAdDataScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReconciliationLog extends Model
{
    use BelongsToTenant, HasAdDataScope;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'ad_account_id',
        'sync_mode',
        'external_changes_count',
        'overwritten_count',
        'conflicts',
        'status',
        'error_message',
        'started_at',
        'finished_at',
        'seed_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'ad_account_id' => 'integer',
            'external_changes_count' => 'integer',
            'overwritten_count' => 'integer',
            'conflicts' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function adDataScopeColumns(): array
    {
        return [
            'ad_account_id' => 'ad_account_id',
        ];
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function adAccount(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'ad_account_id');
    }
}
