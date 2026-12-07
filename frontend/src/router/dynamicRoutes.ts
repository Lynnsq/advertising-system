import type { Component } from 'vue';
import type { RouteRecordRaw, Router } from 'vue-router';
import type { MenuNode } from '@/types/phase1';

export type RouteComponentLoader = () => Promise<Component>;

export const componentRegistry: Record<string, RouteComponentLoader> = {
  'dashboard/DashboardView': () => import('@/views/dashboard/DashboardView.vue'),
  'analytics/DrilldownView': () => import('@/views/analytics/DrilldownView.vue'),
  'analytics/PlacementsView': () => import('@/views/analytics/PlacementsView.vue'),
  'analytics/QuadrantView': () => import('@/views/analytics/QuadrantView.vue'),
  'analytics/FunnelView': () => import('@/views/analytics/FunnelView.vue'),
  'overview/OverviewView': () => import('@/views/overview/OverviewView.vue'),
  HealthView: () => import('@/views/HealthView.vue'),
  'ads/CampaignsView': () => import('@/views/ads/CampaignsView.vue'),
  'ads/AdGroupsView': () => import('@/views/ads/AdGroupsView.vue'),
  'ads/ItemsView': () => import('@/views/ads/ItemsView.vue'),
  'ads/KeywordsView': () => import('@/views/ads/KeywordsView.vue'),
  'ads/NegativeKeywordsView': () => import('@/views/ads/NegativeKeywordsView.vue'),
  'ads/SearchTermsView': () => import('@/views/ads/SearchTermsView.vue'),
  'ads/CatalogProductsView': () => import('@/views/ads/CatalogProductsView.vue'),
  'ads/CreativesView': () => import('@/views/ads/CreativesView.vue'),
  'ads/DssView': () => import('@/views/ads/DssView.vue'),
  'automation/RulesView': () => import('@/views/automation/RulesView.vue'),
  'automation/DaypartingView': () => import('@/views/automation/DaypartingView.vue'),
  'automation/AlertsView': () => import('@/views/automation/AlertsView.vue'),
  'approvals/ApprovalsView': () => import('@/views/approvals/ApprovalsView.vue'),
  'approvals/ReconciliationView': () => import('@/views/approvals/ReconciliationView.vue'),
  'tasks/AsyncTasksView': () => import('@/views/tasks/AsyncTasksView.vue'),
  'iam/DepartmentsView': () => import('@/views/iam/DepartmentsView.vue'),
  'iam/UsersView': () => import('@/views/iam/UsersView.vue'),
  'iam/RolesView': () => import('@/views/iam/RolesView.vue'),
  'iam/DataScopesView': () => import('@/views/iam/DataScopesView.vue'),
  'iam/AuditLogsView': () => import('@/views/iam/AuditLogsView.vue'),
  'settings/TenantsView': () => import('@/views/settings/TenantsView.vue'),
  'settings/PlatformsView': () => import('@/views/settings/PlatformsView.vue'),
  'settings/StoresView': () => import('@/views/settings/StoresView.vue'),
  'settings/CredentialsView': () => import('@/views/settings/CredentialsView.vue'),
  'settings/AdAccountsView': () => import('@/views/settings/AdAccountsView.vue'),
  'settings/ExchangeRatesView': () => import('@/views/settings/ExchangeRatesView.vue'),
  'settings/TenantSettingsView': () => import('@/views/settings/TenantSettingsView.vue'),
  'settings/DictionariesView': () => import('@/views/settings/DictionariesView.vue'),
};

export const PROTECTED_ROUTE_PERMISSIONS: Record<string, string> = {
  '/dashboard': 'dashboard.view',
  '/overview': 'dashboard.view',
  '/analytics/drilldown': 'analytics.drilldown.view',
  '/analytics/placements': 'analytics.placements.view',
  '/analytics/quadrant': 'analytics.quadrant.view',
  '/analytics/funnel': 'analytics.funnel.view',
  '/ads/campaigns': 'ads.campaigns.view',
  '/ads/ad-groups': 'ads.ad_groups.view',
  '/ads/items': 'ads.items.view',
  '/ads/keywords': 'ads.keywords.view',
  '/ads/negative-keywords': 'ads.negative_keywords.view',
  '/ads/search-terms': 'ads.search_terms.view',
  '/ads/catalog': 'catalog.products.view',
  '/ads/creatives': 'ads.creatives.view',
  '/ads/dss': 'ads.dss.view',
  '/automation/rules': 'automation.rules.view',
  '/automation/dayparting': 'automation.dayparting.view',
  '/automation/alerts': 'alerts.rules.view',
  '/approvals/requests': 'approvals.view',
  '/approvals/reconciliation': 'reconciliation.view',
  '/tasks': 'tasks.view',
  '/iam/departments': 'iam.departments.view',
  '/iam/users': 'iam.users.view',
  '/iam/roles': 'iam.roles.view',
  '/iam/data-scopes': 'iam.data_scopes.view',
  '/iam/audit-logs': 'audit.logs.view',
  '/settings/tenants': 'platform.tenants.view',
  '/settings/platforms': 'settings.platforms.view',
  '/settings/stores': 'settings.stores.view',
  '/settings/credentials': 'settings.credentials.view',
  '/settings/ad-accounts': 'settings.ad_accounts.view',
  '/settings/exchange-rates': 'settings.exchange_rates.view',
  '/settings/tenant': 'settings.tenant.view',
  '/settings/dictionaries': 'settings.dictionaries.view',
  '/health': 'system.health.view',
};

const registeredRouteNames = new Set<string>();

export function normalizeComponentKey(component: string | null | undefined): string | null {
  if (!component) {
    return null;
  }
  const trimmed = component.trim();
  if (!trimmed) {
    return null;
  }
  if (trimmed in componentRegistry) {
    return trimmed;
  }
  const stripped = trimmed
    .replace(/^@\/views\//, '')
    .replace(/^\/?views\//, '')
    .replace(/\.vue$/, '');
  return stripped in componentRegistry ? stripped : null;
}

export function resolveComponentLoader(
  component: string | null | undefined,
): RouteComponentLoader | null {
  const key = normalizeComponentKey(component);
  return key ? componentRegistry[key] : null;
}

export function normalizeAbsoluteRoutePath(routePath: string | null | undefined): string | null {
  if (!routePath) {
    return null;
  }
  const cleaned = routePath.trim().replace(/\/+$/, '');
  if (!cleaned) {
    return '/';
  }
  return cleaned.startsWith('/') ? cleaned : `/${cleaned}`;
}

function toChildRoutePath(routePath: string): string {
  const normalized = normalizeAbsoluteRoutePath(routePath) ?? '/';
  return normalized.replace(/^\/+/, '');
}

function flattenLeafMenuNodes(nodes: MenuNode[]): MenuNode[] {
  const result: MenuNode[] = [];
  const sorted = [...nodes].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));

  for (const node of sorted) {
    if (node.children && node.children.length > 0) {
      result.push(...flattenLeafMenuNodes(node.children));
    } else if (node.route_path && node.component) {
      result.push(node);
    }
  }
  return result;
}

export function getRegisteredRouteNames(): string[] {
  return Array.from(registeredRouteNames);
}

export function resetDynamicRoutes(router: Router): void {
  for (const routeName of registeredRouteNames) {
    if (router.hasRoute(routeName)) {
      router.removeRoute(routeName);
    }
  }
  registeredRouteNames.clear();
}

export function registerDynamicRoutes(router: Router, menus: MenuNode[]): void {
  resetDynamicRoutes(router);

  const leaves = flattenLeafMenuNodes(menus);
  for (const node of leaves) {
    if (!node.route_path || !node.component) {
      continue;
    }
    const loader = resolveComponentLoader(node.component);
    if (!loader) {
      continue;
    }

    const childPath = toChildRoutePath(node.route_path);
    const routeName = `dynamic:${node.name}`;

    if (router.hasRoute(routeName)) {
      router.removeRoute(routeName);
    }

    const record: RouteRecordRaw = {
      path: childPath,
      name: routeName,
      component: loader,
      meta: {
        permission: node.name,
        i18nKey: node.i18n_key ?? undefined,
        title: node.name,
        icon: node.icon ?? undefined,
        menuId: node.id,
        dynamic: true,
      },
    };

    router.addRoute('workbench', record);
    registeredRouteNames.add(routeName);
  }
}

export function getFirstAccessiblePath(menus: MenuNode[]): string {
  const leaves = flattenLeafMenuNodes(menus);
  const paths = leaves
    .map((node) => ({
      path: normalizeAbsoluteRoutePath(node.route_path),
      hasLoader: Boolean(resolveComponentLoader(node.component)),
    }))
    .filter((entry): entry is { path: string; hasLoader: boolean } => Boolean(entry.path && entry.hasLoader));

  const dashboard = paths.find((entry) => entry.path === '/dashboard');
  if (dashboard) {
    return dashboard.path;
  }

  const overview = paths.find((entry) => entry.path === '/overview');
  if (overview) {
    return overview.path;
  }

  if (paths.length > 0) {
    return paths[0].path;
  }

  return '/health';
}
