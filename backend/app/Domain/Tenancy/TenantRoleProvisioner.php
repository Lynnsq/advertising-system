<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Models\DataPermissionScope;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use Spatie\Permission\PermissionRegistrar;

class TenantRoleProvisioner
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @return array{tenant_admin: Role, ad_operator: Role, analyst: Role}
     */
    public function provisionDefaults(Tenant $tenant): array
    {
        return $this->tenantContext->runInTenant((int) $tenant->id, function () use ($tenant): array {
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $allTenantPermissionNames = Permission::query()
                ->whereNotIn('name', ['platform.tenants.view', 'platform.tenants.manage'])
                ->pluck('name')
                ->all();

            $operatorPermissionNames = Permission::query()
                ->whereIn('name', [
                    'dashboard.view',
                    'analytics',
                    'analytics.drilldown.view',
                    'analytics.placements.view',
                    'analytics.quadrant.view',
                    'analytics.funnel.view',
                    'ads',
                    'ads.campaigns.view',
                    'ads.campaigns.manage',
                    'ads.campaigns.batch',
                    'ads.ad_groups.view',
                    'ads.ad_groups.manage',
                    'ads.items.view',
                    'ads.items.manage',
                    'ads.keywords.view',
                    'ads.keywords.manage',
                    'ads.negative_keywords.view',
                    'ads.negative_keywords.manage',
                    'ads.search_terms.view',
                    'ads.search_terms.manage',
                    'catalog.products.view',
                    'catalog.products.manage',
                    'ads.creatives.view',
                    'ads.creatives.manage',
                    'ads.dss.view',
                    'ads.dss.manage',
                    'automation',
                    'automation.rules.view',
                    'automation.rules.manage',
                    'automation.dayparting.view',
                    'automation.dayparting.manage',
                    'alerts.rules.view',
                    'alerts.rules.manage',
                    'alerts.logs.view',
                    'approvals',
                    'approvals.view',
                    'reconciliation.view',
                    'reconciliation.run',
                    'tasks.view',
                    'exports.create',
                    'settings',
                    'settings.platforms.view',
                    'settings.stores.view',
                    'settings.ad_accounts.view',
                    'settings.exchange_rates.view',
                    'settings.dictionaries.view',
                    'system.health.view',
                ])
                ->pluck('name')
                ->all();

            $analystPermissionNames = Permission::query()
                ->whereIn('name', [
                    'dashboard.view',
                    'analytics',
                    'analytics.drilldown.view',
                    'analytics.placements.view',
                    'analytics.quadrant.view',
                    'analytics.funnel.view',
                    'ads',
                    'ads.campaigns.view',
                    'ads.ad_groups.view',
                    'ads.items.view',
                    'ads.keywords.view',
                    'ads.negative_keywords.view',
                    'ads.search_terms.view',
                    'catalog.products.view',
                    'ads.creatives.view',
                    'ads.dss.view',
                    'automation',
                    'automation.rules.view',
                    'automation.dayparting.view',
                    'alerts.rules.view',
                    'alerts.logs.view',
                    'approvals',
                    'approvals.view',
                    'reconciliation.view',
                    'tasks.view',
                    'exports.create',
                    'iam',
                    'audit.logs.view',
                    'settings',
                    'settings.platforms.view',
                    'settings.stores.view',
                    'settings.ad_accounts.view',
                    'settings.exchange_rates.view',
                    'settings.dictionaries.view',
                    'system.health.view',
                ])
                ->pluck('name')
                ->all();

            $tenantAdmin = $this->upsertRole(
                tenantId: (int) $tenant->id,
                name: 'tenant_admin',
                displayName: 'Tenant Administrator',
                description: 'Full administrative access within the tenant',
                permissionNames: $allTenantPermissionNames,
            );

            $adOperator = $this->upsertRole(
                tenantId: (int) $tenant->id,
                name: 'ad_operator',
                displayName: 'Ad Operator',
                description: 'Advertising operations role with assigned data scope',
                permissionNames: $operatorPermissionNames,
            );

            $analyst = $this->upsertRole(
                tenantId: (int) $tenant->id,
                name: 'analyst',
                displayName: 'Data Analyst',
                description: 'Read-only analytics and audit log viewer',
                permissionNames: $analystPermissionNames,
            );

            DataPermissionScope::withoutGlobalScope(TenantScope::class)->updateOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'subject_type' => 'role',
                    'subject_id' => $tenantAdmin->id,
                ],
                [
                    'scope_mode' => 'all',
                    'platform_ids' => null,
                    'store_ids' => null,
                    'ad_account_ids' => null,
                    'sku_list' => null,
                    'campaign_ids' => null,
                ],
            );

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return [
                'tenant_admin' => $tenantAdmin,
                'ad_operator' => $adOperator,
                'analyst' => $analyst,
            ];
        });
    }

    /**
     * @param  list<string>  $permissionNames
     */
    private function upsertRole(
        int $tenantId,
        string $name,
        string $displayName,
        string $description,
        array $permissionNames,
    ): Role {
        /** @var Role $role */
        $role = Role::query()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'name' => $name,
                'guard_name' => 'web',
            ],
            [
                'display_name' => $displayName,
                'description' => $description,
                'is_system' => true,
            ],
        );

        $role->syncPermissions($permissionNames);

        return $role;
    }
}
