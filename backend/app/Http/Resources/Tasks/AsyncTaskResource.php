<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Models\AsyncTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AsyncTask
 */
class AsyncTaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'user_id' => (int) $this->user_id,
            'user_name' => $this->relationLoaded('user') ? $this->user?->name : null,
            'task_type' => $this->task_type,
            'format' => $this->format,
            'status' => $this->status,
            'progress' => (int) $this->progress,
            'total_rows' => (int) $this->total_rows,
            'processed_rows' => (int) $this->processed_rows,
            'file_name' => $this->file_name,
            'file_size' => $this->file_size !== null ? (int) $this->file_size : null,
            'result_summary' => $this->result_summary,
            'error_message' => $this->error_message,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'started_at' => $this->started_at?->utc()->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->utc()->toIso8601ZuluString(),
            'expires_at' => $this->expires_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
