<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class AuditLogScope implements Scope
{
    /**
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);

        if ($context->hasTenant()) {
            $builder->where($model->qualifyColumn('tenant_id'), $context->tenantId());

            return;
        }

        if ($context->isPlatformScope()) {
            return;
        }

        if ($context->isEnforced()) {
            $builder->whereRaw('1 = 0');
        }
    }
}
