<?php

declare(strict_types=1);

namespace App\Http\Resources\Automation;

use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AutomationRule
 */
class AutomationRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $latestRun = $this->resource->getAttribute('computed_latest_run');
        if (! $latestRun instanceof AutomationRuleRun && $this->relationLoaded('runs')) {
            $latestRun = $this->runs->sortByDesc('id')->first();
        }

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'name' => $this->name,
            'description' => $this->description,
            'entity_type' => $this->entity_type,
            'scope_filter' => $this->scope_filter === null ? null : (object) $this->scope_filter,
            'conditions' => is_array($this->conditions) ? $this->conditions : (object) [],
            'actions' => is_array($this->actions) ? array_values($this->actions) : [],
            'execution_mode' => $this->execution_mode,
            'schedule_cron' => $this->schedule_cron,
            'cooldown_hours' => (int) $this->cooldown_hours,
            'is_enabled' => (bool) $this->is_enabled,
            'last_run_at' => $this->last_run_at?->utc()->toIso8601ZuluString(),
            'latest_run' => $latestRun instanceof AutomationRuleRun
                ? (new AutomationRuleRunResource($latestRun))->resolve($request)
                : null,
            'runs_count' => isset($this->runs_count) ? (int) $this->runs_count : null,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
