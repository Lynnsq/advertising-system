<?php

declare(strict_types=1);

namespace App\Http\Resources\Approvals;

use App\Models\ApprovalRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ApprovalRequest
 */
class ApprovalRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $requester = $this->relationLoaded('requester') ? $this->requester : null;
        $approver = $this->relationLoaded('approver') ? $this->approver : null;

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'requester_id' => $this->requester_id !== null ? (int) $this->requester_id : null,
            'requester_name' => $requester?->name,
            'requester_email' => $requester?->email,
            'approver_id' => $this->approver_id !== null ? (int) $this->approver_id : null,
            'approver_name' => $approver?->name,
            'approver_email' => $approver?->email,
            'trigger_type' => $this->trigger_type,
            'action_type' => $this->action_type,
            'target_summary' => $this->target_summary,
            'payload' => is_array($this->payload) ? $this->payload : [],
            'risk_reason' => $this->risk_reason,
            'status' => $this->status,
            'decision_note' => $this->decision_note,
            'decided_at' => $this->decided_at?->utc()->toIso8601ZuluString(),
            'executed_at' => $this->executed_at?->utc()->toIso8601ZuluString(),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
