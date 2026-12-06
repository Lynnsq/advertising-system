<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Scopes\AuditLogScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    public $timestamps = false;

    public const ?string UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'actor_type',
        'user_id',
        'actor_name',
        'module',
        'action',
        'auditable_type',
        'auditable_id',
        'before_snapshot',
        'after_snapshot',
        'diff',
        'execution_status',
        'api_latency_ms',
        'error_message',
        'ip_address',
        'trace_id',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new AuditLogScope);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'user_id' => 'integer',
            'auditable_id' => 'integer',
            'before_snapshot' => 'array',
            'after_snapshot' => 'array',
            'diff' => 'array',
            'api_latency_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
