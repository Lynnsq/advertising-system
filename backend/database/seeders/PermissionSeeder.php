<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $dashboard = $this->upsertPermission('dashboard.view', [
            'type' => 'menu',
            'parent_id' => null,
            'route_path' => '/dashboard',
            'component' => 'dashboard/DashboardView',
            'icon' => 'DashboardOutlined',
            'sort_order' => 10,
            'i18n_key' => 'menu.dashboard',
        ]);

        // Analytics group
        $analytics = $this->upsertPermission('analytics', [
            'type' => 'menu',
            'parent_id' => null,
            'route_path' => '/analytics',
            'component' => null,
            'icon' => 'BarChartOutlined',
            'sort_order' => 12,
            'i18n_key' => 'menu.analytics',
        ]);

        $this->upsertPermission('analytics.drilldown.view', [
            'type' => 'menu',
            'parent_id' => $analytics->id,
            'route_path' => '/analytics/drilldown',
            'component' => 'analytics/DrilldownView',
            'icon' => 'ApartmentOutlined',
            'sort_order' => 121,
            'i18n_key' => 'menu.analyticsDrilldown',
        ]);

        $this->upsertPermission('analytics.placements.view', [
            'type' => 'menu',
            'parent_id' => $analytics->id,
            'route_path' => '/analytics/placements',
            'component' => 'analytics/PlacementsView',
            'icon' => 'TableOutlined',
            'sort_order' => 122,
            'i18n_key' => 'menu.analyticsPlacements',
        ]);

        $this->upsertPermission('analytics.quadrant.view', [
            'type' => 'menu',
            'parent_id' => $analytics->id,
            'route_path' => '/analytics/quadrant',
            'component' => 'analytics/QuadrantView',
            'icon' => 'DotChartOutlined',
            'sort_order' => 123,
            'i18n_key' => 'menu.analyticsQuadrant',
        ]);

        $this->upsertPermission('analytics.funnel.view', [
            'type' => 'menu',
            'parent_id' => $analytics->id,
            'route_path' => '/analytics/funnel',
            'component' => 'analytics/FunnelView',
            'icon' => 'FunnelPlotOutlined',
            'sort_order' => 124,
            'i18n_key' => 'menu.analyticsFunnel',
        ]);

        // Ads Operations group
        $ads = $this->upsertPermission('ads', [
            'type' => 'menu',
            'parent_id' => null,
            'route_path' => '/ads',
            'component' => null,
            'icon' => 'ThunderboltOutlined',
            'sort_order' => 15,
            'i18n_key' => 'menu.ads',
        ]);

        $campaignsView = $this->upsertPermission('ads.campaigns.view', [
            'type' => 'menu',
            'parent_id' => $ads->id,
            'route_path' => '/ads/campaigns',
            'component' => 'ads/CampaignsView',
            'icon' => 'RocketOutlined',
            'sort_order' => 16,
            'i18n_key' => 'menu.adCampaigns',
        ]);
        $this->upsertPermission('ads.campaigns.manage', [
            'type' => 'button',
            'parent_id' => $campaignsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 161,
            'i18n_key' => 'ads.campaigns.manage',
        ]);
        $this->upsertPermission('ads.campaigns.batch', [
            'type' => 'button',
            'parent_id' => $campaignsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 162,
            'i18n_key' => 'ads.campaigns.batch',
        ]);

        $adGroupsView = $this->upsertPermission('ads.ad_groups.view', [
            'type' => 'menu',
            'parent_id' => $ads->id,
            'route_path' => '/ads/ad-groups',
            'component' => 'ads/AdGroupsView',
            'icon' => 'GroupOutlined',
            'sort_order' => 17,
            'i18n_key' => 'menu.adGroups',
        ]);
        $this->upsertPermission('ads.ad_groups.manage', [
            'type' => 'button',
            'parent_id' => $adGroupsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 171,
            'i18n_key' => 'ads.adGroups.manage',
        ]);

        $itemsView = $this->upsertPermission('ads.items.view', [
            'type' => 'menu',
            'parent_id' => $ads->id,
            'route_path' => '/ads/items',
            'component' => 'ads/ItemsView',
            'icon' => 'ShoppingOutlined',
            'sort_order' => 18,
            'i18n_key' => 'menu.adItems',
        ]);
        $this->upsertPermission('ads.items.manage', [
            'type' => 'button',
            'parent_id' => $itemsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 181,
            'i18n_key' => 'ads.items.manage',
        ]);

        $keywordsView = $this->upsertPermission('ads.keywords.view', [
            'type' => 'menu',
            'parent_id' => $ads->id,
            'route_path' => '/ads/keywords',
            'component' => 'ads/KeywordsView',
            'icon' => 'TagsOutlined',
            'sort_order' => 19,
            'i18n_key' => 'menu.adKeywords',
        ]);
        $this->upsertPermission('ads.keywords.manage', [
            'type' => 'button',
            'parent_id' => $keywordsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 191,
            'i18n_key' => 'ads.keywords.manage',
        ]);

        $negativeKeywordsView = $this->upsertPermission('ads.negative_keywords.view', [
            'type' => 'menu',
            'parent_id' => $ads->id,
            'route_path' => '/ads/negative-keywords',
            'component' => 'ads/NegativeKeywordsView',
            'icon' => 'StopOutlined',
            'sort_order' => 192,
            'i18n_key' => 'menu.adNegativeKeywords',
        ]);
        $this->upsertPermission('ads.negative_keywords.manage', [
            'type' => 'button',
            'parent_id' => $negativeKeywordsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 193,
            'i18n_key' => 'ads.negativeKeywords.manage',
        ]);

        $searchTermsView = $this->upsertPermission('ads.search_terms.view', [
            'type' => 'menu',
            'parent_id' => $ads->id,
            'route_path' => '/ads/search-terms',
            'component' => 'ads/SearchTermsView',
            'icon' => 'FileSearchOutlined',
            'sort_order' => 194,
            'i18n_key' => 'menu.searchTerms',
        ]);
        $this->upsertPermission('ads.search_terms.manage', [
            'type' => 'button',
            'parent_id' => $searchTermsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 195,
            'i18n_key' => 'ads.searchTerms.manage',
        ]);

        $catalogView = $this->upsertPermission('catalog.products.view', [
            'type' => 'menu',
            'parent_id' => $ads->id,
            'route_path' => '/ads/catalog',
            'component' => 'ads/CatalogProductsView',
            'icon' => 'BarcodeOutlined',
            'sort_order' => 196,
            'i18n_key' => 'menu.catalogProducts',
        ]);
        $this->upsertPermission('catalog.products.manage', [
            'type' => 'button',
            'parent_id' => $catalogView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 197,
            'i18n_key' => 'catalog.products.manage',
        ]);

        $creativesView = $this->upsertPermission('ads.creatives.view', [
            'type' => 'menu',
            'parent_id' => $ads->id,
            'route_path' => '/ads/creatives',
            'component' => 'ads/CreativesView',
            'icon' => 'PictureOutlined',
            'sort_order' => 198,
            'i18n_key' => 'menu.adCreatives',
        ]);
        $this->upsertPermission('ads.creatives.manage', [
            'type' => 'button',
            'parent_id' => $creativesView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 199,
            'i18n_key' => 'ads.creatives.manage',
        ]);

        $dssView = $this->upsertPermission('ads.dss.view', [
            'type' => 'menu',
            'parent_id' => $ads->id,
            'route_path' => '/ads/dss',
            'component' => 'ads/DssView',
            'icon' => 'FundProjectionScreenOutlined',
            'sort_order' => 200,
            'i18n_key' => 'menu.adDss',
        ]);
        $this->upsertPermission('ads.dss.manage', [
            'type' => 'button',
            'parent_id' => $dssView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 201,
            'i18n_key' => 'ads.dss.manage',
        ]);

        // Automation & Alerts group
        $automation = $this->upsertPermission('automation', [
            'type' => 'menu',
            'parent_id' => null,
            'route_path' => '/automation',
            'component' => null,
            'icon' => 'RobotOutlined',
            'sort_order' => 18,
            'i18n_key' => 'menu.automation',
        ]);

        $rulesView = $this->upsertPermission('automation.rules.view', [
            'type' => 'menu',
            'parent_id' => $automation->id,
            'route_path' => '/automation/rules',
            'component' => 'automation/RulesView',
            'icon' => 'SlidersOutlined',
            'sort_order' => 181,
            'i18n_key' => 'menu.automationRules',
        ]);
        $this->upsertPermission('automation.rules.manage', [
            'type' => 'button',
            'parent_id' => $rulesView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 182,
            'i18n_key' => 'automation.rules.manage',
        ]);

        $daypartingView = $this->upsertPermission('automation.dayparting.view', [
            'type' => 'menu',
            'parent_id' => $automation->id,
            'route_path' => '/automation/dayparting',
            'component' => 'automation/DaypartingView',
            'icon' => 'ClockCircleOutlined',
            'sort_order' => 183,
            'i18n_key' => 'menu.automationDayparting',
        ]);
        $this->upsertPermission('automation.dayparting.manage', [
            'type' => 'button',
            'parent_id' => $daypartingView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 184,
            'i18n_key' => 'automation.dayparting.manage',
        ]);

        $alertsView = $this->upsertPermission('alerts.rules.view', [
            'type' => 'menu',
            'parent_id' => $automation->id,
            'route_path' => '/automation/alerts',
            'component' => 'automation/AlertsView',
            'icon' => 'AlertOutlined',
            'sort_order' => 185,
            'i18n_key' => 'menu.automationAlerts',
        ]);
        $this->upsertPermission('alerts.rules.manage', [
            'type' => 'button',
            'parent_id' => $alertsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 186,
            'i18n_key' => 'alerts.rules.manage',
        ]);
        $this->upsertPermission('alerts.logs.view', [
            'type' => 'button',
            'parent_id' => $alertsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 187,
            'i18n_key' => 'alerts.logs.view',
        ]);

        // Approvals & Reconciliation group
        $approvals = $this->upsertPermission('approvals', [
            'type' => 'menu',
            'parent_id' => null,
            'route_path' => '/approvals',
            'component' => null,
            'icon' => 'CheckSquareOutlined',
            'sort_order' => 19,
            'i18n_key' => 'menu.approvals',
        ]);

        $approvalsView = $this->upsertPermission('approvals.view', [
            'type' => 'menu',
            'parent_id' => $approvals->id,
            'route_path' => '/approvals/requests',
            'component' => 'approvals/ApprovalsView',
            'icon' => 'AuditOutlined',
            'sort_order' => 191,
            'i18n_key' => 'menu.approvalCenter',
        ]);
        $this->upsertPermission('approvals.manage', [
            'type' => 'button',
            'parent_id' => $approvalsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 192,
            'i18n_key' => 'approvals.manage',
        ]);

        $reconciliationView = $this->upsertPermission('reconciliation.view', [
            'type' => 'menu',
            'parent_id' => $approvals->id,
            'route_path' => '/approvals/reconciliation',
            'component' => 'approvals/ReconciliationView',
            'icon' => 'SyncOutlined',
            'sort_order' => 193,
            'i18n_key' => 'menu.reconciliationCenter',
        ]);
        $this->upsertPermission('reconciliation.run', [
            'type' => 'button',
            'parent_id' => $reconciliationView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 194,
            'i18n_key' => 'reconciliation.run',
        ]);

        // IAM group
        $iam = $this->upsertPermission('iam', [
            'type' => 'menu',
            'parent_id' => null,
            'route_path' => '/iam',
            'component' => null,
            'icon' => 'SafetyCertificateOutlined',
            'sort_order' => 20,
            'i18n_key' => 'menu.iam',
        ]);

        $departmentsView = $this->upsertPermission('iam.departments.view', [
            'type' => 'menu',
            'parent_id' => $iam->id,
            'route_path' => '/iam/departments',
            'component' => 'iam/DepartmentsView',
            'icon' => 'ApartmentOutlined',
            'sort_order' => 21,
            'i18n_key' => 'menu.iamDepartments',
        ]);
        $this->upsertPermission('iam.departments.manage', [
            'type' => 'button',
            'parent_id' => $departmentsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 22,
            'i18n_key' => 'iam.departments.manage',
        ]);

        $usersView = $this->upsertPermission('iam.users.view', [
            'type' => 'menu',
            'parent_id' => $iam->id,
            'route_path' => '/iam/users',
            'component' => 'iam/UsersView',
            'icon' => 'TeamOutlined',
            'sort_order' => 23,
            'i18n_key' => 'menu.iamUsers',
        ]);
        $this->upsertPermission('iam.users.manage', [
            'type' => 'button',
            'parent_id' => $usersView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 24,
            'i18n_key' => 'iam.users.manage',
        ]);

        $rolesView = $this->upsertPermission('iam.roles.view', [
            'type' => 'menu',
            'parent_id' => $iam->id,
            'route_path' => '/iam/roles',
            'component' => 'iam/RolesView',
            'icon' => 'KeyOutlined',
            'sort_order' => 25,
            'i18n_key' => 'menu.iamRoles',
        ]);
        $this->upsertPermission('iam.roles.manage', [
            'type' => 'button',
            'parent_id' => $rolesView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 26,
            'i18n_key' => 'iam.roles.manage',
        ]);

        $dataScopesView = $this->upsertPermission('iam.data_scopes.view', [
            'type' => 'menu',
            'parent_id' => $iam->id,
            'route_path' => '/iam/data-scopes',
            'component' => 'iam/DataScopesView',
            'icon' => 'FilterOutlined',
            'sort_order' => 27,
            'i18n_key' => 'menu.iamDataScopes',
        ]);
        $this->upsertPermission('iam.data_scopes.manage', [
            'type' => 'button',
            'parent_id' => $dataScopesView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 28,
            'i18n_key' => 'iam.dataScopes.manage',
        ]);

        $this->upsertPermission('audit.logs.view', [
            'type' => 'menu',
            'parent_id' => $iam->id,
            'route_path' => '/iam/audit-logs',
            'component' => 'iam/AuditLogsView',
            'icon' => 'AuditOutlined',
            'sort_order' => 29,
            'i18n_key' => 'menu.auditLogs',
        ]);

        // Async tasks & exports
        $tasksView = $this->upsertPermission('tasks.view', [
            'type' => 'menu',
            'parent_id' => null,
            'route_path' => '/tasks',
            'component' => 'tasks/AsyncTasksView',
            'icon' => 'CloudDownloadOutlined',
            'sort_order' => 25,
            'i18n_key' => 'menu.asyncTasks',
        ]);
        $this->upsertPermission('exports.create', [
            'type' => 'button',
            'parent_id' => $tasksView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 251,
            'i18n_key' => 'exports.create',
        ]);

        // Settings group
        $settings = $this->upsertPermission('settings', [
            'type' => 'menu',
            'parent_id' => null,
            'route_path' => '/settings',
            'component' => null,
            'icon' => 'SettingOutlined',
            'sort_order' => 30,
            'i18n_key' => 'menu.settings',
        ]);

        $tenantsView = $this->upsertPermission('platform.tenants.view', [
            'type' => 'menu',
            'parent_id' => $settings->id,
            'route_path' => '/settings/tenants',
            'component' => 'settings/TenantsView',
            'icon' => 'ClusterOutlined',
            'sort_order' => 31,
            'i18n_key' => 'menu.tenants',
        ]);
        $this->upsertPermission('platform.tenants.manage', [
            'type' => 'button',
            'parent_id' => $tenantsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 32,
            'i18n_key' => 'settings.tenants.manage',
        ]);

        $this->upsertPermission('settings.platforms.view', [
            'type' => 'menu',
            'parent_id' => $settings->id,
            'route_path' => '/settings/platforms',
            'component' => 'settings/PlatformsView',
            'icon' => 'AppstoreOutlined',
            'sort_order' => 33,
            'i18n_key' => 'menu.platforms',
        ]);

        $storesView = $this->upsertPermission('settings.stores.view', [
            'type' => 'menu',
            'parent_id' => $settings->id,
            'route_path' => '/settings/stores',
            'component' => 'settings/StoresView',
            'icon' => 'ShopOutlined',
            'sort_order' => 34,
            'i18n_key' => 'menu.stores',
        ]);
        $this->upsertPermission('settings.stores.manage', [
            'type' => 'button',
            'parent_id' => $storesView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 35,
            'i18n_key' => 'settings.stores.manage',
        ]);

        $credentialsView = $this->upsertPermission('settings.credentials.view', [
            'type' => 'menu',
            'parent_id' => $settings->id,
            'route_path' => '/settings/credentials',
            'component' => 'settings/CredentialsView',
            'icon' => 'LockOutlined',
            'sort_order' => 36,
            'i18n_key' => 'menu.credentials',
        ]);
        $this->upsertPermission('settings.credentials.manage', [
            'type' => 'button',
            'parent_id' => $credentialsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 37,
            'i18n_key' => 'settings.credentials.manage',
        ]);
        $this->upsertPermission('settings.credentials.test', [
            'type' => 'button',
            'parent_id' => $credentialsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 38,
            'i18n_key' => 'settings.credentials.test',
        ]);

        $adAccountsView = $this->upsertPermission('settings.ad_accounts.view', [
            'type' => 'menu',
            'parent_id' => $settings->id,
            'route_path' => '/settings/ad-accounts',
            'component' => 'settings/AdAccountsView',
            'icon' => 'AccountBookOutlined',
            'sort_order' => 39,
            'i18n_key' => 'menu.adAccounts',
        ]);
        $this->upsertPermission('settings.ad_accounts.manage', [
            'type' => 'button',
            'parent_id' => $adAccountsView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 40,
            'i18n_key' => 'settings.adAccounts.manage',
        ]);

        $exchangeRatesView = $this->upsertPermission('settings.exchange_rates.view', [
            'type' => 'menu',
            'parent_id' => $settings->id,
            'route_path' => '/settings/exchange-rates',
            'component' => 'settings/ExchangeRatesView',
            'icon' => 'DollarOutlined',
            'sort_order' => 41,
            'i18n_key' => 'menu.exchangeRates',
        ]);
        $this->upsertPermission('settings.exchange_rates.manage', [
            'type' => 'button',
            'parent_id' => $exchangeRatesView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 42,
            'i18n_key' => 'settings.exchangeRates.manage',
        ]);

        $tenantView = $this->upsertPermission('settings.tenant.view', [
            'type' => 'menu',
            'parent_id' => $settings->id,
            'route_path' => '/settings/tenant',
            'component' => 'settings/TenantSettingsView',
            'icon' => 'ControlOutlined',
            'sort_order' => 43,
            'i18n_key' => 'menu.tenantSettings',
        ]);
        $this->upsertPermission('settings.tenant.manage', [
            'type' => 'button',
            'parent_id' => $tenantView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 44,
            'i18n_key' => 'settings.tenant.manage',
        ]);

        $dictionariesView = $this->upsertPermission('settings.dictionaries.view', [
            'type' => 'menu',
            'parent_id' => $settings->id,
            'route_path' => '/settings/dictionaries',
            'component' => 'settings/DictionariesView',
            'icon' => 'BookOutlined',
            'sort_order' => 45,
            'i18n_key' => 'menu.dictionaries',
        ]);
        $this->upsertPermission('settings.dictionaries.manage', [
            'type' => 'button',
            'parent_id' => $dictionariesView->id,
            'route_path' => null,
            'component' => null,
            'icon' => null,
            'sort_order' => 46,
            'i18n_key' => 'settings.dictionaries.manage',
        ]);

        // System health
        $this->upsertPermission('system.health.view', [
            'type' => 'menu',
            'parent_id' => null,
            'route_path' => '/health',
            'component' => 'HealthView',
            'icon' => 'HeartOutlined',
            'sort_order' => 90,
            'i18n_key' => 'menu.health',
        ]);

        unset($dashboard);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertPermission(string $name, array $attributes): Permission
    {
        /** @var Permission $permission */
        $permission = Permission::query()->updateOrCreate(
            [
                'name' => $name,
                'guard_name' => 'web',
            ],
            $attributes,
        );

        return $permission;
    }
}
