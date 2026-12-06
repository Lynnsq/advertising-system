<?php

declare(strict_types=1);

namespace App\Http\Resources\Iam;

use App\Models\DataPermissionScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DataPermissionScope
 */
class DataScopeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $subjectName = $this->resource->getAttribute('subject_name');

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'subject_type' => $this->subject_type,
            'subject_id' => (int) $this->subject_id,
            'subject_name' => is_string($subjectName) ? $subjectName : null,
            'scope_mode' => $this->scope_mode,
            'platform_ids' => $this->normalizeIntArray($this->platform_ids),
            'store_ids' => $this->normalizeIntArray($this->store_ids),
            'ad_account_ids' => $this->normalizeIntArray($this->ad_account_ids),
            'sku_list' => $this->normalizeStringArray($this->sku_list),
            'campaign_ids' => $this->normalizeIntArray($this->campaign_ids),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * @return list<int>
     */
    private function normalizeIntArray(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $value): int => (int) $value,
            array_filter($values, static fn (mixed $value): bool => is_numeric($value) && (int) $value > 0),
        ));
    }

    /**
     * @return list<string>
     */
    private function normalizeStringArray(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $value): string => trim((string) $value), $values),
            static fn (string $value): bool => $value !== '',
        ));
    }
}
