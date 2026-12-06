<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomationRuleRun extends Model
{
    use BelongsToTenant;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'rule_id',
        'triggered_by_user_id',
        'run_mode',
        'matched_count',
        'executed_count',
        'skipped_count',
        'failed_count',
        'preview_items',
        'status',
        'decided_by_user_id',
        'decision_note',
        'decided_at',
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
            'rule_id' => 'integer',
            'triggered_by_user_id' => 'integer',
            'matched_count' => 'integer',
            'executed_count' => 'integer',
            'skipped_count' => 'integer',
            'failed_count' => 'integer',
            'preview_items' => 'array',
            'decided_by_user_id' => 'integer',
            'decided_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<AutomationRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'rule_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
