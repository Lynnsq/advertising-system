<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Models\Tenant;
use Spatie\Permission\PermissionRegistrar;

class TenantContext
{
    private ?int $tenantId = null;

    private ?Tenant $tenant = null;

    private bool $isPlatformScope = false;

    private bool $enforced = false;

    public function setTenant(Tenant|int $tenant): void
    {
        if ($tenant instanceof Tenant) {
            $this->tenant = $tenant;
            $this->tenantId = (int) $tenant->id;
        } else {
            $this->tenant = null;
            $this->tenantId = $tenant;
        }

        $this->isPlatformScope = false;
        $this->enforced = true;

        $this->setSpatieTeamId($this->tenantId);
    }

    public function enterPlatformScope(): void
    {
        $this->tenantId = null;
        $this->tenant = null;
        $this->isPlatformScope = true;
        $this->enforced = false;

        $this->setSpatieTeamId(null);
    }

    public function enforce(bool $enforced = true): void
    {
        $this->enforced = $enforced;
    }

    public function reset(): void
    {
        $this->tenantId = null;
        $this->tenant = null;
        $this->isPlatformScope = false;
        $this->enforced = false;

        $this->setSpatieTeamId(null);
    }

    public function tenantId(): ?int
    {
        return $this->tenantId;
    }

    public function tenant(): ?Tenant
    {
        if ($this->tenant === null && $this->tenantId !== null) {
            $this->tenant = Tenant::query()->find($this->tenantId);
        }

        return $this->tenant;
    }

    public function hasTenant(): bool
    {
        return $this->tenantId !== null;
    }

    public function isPlatformScope(): bool
    {
        return $this->isPlatformScope;
    }

    public function isEnforced(): bool
    {
        return $this->enforced;
    }

    /**
     * @template TReturn
     *
     * @param  callable(self): TReturn  $callback
     * @return TReturn
     */
    public function runInTenant(int $tenantId, callable $callback): mixed
    {
        $previousTenantId = $this->tenantId;
        $previousTenant = $this->tenant;
        $previousPlatformScope = $this->isPlatformScope;
        $previousEnforced = $this->enforced;
        $previousTeamId = $this->getSpatieTeamId();

        $this->setTenant($tenantId);

        try {
            return $callback($this);
        } finally {
            $this->tenantId = $previousTenantId;
            $this->tenant = $previousTenant;
            $this->isPlatformScope = $previousPlatformScope;
            $this->enforced = $previousEnforced;
            $this->setSpatieTeamId($previousTeamId);
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(self): TReturn  $callback
     * @return TReturn
     */
    public function runWithoutTenantScope(callable $callback): mixed
    {
        $previousTenantId = $this->tenantId;
        $previousTenant = $this->tenant;
        $previousPlatformScope = $this->isPlatformScope;
        $previousEnforced = $this->enforced;
        $previousTeamId = $this->getSpatieTeamId();

        $this->tenantId = null;
        $this->tenant = null;
        $this->isPlatformScope = false;
        $this->enforced = false;
        $this->setSpatieTeamId(null);

        try {
            return $callback($this);
        } finally {
            $this->tenantId = $previousTenantId;
            $this->tenant = $previousTenant;
            $this->isPlatformScope = $previousPlatformScope;
            $this->enforced = $previousEnforced;
            $this->setSpatieTeamId($previousTeamId);
        }
    }

    private function setSpatieTeamId(?int $teamId): void
    {
        if (app()->bound(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($teamId);
        }
    }

    private function getSpatieTeamId(): int|string|null
    {
        if (app()->bound(PermissionRegistrar::class)) {
            return app(PermissionRegistrar::class)->getPermissionsTeamId();
        }

        return null;
    }
}
