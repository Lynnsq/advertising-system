<?php

declare(strict_types=1);

namespace App\Http\Resources\Automation;

use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AutomationRuleRun
 */
class AutomationRuleRunResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rule = $this->relationLoaded('rule') ? $this->rule : null;
        $triggeredBy = $this->relationLoaded('triggeredBy') ? $this->triggeredBy : null;
        $decidedBy = $this->relationLoaded('decidedBy') ? $this->decidedBy : null;

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'rule_id' => (int) $this->rule_id,
            'rule_name' => $rule instanceof AutomationRule ? $rule->name : null,
            'entity_type' => $rule instanceof AutomationRule ? $rule->entity_type : null,
            'rule' => $rule instanceof AutomationRule ? [
                'id' => (int) $rule->id,
                'name' => $rule->name,
                'entity_type' => $rule->entity_type,
                'execution_mode' => $rule->execution_mode,
            ] : null,
            'triggered_by_user_id' => $this->triggered_by_user_id !== null ? (int) $this->triggered_by_user_id : null,
            'triggered_by_name' => $triggeredBy?->name,
            'run_mode' => $this->run_mode,
            'matched_count' => (int) $this->matched_count,
            'executed_count' => (int) $this->executed_count,
            'skipped_count' => (int) $this->skipped_count,
            'failed_count' => (int) $this->failed_count,
            'preview_items' => is_array($this->preview_items) ? array_values($this->preview_items) : null,
            'status' => $this->status,
            'decided_by_user_id' => $this->decided_by_user_id !== null ? (int) $this->decided_by_user_id : null,
            'decided_by_name' => $decidedBy?->name,
            'decision_note' => $this->decision_note,
            'decided_at' => $this->decided_at?->utc()->toIso8601ZuluString(),
            'error_message' => $this->error_message,
            'started_at' => $this->started_at?->utc()->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->utc()->toIso8601ZuluString(),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
