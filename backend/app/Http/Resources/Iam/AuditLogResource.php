<?php

declare(strict_types=1);

namespace App\Http\Resources\Iam;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'tenant_id' => $this->tenant_id !== null ? (int) $this->tenant_id : null,
            'actor_type' => $this->actor_type,
            'user_id' => $this->user_id !== null ? (int) $this->user_id : null,
            'actor_name' => $this->actor_name,
            'module' => $this->module,
            'action' => $this->action,
            'auditable_type' => $this->auditable_type,
            'auditable_id' => $this->auditable_id !== null ? (int) $this->auditable_id : null,
            'before_snapshot' => $this->before_snapshot,
            'after_snapshot' => $this->after_snapshot,
            'diff' => $this->diff,
            'execution_status' => $this->execution_status,
            'api_latency_ms' => $this->api_latency_ms !== null ? (int) $this->api_latency_ms : null,
            'error_message' => $this->error_message,
            'ip_address' => $this->ip_address,
            'trace_id' => $this->trace_id,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
