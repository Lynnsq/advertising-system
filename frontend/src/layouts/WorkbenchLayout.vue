<script setup lang="ts">
import { computed, ref, watch, type Component } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import {
  AccountBookOutlined,
  AlertOutlined,
  ApartmentOutlined,
  ApiOutlined,
  AppstoreOutlined,
  AuditOutlined,
  BankOutlined,
  BarChartOutlined,
  BarcodeOutlined,
  BookOutlined,
  BranchesOutlined,
  CheckSquareOutlined,
  ClockCircleOutlined,
  CloudDownloadOutlined,
  CloudServerOutlined,
  ClusterOutlined,
  ControlOutlined,
  CreditCardOutlined,
  DashboardOutlined,
  DeploymentUnitOutlined,
  DollarOutlined,
  DotChartOutlined,
  DownOutlined,
  FileSearchOutlined,
  FilterOutlined,
  FundProjectionScreenOutlined,
  FunnelPlotOutlined,
  GlobalOutlined,
  GroupOutlined,
  HeartOutlined,
  HistoryOutlined,
  HomeOutlined,
  KeyOutlined,
  LineChartOutlined,
  LockOutlined,
  LogoutOutlined,
  MenuFoldOutlined,
  MenuUnfoldOutlined,
  MonitorOutlined,
  PictureOutlined,
  RobotOutlined,
  RocketOutlined,
  SafetyCertificateOutlined,
  SafetyOutlined,
  SettingOutlined,
  ShopOutlined,
  ShoppingOutlined,
  SlidersOutlined,
  SolutionOutlined,
  StopOutlined,
  SwapOutlined,
  SyncOutlined,
  TableOutlined,
  TagsOutlined,
  TeamOutlined,
  ThunderboltOutlined,
  UserOutlined,
  WalletOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import { normalizeAbsoluteRoutePath } from '@/router/dynamicRoutes';
import { useAppStore, type AppLocale } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { MenuNode } from '@/types/phase1';
import { TIMEZONE_OPTIONS, type TimezoneId } from '@/utils/dayjs';

const PLATFORM_SCOPE_KEY = '__PLATFORM_ALL__';

const ICON_COMPONENTS: Record<string, Component> = {
  DashboardOutlined,
  dashboard: DashboardOutlined,
  BarChartOutlined,
  'bar-chart': BarChartOutlined,
  DotChartOutlined,
  'dot-chart': DotChartOutlined,
  FunnelPlotOutlined,
  'funnel-plot': FunnelPlotOutlined,
  TableOutlined,
  table: TableOutlined,
  LineChartOutlined,
  'line-chart': LineChartOutlined,
  BranchesOutlined,
  branches: BranchesOutlined,
  ThunderboltOutlined,
  thunderbolt: ThunderboltOutlined,
  RocketOutlined,
  rocket: RocketOutlined,
  GroupOutlined,
  group: GroupOutlined,
  ShoppingOutlined,
  shopping: ShoppingOutlined,
  StopOutlined,
  stop: StopOutlined,
  BarcodeOutlined,
  barcode: BarcodeOutlined,
  PictureOutlined,
  picture: PictureOutlined,
  FundProjectionScreenOutlined,
  'fund-projection-screen': FundProjectionScreenOutlined,
  RobotOutlined,
  robot: RobotOutlined,
  SlidersOutlined,
  sliders: SlidersOutlined,
  ClockCircleOutlined,
  'clock-circle': ClockCircleOutlined,
  AlertOutlined,
  alert: AlertOutlined,
  CheckSquareOutlined,
  'check-square': CheckSquareOutlined,
  SyncOutlined,
  sync: SyncOutlined,
  CloudDownloadOutlined,
  'cloud-download': CloudDownloadOutlined,
  AppstoreOutlined,
  appstore: AppstoreOutlined,
  HomeOutlined,
  home: HomeOutlined,
  ApartmentOutlined,
  apartment: ApartmentOutlined,
  TeamOutlined,
  team: TeamOutlined,
  UserOutlined,
  user: UserOutlined,
  SolutionOutlined,
  solution: SolutionOutlined,
  SafetyCertificateOutlined,
  'safety-certificate': SafetyCertificateOutlined,
  SafetyOutlined,
  safety: SafetyOutlined,
  KeyOutlined,
  key: KeyOutlined,
  LockOutlined,
  lock: LockOutlined,
  FilterOutlined,
  filter: FilterOutlined,
  AuditOutlined,
  audit: AuditOutlined,
  FileSearchOutlined,
  'file-search': FileSearchOutlined,
  HistoryOutlined,
  history: HistoryOutlined,
  SettingOutlined,
  setting: SettingOutlined,
  ControlOutlined,
  control: ControlOutlined,
  BankOutlined,
  bank: BankOutlined,
  ShopOutlined,
  shop: ShopOutlined,
  ApiOutlined,
  api: ApiOutlined,
  CreditCardOutlined,
  'credit-card': CreditCardOutlined,
  AccountBookOutlined,
  'account-book': AccountBookOutlined,
  WalletOutlined,
  wallet: WalletOutlined,
  DollarOutlined,
  dollar: DollarOutlined,
  SwapOutlined,
  swap: SwapOutlined,
  BookOutlined,
  book: BookOutlined,
  TagsOutlined,
  tags: TagsOutlined,
  ClusterOutlined,
  cluster: ClusterOutlined,
  GlobalOutlined,
  global: GlobalOutlined,
  HeartOutlined,
  heart: HeartOutlined,
  MonitorOutlined,
  monitor: MonitorOutlined,
  DeploymentUnitOutlined,
  'deployment-unit': DeploymentUnitOutlined,
  CloudServerOutlined,
  'cloud-server': CloudServerOutlined,
};

const MENU_NAME_TO_I18N: Record<string, string> = {
  'dashboard.view': 'menu.dashboard',
  analytics: 'menu.analytics',
  'analytics.drilldown.view': 'menu.analyticsDrilldown',
  'analytics.placements.view': 'menu.analyticsPlacements',
  'analytics.quadrant.view': 'menu.analyticsQuadrant',
  'analytics.funnel.view': 'menu.analyticsFunnel',
  ads: 'menu.ads',
  'ads.campaigns.view': 'menu.adCampaigns',
  'ads.ad_groups.view': 'menu.adGroups',
  'ads.items.view': 'menu.adItems',
  'ads.keywords.view': 'menu.adKeywords',
  'ads.negative_keywords.view': 'menu.adNegativeKeywords',
  'ads.search_terms.view': 'menu.searchTerms',
  'catalog.products.view': 'menu.catalogProducts',
  'ads.creatives.view': 'menu.adCreatives',
  'ads.dss.view': 'menu.adDss',
  automation: 'menu.automation',
  'automation.rules.view': 'menu.automationRules',
  'automation.dayparting.view': 'menu.automationDayparting',
  'alerts.rules.view': 'menu.automationAlerts',
  approvals: 'menu.approvals',
  'approvals.view': 'menu.approvalCenter',
  'reconciliation.view': 'menu.reconciliationCenter',
  'tasks.view': 'menu.asyncTasks',
  iam: 'menu.iam',
  'iam.departments.view': 'menu.departments',
  'iam.users.view': 'menu.users',
  'iam.roles.view': 'menu.roles',
  'iam.data_scopes.view': 'menu.dataScopes',
  'audit.logs.view': 'menu.auditLogs',
  settings: 'menu.settings',
  'platform.tenants.view': 'menu.tenants',
  'settings.platforms.view': 'menu.platforms',
  'settings.stores.view': 'menu.stores',
  'settings.credentials.view': 'menu.credentials',
  'settings.ad_accounts.view': 'menu.adAccounts',
  'settings.exchange_rates.view': 'menu.exchangeRates',
  'settings.tenant.view': 'menu.tenantSettings',
  'settings.dictionaries.view': 'menu.dictionaries',
  'system.health.view': 'menu.health',
};

const MENU_NAME_FALLBACK_ICON: Record<string, Component> = {
  'dashboard.view': DashboardOutlined,
  analytics: BarChartOutlined,
  'analytics.drilldown.view': ApartmentOutlined,
  'analytics.placements.view': TableOutlined,
  'analytics.quadrant.view': DotChartOutlined,
  'analytics.funnel.view': FunnelPlotOutlined,
  ads: ThunderboltOutlined,
  'ads.campaigns.view': RocketOutlined,
  'ads.ad_groups.view': GroupOutlined,
  'ads.items.view': ShoppingOutlined,
  'ads.keywords.view': TagsOutlined,
  'ads.negative_keywords.view': StopOutlined,
  'ads.search_terms.view': FileSearchOutlined,
  'catalog.products.view': BarcodeOutlined,
  'ads.creatives.view': PictureOutlined,
  'ads.dss.view': FundProjectionScreenOutlined,
  automation: RobotOutlined,
  'automation.rules.view': SlidersOutlined,
  'automation.dayparting.view': ClockCircleOutlined,
  'alerts.rules.view': AlertOutlined,
  approvals: CheckSquareOutlined,
  'approvals.view': AuditOutlined,
  'reconciliation.view': SyncOutlined,
  'tasks.view': CloudDownloadOutlined,
  iam: TeamOutlined,
  'iam.departments.view': ApartmentOutlined,
  'iam.users.view': UserOutlined,
  'iam.roles.view': SafetyCertificateOutlined,
  'iam.data_scopes.view': LockOutlined,
  'audit.logs.view': AuditOutlined,
  settings: SettingOutlined,
  'platform.tenants.view': BankOutlined,
  'settings.platforms.view': ApiOutlined,
  'settings.stores.view': ShopOutlined,
  'settings.credentials.view': KeyOutlined,
  'settings.ad_accounts.view': AccountBookOutlined,
  'settings.exchange_rates.view': SwapOutlined,
  'settings.tenant.view': ControlOutlined,
  'settings.dictionaries.view': BookOutlined,
  'system.health.view': MonitorOutlined,
};

const { t, te, tm } = useI18n();
const route = useRoute();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const openKeys = ref<string[]>([]);

const sortedMenus = computed<MenuNode[]>(() => {
  const sortTree = (nodes: MenuNode[]): MenuNode[] =>
    [...nodes]
      .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0))
      .map((node) => ({
        ...node,
        children: node.children ? sortTree(node.children) : undefined,
      }));
  return sortTree(authStore.menus);
});

const selectedKeys = computed<string[]>(() => {
  const currentPath = normalizeAbsoluteRoutePath(route.path);
  return currentPath ? [currentPath] : [];
});

const tenantSelectValue = computed<string | number>(() =>
  authStore.selectedTenantId !== null ? authStore.selectedTenantId : PLATFORM_SCOPE_KEY,
);

const tenantSelectOptions = computed(() => [
  {
    value: PLATFORM_SCOPE_KEY,
    label: t('layout.platformScopeAll'),
  },
  ...authStore.availableTenants.map((tenant) => ({
    value: tenant.id,
    label: `${tenant.name} (${tenant.code})`,
  })),
]);

const timezoneSelectOptions = computed(() =>
  TIMEZONE_OPTIONS.map((item) => ({
    value: item.value,
    label: appStore.locale === 'zh-CN' ? item.labelZh : item.labelEn,
  })),
);

const userInitial = computed(() => {
  const name = authStore.user?.name?.trim();
  return name ? name.charAt(0).toUpperCase() : 'U';
});

const currentPageHeading = computed(() => {
  const i18nKey = typeof route.meta.i18nKey === 'string' ? route.meta.i18nKey : null;
  if (i18nKey && te(i18nKey) && typeof tm(i18nKey) === 'string') {
    return t(i18nKey);
  }
  const matchedName = typeof route.meta.title === 'string' ? route.meta.title : null;
  if (matchedName && matchedName in MENU_NAME_TO_I18N) {
    return t(MENU_NAME_TO_I18N[matchedName]);
  }
  return matchedName || t('layout.workbenchTitle');
});

function resolveMenuIcon(node: MenuNode): Component {
  if (node.icon && node.icon in ICON_COMPONENTS) {
    return ICON_COMPONENTS[node.icon];
  }
  if (node.name in MENU_NAME_FALLBACK_ICON) {
    return MENU_NAME_FALLBACK_ICON[node.name];
  }
  return AppstoreOutlined;
}

function resolveMenuLabel(node: MenuNode): string {
  if (node.i18n_key && te(node.i18n_key) && typeof tm(node.i18n_key) === 'string') {
    return t(node.i18n_key);
  }
  const fallbackKey = MENU_NAME_TO_I18N[node.name];
  if (fallbackKey && te(fallbackKey)) {
    return t(fallbackKey);
  }
  return node.name;
}

function getMenuItemKey(node: MenuNode): string {
  const path = normalizeAbsoluteRoutePath(node.route_path);
  if (path && (!node.children || node.children.length === 0)) {
    return path;
  }
  return `group:${node.name}:${node.id}`;
}

function findParentKeysForPath(nodes: MenuNode[], targetPath: string, parents: string[] = []): string[] {
  for (const node of nodes) {
    const nodeKey = getMenuItemKey(node);
    const nodePath = normalizeAbsoluteRoutePath(node.route_path);
    if (node.children && node.children.length > 0) {
      const found = findParentKeysForPath(node.children, targetPath, [...parents, nodeKey]);
      if (found.length > 0) {
        return found;
      }
    } else if (nodePath === targetPath) {
      return parents;
    }
  }
  return [];
}

watch(
  [() => route.path, sortedMenus],
  ([currentPath, menus]) => {
    const normalized = normalizeAbsoluteRoutePath(currentPath);
    if (!normalized) {
      return;
    }
    const parentKeys = findParentKeysForPath(menus, normalized);
    if (parentKeys.length > 0) {
      const merged = new Set([...openKeys.value, ...parentKeys]);
      openKeys.value = Array.from(merged);
    }
  },
  { immediate: true },
);

function handleOpenChange(keys: (string | number)[]): void {
  openKeys.value = keys.map(String);
}

function handleMenuClick(info: { key: string | number }): void {
  const keyStr = String(info.key);
  if (keyStr.startsWith('/')) {
    void router.push(keyStr);
  }
}

async function handleSwitchTenant(value: unknown): Promise<void> {
  const targetId = value === PLATFORM_SCOPE_KEY ? null : Number(value);
  if (targetId !== null && Number.isNaN(targetId)) {
    return;
  }
  try {
    await authStore.switchTenant(targetId, router);
    if (authStore.activeTenant) {
      message.success(
        t('layout.switchTenantSuccess', { tenant: authStore.activeTenant.name }),
      );
    } else {
      message.success(t('layout.switchPlatformSuccess'));
    }
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    message.error(apiErr.message || t('common.requestFailed'));
  }
}

async function handleTimezoneChange(value: unknown): Promise<void> {
  if (typeof value !== 'string') {
    return;
  }
  try {
    await authStore.updatePreferences({ timezone: value as TimezoneId });
    message.success(t('layout.preferencesSaved'));
  } catch (err: unknown) {
    message.error(extractApiError(err).message);
  }
}

async function handleLocaleChange(nextLocale: AppLocale): Promise<void> {
  if (appStore.locale === nextLocale) {
    return;
  }
  try {
    await authStore.updatePreferences({ locale: nextLocale });
    message.success(t('layout.preferencesSaved'));
  } catch (err: unknown) {
    message.error(extractApiError(err).message);
  }
}

async function handleThemeToggle(): Promise<void> {
  const nextTheme = appStore.isDark ? 'light' : 'dark';
  try {
    await authStore.updatePreferences({ theme: nextTheme });
    message.success(t('layout.preferencesSaved'));
  } catch (err: unknown) {
    message.error(extractApiError(err).message);
  }
}

async function handleLogout(): Promise<void> {
  await authStore.logout();
  message.success(t('auth.logoutSuccess'));
  await router.replace({ name: 'login' });
}
</script>

<template>
  <a-layout class="workbench-shell">
    <a-layout-sider
      :collapsed="appStore.sidebarCollapsed"
      :trigger="null"
      collapsible
      :width="228"
      :collapsed-width="64"
      :theme="appStore.isDark ? 'dark' : 'light'"
      class="workbench-sider"
    >
      <div class="sider-brand" @click="router.push('/dashboard')">
        <div class="brand-mark" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none">
            <rect x="2" y="12" width="4.5" height="9" rx="1.2" fill="currentColor" opacity="0.7" />
            <rect x="9.75" y="4" width="4.5" height="17" rx="1.2" fill="currentColor" />
            <rect x="17.5" y="8" width="4.5" height="13" rx="1.2" fill="currentColor" opacity="0.85" />
          </svg>
        </div>
        <div v-if="!appStore.sidebarCollapsed" class="brand-meta">
          <span class="brand-name">{{ t('app.brandName') }}</span>
          <span class="brand-badge mono-text">{{ t('layout.phaseBadge') }}</span>
        </div>
      </div>

      <div class="sider-menu-scroll">
        <a-menu
          mode="inline"
          :theme="appStore.isDark ? 'dark' : 'light'"
          :selected-keys="selectedKeys"
          :open-keys="appStore.sidebarCollapsed ? [] : openKeys"
          class="workbench-menu"
          @open-change="handleOpenChange"
          @click="handleMenuClick"
        >
          <template v-for="node in sortedMenus" :key="getMenuItemKey(node)">
            <a-sub-menu
              v-if="node.children && node.children.length > 0"
              :key="getMenuItemKey(node)"
            >
              <template #icon>
                <component :is="resolveMenuIcon(node)" />
              </template>
              <template #title>{{ resolveMenuLabel(node) }}</template>

              <template v-for="child in node.children" :key="getMenuItemKey(child)">
                <a-sub-menu
                  v-if="child.children && child.children.length > 0"
                  :key="getMenuItemKey(child)"
                >
                  <template #icon>
                    <component :is="resolveMenuIcon(child)" />
                  </template>
                  <template #title>{{ resolveMenuLabel(child) }}</template>
                  <a-menu-item
                    v-for="grand in child.children"
                    :key="getMenuItemKey(grand)"
                  >
                    <template #icon>
                      <component :is="resolveMenuIcon(grand)" />
                    </template>
                    <span>{{ resolveMenuLabel(grand) }}</span>
                  </a-menu-item>
                </a-sub-menu>

                <a-menu-item v-else :key="getMenuItemKey(child)">
                  <template #icon>
                    <component :is="resolveMenuIcon(child)" />
                  </template>
                  <span>{{ resolveMenuLabel(child) }}</span>
                </a-menu-item>
              </template>
            </a-sub-menu>

            <a-menu-item v-else :key="getMenuItemKey(node)">
              <template #icon>
                <component :is="resolveMenuIcon(node)" />
              </template>
              <span>{{ resolveMenuLabel(node) }}</span>
            </a-menu-item>
          </template>
        </a-menu>
      </div>
    </a-layout-sider>

    <a-layout class="workbench-main-layout">
      <header class="workbench-header">
        <div class="header-left">
          <button
            id="sidebar-collapse-btn"
            type="button"
            class="collapse-btn"
            :title="appStore.sidebarCollapsed ? t('layout.expandSidebar') : t('layout.collapseSidebar')"
            @click="appStore.toggleSidebarCollapsed()"
          >
            <MenuUnfoldOutlined v-if="appStore.sidebarCollapsed" />
            <MenuFoldOutlined v-else />
          </button>

          <div class="header-breadcrumb">
            <span class="header-page-title">{{ currentPageHeading }}</span>
          </div>
        </div>

        <div class="header-right">
          <div v-if="authStore.isPlatformAdmin" class="tenant-switcher-wrap">
            <a-tag
              :color="authStore.activeTenant ? 'blue' : 'purple'"
              class="scope-pill"
            >
              {{ authStore.activeTenant ? t('layout.tenantScopeTag') : t('layout.platformScopeTag') }}
            </a-tag>
            <a-select
              id="tenant-switcher-select"
              :value="tenantSelectValue"
              :options="tenantSelectOptions"
              :loading="authStore.switchingTenant"
              :disabled="authStore.switchingTenant"
              size="small"
              class="tenant-select"
              :aria-label="t('layout.tenantSwitcher')"
              @change="handleSwitchTenant"
            />
          </div>

          <div v-else-if="authStore.activeTenant" class="tenant-badge-wrap">
            <a-tag color="blue" class="active-tenant-tag">
              <template #icon><BankOutlined /></template>
              <span>{{ authStore.activeTenant.name }}</span>
              <span class="tenant-currency mono-text">
                · {{ authStore.activeTenant.default_currency }}
              </span>
            </a-tag>
          </div>

          <div class="control-divider" />

          <div class="control-group">
            <ClockCircleOutlined class="control-icon" />
            <a-select
              id="workbench-timezone-select"
              :value="appStore.timezone"
              :options="timezoneSelectOptions"
              size="small"
              class="timezone-select"
              :aria-label="t('controls.timezoneLabel')"
              @change="handleTimezoneChange"
            />
          </div>

          <div class="segmented-switch" role="group" :aria-label="t('controls.languageLabel')">
            <button
              id="workbench-lang-zh"
              type="button"
              class="switch-btn"
              :class="{ active: appStore.locale === 'zh-CN' }"
              @click="handleLocaleChange('zh-CN')"
            >
              <GlobalOutlined />
              <span>{{ t('controls.zhLabel') }}</span>
            </button>
            <button
              id="workbench-lang-en"
              type="button"
              class="switch-btn"
              :class="{ active: appStore.locale === 'en-US' }"
              @click="handleLocaleChange('en-US')"
            >
              <span>{{ t('controls.enLabel') }}</span>
            </button>
          </div>

          <button
            id="workbench-theme-toggle"
            type="button"
            class="theme-toggle-btn"
            :aria-label="t('controls.themeLabel')"
            @click="handleThemeToggle"
          >
            <svg
              v-if="appStore.isDark"
              width="14"
              height="14"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <circle cx="12" cy="12" r="4" />
              <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" />
            </svg>
            <svg
              v-else
              width="14"
              height="14"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z" />
            </svg>
            <span class="theme-label-text">
              {{ appStore.isDark ? t('controls.themeDark') : t('controls.themeLight') }}
            </span>
          </button>

          <a-dropdown trigger="click" placement="bottomRight">
            <button id="user-menu-trigger" type="button" class="user-trigger-btn">
              <a-avatar size="small" class="user-avatar">
                {{ userInitial }}
              </a-avatar>
              <span class="user-display-name">{{ authStore.user?.name ?? '--' }}</span>
              <DownOutlined class="user-caret" />
            </button>

            <template #overlay>
              <div class="user-dropdown-panel b2b-card">
                <div class="user-panel-header">
                  <div class="user-panel-name-row">
                    <span class="user-panel-name">{{ authStore.user?.name }}</span>
                    <a-tag v-if="authStore.isPlatformAdmin" color="purple" class="compact-tag">
                      {{ t('layout.platformAdminBadge') }}
                    </a-tag>
                  </div>
                  <div class="user-panel-email mono-text">{{ authStore.user?.email }}</div>
                  <div class="user-panel-meta">
                    <span>
                      {{ t('layout.department') }}:
                      {{ authStore.user?.department_name || t('layout.noDepartment') }}
                    </span>
                  </div>
                  <div v-if="authStore.roles.length > 0" class="user-panel-roles">
                    <a-tag
                      v-for="role in authStore.roles"
                      :key="role"
                      color="blue"
                      class="compact-tag mono-text"
                    >
                      {{ role }}
                    </a-tag>
                  </div>
                </div>

                <a-menu class="user-panel-actions">
                  <a-menu-item key="dashboard" @click="router.push('/dashboard')">
                    <template #icon><DashboardOutlined /></template>
                    <span>{{ t('menu.dashboard') }}</span>
                  </a-menu-item>
                  <a-menu-item key="health" @click="router.push('/health')">
                    <template #icon><MonitorOutlined /></template>
                    <span>{{ t('layout.healthShortcut') }}</span>
                  </a-menu-item>
                  <a-menu-divider />
                  <a-menu-item id="logout-menu-item" key="logout" danger @click="handleLogout">
                    <template #icon><LogoutOutlined /></template>
                    <span>{{ t('auth.signOut') }}</span>
                  </a-menu-item>
                </a-menu>
              </div>
            </template>
          </a-dropdown>
        </div>
      </header>

      <main class="workbench-content">
        <div class="workbench-content-inner">
          <RouterView v-slot="{ Component, route: activeRoute }">
            <component
              :is="Component"
              v-if="Component"
              :key="`${activeRoute.path}:${authStore.contextVersion}`"
            />
          </RouterView>
        </div>
      </main>
    </a-layout>
  </a-layout>
</template>

<style scoped>
.workbench-shell {
  min-height: 100vh;
  background-color: var(--bg-canvas);
}

.workbench-sider {
  border-right: 1px solid var(--border-subtle);
  background-color: var(--bg-sidebar) !important;
  position: sticky;
  top: 0;
  height: 100vh;
  display: flex;
  flex-direction: column;
}

.workbench-sider :deep(.ant-layout-sider-children) {
  display: flex;
  flex-direction: column;
  height: 100%;
}

.sider-brand {
  height: var(--header-height);
  padding: 0 14px;
  display: flex;
  align-items: center;
  gap: 10px;
  border-bottom: 1px solid var(--border-subtle);
  cursor: pointer;
  flex-shrink: 0;
}

.brand-mark {
  width: 32px;
  height: 32px;
  border-radius: 7px;
  background-color: var(--accent-primary);
  color: #ffffff;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.brand-meta {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.brand-name {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.brand-badge {
  font-size: 10px;
  color: var(--text-muted);
  line-height: 1.2;
}

.sider-menu-scroll {
  flex: 1;
  overflow-y: auto;
  overflow-x: hidden;
  padding: 6px 0;
}

.workbench-menu {
  border-inline-end: none !important;
  background: transparent !important;
}

.workbench-main-layout {
  min-width: 0;
  background-color: var(--bg-canvas);
}

.workbench-header {
  position: sticky;
  top: 0;
  z-index: 40;
  height: var(--header-height);
  padding: 0 16px;
  background-color: var(--bg-header);
  backdrop-filter: blur(10px);
  border-bottom: 1px solid var(--border-subtle);
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.header-left {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.collapse-btn {
  width: 30px;
  height: 30px;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: all 0.15s ease;
}

.collapse-btn:hover {
  border-color: var(--accent-primary);
  color: var(--accent-primary);
}

.header-breadcrumb {
  min-width: 0;
}

.header-page-title {
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.header-right {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: nowrap;
}

.tenant-switcher-wrap,
.tenant-badge-wrap {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.scope-pill,
.active-tenant-tag {
  margin: 0;
  font-size: 11px;
  font-weight: 600;
  line-height: 20px;
}

.tenant-currency {
  opacity: 0.85;
}

.tenant-select {
  width: 220px;
}

.control-divider {
  width: 1px;
  height: 18px;
  background-color: var(--border-subtle);
}

.control-group {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.control-icon {
  color: var(--text-muted);
  font-size: 13px;
}

.timezone-select {
  width: 196px;
}

.segmented-switch {
  display: inline-flex;
  align-items: center;
  padding: 2px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.switch-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  border: none;
  background: transparent;
  color: var(--text-secondary);
  font-size: 12px;
  font-weight: 500;
  padding: 2px 8px;
  border-radius: 4px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.switch-btn.active {
  background-color: var(--bg-surface);
  color: var(--accent-primary);
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
  font-weight: 600;
}

.theme-toggle-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  height: 26px;
  padding: 0 9px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-primary);
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
  transition: all 0.15s ease;
}

.theme-toggle-btn:hover {
  border-color: var(--accent-primary);
  color: var(--accent-primary);
}

.user-trigger-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 30px;
  padding: 0 8px 0 4px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-primary);
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
}

.user-trigger-btn:hover {
  border-color: var(--accent-primary);
}

.user-avatar {
  background-color: var(--accent-primary);
  color: #ffffff;
  font-size: 11px;
  font-weight: 700;
}

.user-display-name {
  max-width: 120px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.user-caret {
  font-size: 10px;
  color: var(--text-muted);
}

.user-dropdown-panel {
  width: 276px;
  overflow: hidden;
}

.user-panel-header {
  padding: 12px 14px;
  border-bottom: 1px solid var(--border-subtle);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.user-panel-name-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

.user-panel-name {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.user-panel-email {
  font-size: 11px;
  color: var(--text-secondary);
}

.user-panel-meta {
  font-size: 11px;
  color: var(--text-muted);
}

.user-panel-roles {
  margin-top: 4px;
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.compact-tag {
  margin: 0;
  font-size: 10px;
  line-height: 16px;
}

.user-panel-actions {
  border-inline-end: none !important;
}

.workbench-content {
  padding: 16px 20px;
  min-height: calc(100vh - var(--header-height));
}

.workbench-content-inner {
  max-width: 1480px;
  margin: 0 auto;
}

@media (max-width: 1100px) {
  .timezone-select {
    width: 150px;
  }

  .tenant-select {
    width: 170px;
  }

  .theme-label-text {
    display: none;
  }
}
</style>
