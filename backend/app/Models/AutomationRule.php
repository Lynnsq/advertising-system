<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AutomationRule extends Model
{
    use BelongsToTenant, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'name',
        'description',
        'entity_type',
        'scope_filter',
        'conditions',
        'actions',
        'execution_mode',
        'schedule_cron',
        'cooldown_hours',
        'is_enabled',
        'last_run_at',
        'seed_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'scope_filter' => 'array',
            'conditions' => 'array',
            'actions' => 'array',
            'cooldown_hours' => 'integer',
            'is_enabled' => 'boolean',
            'last_run_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<AutomationRuleRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRuleRun::class, 'rule_id');
    }
}
