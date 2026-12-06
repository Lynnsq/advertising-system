<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToOptionalTenant
{
    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForTenant(Builder $query, ?int $tenantId): Builder
    {
        if ($tenantId === null) {
            return $query->whereNull($this->qualifyColumn('tenant_id'));
        }

        return $query->where(function (Builder $sub) use ($tenantId): void {
            $sub->whereNull($this->qualifyColumn('tenant_id'))
                ->orWhere($this->qualifyColumn('tenant_id'), $tenantId);
        });
    }
}
