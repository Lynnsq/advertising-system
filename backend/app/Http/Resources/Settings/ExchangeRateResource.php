<?php

declare(strict_types=1);

namespace App\Http\Resources\Settings;

use App\Models\ExchangeRate;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ExchangeRate
 */
class ExchangeRateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $effectiveDate = $this->effective_date instanceof CarbonInterface
            ? $this->effective_date->format('Y-m-d')
            : (string) $this->effective_date;

        return [
            'id' => (int) $this->id,
            'tenant_id' => $this->tenant_id !== null ? (int) $this->tenant_id : null,
            'from_currency' => $this->from_currency,
            'to_currency' => $this->to_currency,
            'rate' => bcadd((string) $this->rate, '0', 4),
            'effective_date' => $effectiveDate,
            'is_global' => $this->tenant_id === null,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
