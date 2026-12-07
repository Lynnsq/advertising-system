<?php

declare(strict_types=1);

namespace App\Http\Resources\Reconciliation;

use App\Models\ReconciliationLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReconciliationLog
 */
class ReconciliationLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->relationLoaded('adAccount') ? $this->adAccount : null;

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'ad_account_id' => (int) $this->ad_account_id,
            'ad_account_name' => $account?->name,
            'ad_account_external_id' => $account?->external_id,
            'sync_mode' => $this->sync_mode,
            'external_changes_count' => (int) $this->external_changes_count,
            'overwritten_count' => (int) $this->overwritten_count,
            'conflicts' => is_array($this->conflicts) ? array_values($this->conflicts) : [],
            'status' => $this->status,
            'error_message' => $this->error_message,
            'started_at' => $this->started_at?->utc()->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->utc()->toIso8601ZuluString(),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
