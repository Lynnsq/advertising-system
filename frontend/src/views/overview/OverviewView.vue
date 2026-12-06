<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import {
  AccountBookOutlined,
  ApartmentOutlined,
  ApiOutlined,
  AppstoreOutlined,
  ArrowRightOutlined,
  AuditOutlined,
  BankOutlined,
  BarcodeOutlined,
  BookOutlined,
  CloudDownloadOutlined,
  ControlOutlined,
  FileSearchOutlined,
  GroupOutlined,
  KeyOutlined,
  LockOutlined,
  MonitorOutlined,
  ReloadOutlined,
  RocketOutlined,
  SafetyCertificateOutlined,
  ShopOutlined,
  ShoppingOutlined,
  StopOutlined,
  SwapOutlined,
  TagsOutlined,
  TeamOutlined,
  UserOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import { fetchAdAccounts, fetchPlatforms, fetchStores } from '@/api/settings';
import { normalizeAbsoluteRoutePath } from '@/router/dynamicRoutes';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem, AdPlatformItem, MenuNode, StoreItem } from '@/types/phase1';
import { formatDateTime } from '@/utils/dayjs';

type ShortcutSection = 'ads' | 'tasks' | 'iam' | 'settings' | 'system';

interface NavShortcut {
  id: number;
  name: string;
  label: string;
  path: string;
  section: ShortcutSection;
}

const MENU_NAME_TO_I18N: Record<string, string> = {
  'ads.campaigns.view': 'menu.adCampaigns',
  'ads.ad_groups.view': 'menu.adGroups',
  'ads.items.view': 'menu.adItems',
  'ads.keywords.view': 'menu.adKeywords',
  'ads.negative_keywords.view': 'menu.adNegativeKeywords',
  'ads.search_terms.view': 'menu.searchTerms',
  'catalog.products.view': 'menu.catalogProducts',
  'tasks.view': 'menu.asyncTasks',
  'iam.departments.view': 'menu.departments',
  'iam.users.view': 'menu.users',
  'iam.roles.view': 'menu.roles',
  'iam.data_scopes.view': 'menu.dataScopes',
  'audit.logs.view': 'menu.auditLogs',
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

const { t, te, tm } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const refreshing = ref(false);
const permissionsDrawerOpen = ref(false);
const platformMap = ref<Record<number, AdPlatformItem>>({});
const storeMap = ref<Record<number, StoreItem>>({});
const adAccountMap = ref<Record<number, AdAccountItem>>({});

const user = computed(() => authStore.user);
const activeTenant = computed(() => authStore.activeTenant);
const dataScope = computed(() => authStore.dataScope);

const formattedLastLogin = computed(() =>
  formatDateTime(user.value?.last_login_at, appStore.timezone, 'YYYY-MM-DD HH:mm:ss'),
);

const scopeSourceLabel = computed(() => {
  const source = dataScope.value?.source;
  if (!source) {
    return '--';
  }
  const key = `overview.scopeSources.${source}`;
  return te(key) ? t(key) : source;
});

function resolveMenuLabel(node: MenuNode): string {
  if (node.i18n_key && te(node.i18n_key) && typeof tm(node.i18n_key) === 'string') {
    return t(node.i18n_key);
  }
  const fallback = MENU_NAME_TO_I18N[node.name];
  if (fallback && te(fallback)) {
    return t(fallback);
  }
  return node.name;
}

const navigableShortcuts = computed<NavShortcut[]>(() => {
  const items: NavShortcut[] = [];

  const collect = (nodes: MenuNode[], parentSection?: ShortcutSection) => {
    const sorted = [...nodes].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));
    for (const node of sorted) {
      let section: ShortcutSection = parentSection ?? 'system';
      if (
        node.name === 'ads' ||
        node.name.startsWith('ads.') ||
        node.name.startsWith('catalog.')
      ) {
        section = 'ads';
      } else if (node.name === 'tasks.view' || node.name.startsWith('tasks.')) {
        section = 'tasks';
      } else if (node.name === 'iam' || node.name.startsWith('iam.') || node.name.startsWith('audit.')) {
        section = 'iam';
      } else if (
        node.name === 'settings' ||
        node.name.startsWith('settings.') ||
        node.name.startsWith('platform.')
      ) {
        section = 'settings';
      }

      if (node.children && node.children.length > 0) {
        collect(node.children, section);
      } else if (node.route_path && node.component) {
        const path = normalizeAbsoluteRoutePath(node.route_path);
        if (path && path !== '/overview') {
          items.push({
            id: node.id,
            name: node.name,
            label: resolveMenuLabel(node),
            path,
            section,
          });
        }
      }
    }
  };

  collect(authStore.menus);
  return items;
});

const groupedShortcuts = computed(() => [
  {
    key: 'ads',
    title: t('menu.ads'),
    items: navigableShortcuts.value.filter((item) => item.section === 'ads'),
  },
  {
    key: 'tasks',
    title: t('menu.asyncTasks'),
    items: navigableShortcuts.value.filter((item) => item.section === 'tasks'),
  },
  {
    key: 'iam',
    title: t('overview.iamSection'),
    items: navigableShortcuts.value.filter((item) => item.section === 'iam'),
  },
  {
    key: 'settings',
    title: t('overview.settingsSection'),
    items: navigableShortcuts.value.filter((item) => item.section === 'settings'),
  },
  {
    key: 'system',
    title: t('overview.systemSection'),
    items: navigableShortcuts.value.filter((item) => item.section === 'system'),
  },
].filter((group) => group.items.length > 0));

function resolveShortcutIcon(name: string) {
  switch (name) {
    case 'ads.campaigns.view':
      return RocketOutlined;
    case 'ads.ad_groups.view':
      return GroupOutlined;
    case 'ads.items.view':
      return ShoppingOutlined;
    case 'ads.keywords.view':
      return TagsOutlined;
    case 'ads.negative_keywords.view':
      return StopOutlined;
    case 'ads.search_terms.view':
      return FileSearchOutlined;
    case 'catalog.products.view':
      return BarcodeOutlined;
    case 'tasks.view':
      return CloudDownloadOutlined;
    case 'iam.departments.view':
      return ApartmentOutlined;
    case 'iam.users.view':
      return UserOutlined;
    case 'iam.roles.view':
      return SafetyCertificateOutlined;
    case 'iam.data_scopes.view':
      return LockOutlined;
    case 'audit.logs.view':
      return AuditOutlined;
    case 'platform.tenants.view':
      return BankOutlined;
    case 'settings.platforms.view':
      return ApiOutlined;
    case 'settings.stores.view':
      return ShopOutlined;
    case 'settings.credentials.view':
      return KeyOutlined;
    case 'settings.ad_accounts.view':
      return AccountBookOutlined;
    case 'settings.exchange_rates.view':
      return SwapOutlined;
    case 'settings.tenant.view':
      return ControlOutlined;
    case 'settings.dictionaries.view':
      return BookOutlined;
    case 'system.health.view':
      return MonitorOutlined;
    default:
      return AppstoreOutlined;
  }
}

async function loadScopeReferenceNames(): Promise<void> {
  const tasks: Promise<void>[] = [];

  if (authStore.hasPermission('settings.platforms.view')) {
    tasks.push(
      fetchPlatforms()
        .then((list) => {
          const map: Record<number, AdPlatformItem> = {};
          for (const item of list) {
            map[item.id] = item;
          }
          platformMap.value = map;
        })
        .catch(() => undefined),
    );
  }

  if (authStore.activeTenant && authStore.hasPermission('settings.stores.view')) {
    tasks.push(
      fetchStores({ per_page: 100 })
        .then((res) => {
          const map: Record<number, StoreItem> = {};
          for (const item of res.items) {
            map[item.id] = item;
          }
          storeMap.value = map;
        })
        .catch(() => undefined),
    );
  }

  if (authStore.activeTenant && authStore.hasPermission('settings.ad_accounts.view')) {
    tasks.push(
      fetchAdAccounts({ per_page: 100 })
        .then((res) => {
          const map: Record<number, AdAccountItem> = {};
          for (const item of res.items) {
            map[item.id] = item;
          }
          adAccountMap.value = map;
        })
        .catch(() => undefined),
    );
  }

  await Promise.allSettled(tasks);
}

async function handleRefreshSession(): Promise<void> {
  if (refreshing.value) {
    return;
  }
  refreshing.value = true;
  try {
    await authStore.fetchMe(router);
    await loadScopeReferenceNames();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    refreshing.value = false;
  }
}

async function handleQuickSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
    await loadScopeReferenceNames();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

onMounted(() => {
  void loadScopeReferenceNames();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('overview.pageTitle') }}</h1>
        <p class="page-header-subtitle">{{ t('overview.pageSubtitle') }}</p>
      </div>

      <div class="overview-header-actions">
        <a-tag :color="activeTenant ? 'blue' : 'purple'" class="scope-header-tag">
          <template #icon><BankOutlined /></template>
          {{ activeTenant ? `${activeTenant.name} (${activeTenant.code})` : t('layout.platformScopeAll') }}
        </a-tag>
        <a-button
          id="refresh-session-btn"
          size="small"
          :loading="refreshing"
          @click="handleRefreshSession"
        >
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
      </div>
    </div>

    <div class="overview-cards-grid">
      <!-- Identity Card -->
      <div class="b2b-card info-card">
        <div class="info-card-header">
          <span class="info-card-title">
            <UserOutlined class="card-title-icon" />
            {{ t('overview.identityCardTitle') }}
          </span>
          <a-tag :color="user?.status === 'active' ? 'success' : 'error'">
            {{ user?.status === 'active' ? t('common.active') : user?.status ?? '--' }}
          </a-tag>
        </div>

        <div class="identity-main">
          <div class="identity-name">{{ user?.name ?? '--' }}</div>
          <div class="identity-email mono-text">{{ user?.email ?? '--' }}</div>
        </div>

        <dl class="kv-list">
          <div class="kv-item">
            <dt>{{ t('overview.userDepartment') }}</dt>
            <dd>{{ user?.department_name || t('layout.noDepartment') }}</dd>
          </div>
          <div class="kv-item">
            <dt>{{ t('overview.lastLoginAt') }}</dt>
            <dd class="tabular-nums">{{ formattedLastLogin }}</dd>
          </div>
          <div class="kv-item">
            <dt>{{ t('layout.currentRoles') }}</dt>
            <dd class="tags-wrap">
              <a-tag v-if="authStore.isPlatformAdmin" color="purple">
                {{ t('layout.platformAdminBadge') }}
              </a-tag>
              <a-tag
                v-for="role in authStore.roles"
                :key="role"
                color="blue"
                class="mono-text"
              >
                {{ role }}
              </a-tag>
              <span v-if="!authStore.isPlatformAdmin && authStore.roles.length === 0">
                {{ t('common.none') }}
              </span>
            </dd>
          </div>
        </dl>
      </div>

      <!-- Tenant Context Card -->
      <div class="b2b-card info-card">
        <div class="info-card-header">
          <span class="info-card-title">
            <BankOutlined class="card-title-icon" />
            {{ t('overview.tenantCardTitle') }}
          </span>
          <a-tag :color="activeTenant ? 'blue' : 'purple'">
            {{ activeTenant ? t('layout.tenantScopeTag') : t('layout.platformScopeTag') }}
          </a-tag>
        </div>

        <template v-if="activeTenant">
          <div class="identity-main">
            <div class="identity-name">{{ activeTenant.name }}</div>
            <div class="identity-email mono-text">{{ activeTenant.code }}</div>
          </div>

          <dl class="kv-list">
            <div class="kv-item">
              <dt>{{ t('overview.defaultCurrency') }}</dt>
              <dd class="mono-text">{{ activeTenant.default_currency }}</dd>
            </div>
            <div class="kv-item">
              <dt>{{ t('overview.defaultTimezone') }}</dt>
              <dd class="mono-text">{{ activeTenant.default_timezone }}</dd>
            </div>
            <div class="kv-item">
              <dt>{{ t('common.status') }}</dt>
              <dd>
                <a-tag :color="activeTenant.status === 'active' ? 'success' : 'warning'">
                  {{ activeTenant.status }}
                </a-tag>
              </dd>
            </div>
          </dl>
        </template>

        <template v-else>
          <div class="identity-main">
            <div class="identity-name">{{ t('overview.platformScopeMode') }}</div>
            <div class="identity-email">{{ t('overview.platformScopeHint') }}</div>
          </div>

          <dl class="kv-list">
            <div class="kv-item">
              <dt>{{ t('overview.availableTenantsCount') }}</dt>
              <dd class="tabular-nums">{{ authStore.availableTenants.length }}</dd>
            </div>
          </dl>

          <div v-if="authStore.availableTenants.length > 0" class="quick-tenant-chips">
            <a-button
              v-for="tenant in authStore.availableTenants"
              :key="tenant.id"
              size="small"
              type="dashed"
              :loading="authStore.switchingTenant"
              @click="handleQuickSwitchTenant(tenant.id)"
            >
              {{ tenant.name }} ({{ tenant.code }})
            </a-button>
          </div>
        </template>
      </div>

      <!-- RBAC Permissions Card -->
      <div class="b2b-card info-card">
        <div class="info-card-header">
          <span class="info-card-title">
            <SafetyCertificateOutlined class="card-title-icon" />
            {{ t('overview.rbacCardTitle') }}
          </span>
          <a-button type="link" size="small" @click="permissionsDrawerOpen = true">
            {{ t('overview.viewPermissionsList') }}
          </a-button>
        </div>

        <div class="rbac-stats-row">
          <div class="rbac-stat-box">
            <div class="rbac-stat-value tabular-nums">
              {{ authStore.isPlatformAdmin ? 'ALL' : authStore.permissions.length }}
            </div>
            <div class="rbac-stat-label">{{ t('overview.grantedPermissions') }}</div>
          </div>
          <div class="rbac-stat-box">
            <div class="rbac-stat-value tabular-nums">{{ navigableShortcuts.length }}</div>
            <div class="rbac-stat-label">{{ t('overview.accessibleMenus') }}</div>
          </div>
        </div>

        <div class="rbac-preview-tags">
          <a-tag v-if="authStore.isPlatformAdmin" color="purple">
            {{ t('overview.unlimitedAccess') }}
          </a-tag>
          <a-tag
            v-for="perm in authStore.permissions.slice(0, 6)"
            :key="perm"
            class="mono-text"
          >
            {{ perm }}
          </a-tag>
          <a-tag v-if="authStore.permissions.length > 6" color="default">
            +{{ authStore.permissions.length - 6 }}
          </a-tag>
        </div>
      </div>
    </div>

    <!-- Resolved AdDataScope Panel -->
    <div class="b2b-card scope-panel">
      <div class="info-card-header">
        <span class="info-card-title">
          <LockOutlined class="card-title-icon" />
          {{ t('overview.scopeCardTitle') }}
        </span>
        <div class="scope-badges">
          <a-tag :color="dataScope?.mode === 'all' ? 'green' : 'orange'">
            {{
              dataScope?.mode === 'all'
                ? t('overview.scopeModeAll')
                : t('overview.scopeModeCustom')
            }}
          </a-tag>
          <a-tag color="geekblue" class="mono-text">
            {{ t('overview.scopeSource') }}: {{ scopeSourceLabel }}
          </a-tag>
        </div>
      </div>

      <div class="scope-dimensions-grid">
        <div class="scope-dim-box">
          <div class="scope-dim-label">{{ t('overview.scopePlatforms') }}</div>
          <div class="scope-dim-content">
            <a-tag v-if="dataScope?.mode === 'all'" color="success">
              {{ t('overview.scopeUnrestricted') }}
            </a-tag>
            <template v-else-if="dataScope && dataScope.platform_ids.length > 0">
              <a-tag
                v-for="pid in dataScope.platform_ids"
                :key="pid"
                color="blue"
                class="mono-text"
              >
                {{ platformMap[pid] ? `${platformMap[pid].name} (#${pid})` : `#${pid}` }}
              </a-tag>
            </template>
            <span v-else class="scope-empty-text">{{ t('overview.scopeEmptyList') }}</span>
          </div>
        </div>

        <div class="scope-dim-box">
          <div class="scope-dim-label">{{ t('overview.scopeStores') }}</div>
          <div class="scope-dim-content">
            <a-tag v-if="dataScope?.mode === 'all'" color="success">
              {{ t('overview.scopeUnrestricted') }}
            </a-tag>
            <template v-else-if="dataScope && dataScope.store_ids.length > 0">
              <a-tag
                v-for="sid in dataScope.store_ids"
                :key="sid"
                color="cyan"
                class="mono-text"
              >
                {{ storeMap[sid] ? `${storeMap[sid].code} · ${storeMap[sid].name}` : `Store #${sid}` }}
              </a-tag>
            </template>
            <span v-else class="scope-empty-text">{{ t('overview.scopeEmptyList') }}</span>
          </div>
        </div>

        <div class="scope-dim-box">
          <div class="scope-dim-label">{{ t('overview.scopeAdAccounts') }}</div>
          <div class="scope-dim-content">
            <a-tag v-if="dataScope?.mode === 'all'" color="success">
              {{ t('overview.scopeUnrestricted') }}
            </a-tag>
            <template v-else-if="dataScope && dataScope.ad_account_ids.length > 0">
              <a-tag
                v-for="aid in dataScope.ad_account_ids"
                :key="aid"
                color="geekblue"
                class="mono-text"
              >
                {{
                  adAccountMap[aid]
                    ? `${adAccountMap[aid].external_id} · ${adAccountMap[aid].name}`
                    : `AdAccount #${aid}`
                }}
              </a-tag>
            </template>
            <span v-else class="scope-empty-text">{{ t('overview.scopeEmptyList') }}</span>
          </div>
        </div>

        <div class="scope-dim-box">
          <div class="scope-dim-label">
            {{ t('overview.scopeSkus') }} / {{ t('overview.scopeCampaigns') }}
          </div>
          <div class="scope-dim-content">
            <template v-if="dataScope && (dataScope.sku_list.length > 0 || dataScope.campaign_ids.length > 0)">
              <a-tag v-for="sku in dataScope.sku_list" :key="`sku-${sku}`" class="mono-text">
                SKU: {{ sku }}
              </a-tag>
              <a-tag
                v-for="cid in dataScope.campaign_ids"
                :key="`cmp-${cid}`"
                class="mono-text"
              >
                Campaign #{{ cid }}
              </a-tag>
            </template>
            <span v-else class="scope-empty-text">{{ t('overview.scopeUnrestricted') }}</span>
          </div>
        </div>
      </div>
    </div>

    <!-- Quick Navigation to Authorized Modules -->
    <div class="b2b-card shortcuts-panel">
      <div class="shortcuts-header">
        <div>
          <h2 class="section-heading">
            <TeamOutlined class="card-title-icon" />
            {{ t('overview.quickNavTitle') }}
          </h2>
          <p class="section-subheading">{{ t('overview.quickNavSubtitle') }}</p>
        </div>
      </div>

      <div v-if="groupedShortcuts.length === 0" class="shortcuts-empty">
        <a-empty :description="t('overview.quickNavEmpty')" />
      </div>

      <div v-else class="shortcut-groups">
        <div v-for="group in groupedShortcuts" :key="group.key" class="shortcut-group">
          <div class="shortcut-group-title">{{ group.title }}</div>
          <div class="shortcut-cards-grid">
            <button
              v-for="item in group.items"
              :key="item.id"
              type="button"
              class="shortcut-card"
              @click="router.push(item.path)"
            >
              <div class="shortcut-card-top">
                <span class="shortcut-icon-wrap">
                  <component :is="resolveShortcutIcon(item.name)" />
                </span>
                <ArrowRightOutlined class="shortcut-arrow" />
              </div>
              <div class="shortcut-label">{{ item.label }}</div>
              <div class="shortcut-path mono-text">{{ item.path }}</div>
            </button>
          </div>
        </div>
      </div>
    </div>

    <a-drawer
      v-model:open="permissionsDrawerOpen"
      :title="t('overview.permissionsDrawerTitle')"
      :width="440"
    >
      <div class="drawer-perm-list">
        <a-tag
          v-for="perm in authStore.permissions"
          :key="perm"
          color="blue"
          class="mono-text perm-drawer-tag"
        >
          {{ perm }}
        </a-tag>
        <a-empty v-if="authStore.permissions.length === 0" :description="t('common.noData')" />
      </div>
    </a-drawer>
  </section>
</template>

<style scoped>
.overview-header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.scope-header-tag {
  margin: 0;
  font-weight: 600;
}

.overview-cards-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 14px;
}

.info-card {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.info-card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.info-card-title {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.card-title-icon {
  color: var(--accent-primary);
}

.identity-main {
  padding-bottom: 8px;
  border-bottom: 1px solid var(--border-subtle);
}

.identity-name {
  font-size: 16px;
  font-weight: 700;
  color: var(--text-primary);
}

.identity-email {
  font-size: 12px;
  color: var(--text-secondary);
  margin-top: 2px;
}

.kv-list {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.kv-item {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
  font-size: 12px;
}

.kv-item dt {
  color: var(--text-muted);
  flex-shrink: 0;
}

.kv-item dd {
  margin: 0;
  color: var(--text-primary);
  text-align: right;
}

.tags-wrap {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 4px;
}

.quick-tenant-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.rbac-stats-row {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.rbac-stat-box {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.rbac-stat-value {
  font-size: 20px;
  font-weight: 700;
  color: var(--accent-primary);
  line-height: 1.2;
}

.rbac-stat-label {
  font-size: 11px;
  color: var(--text-secondary);
  margin-top: 4px;
}

.rbac-preview-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.scope-panel {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.scope-badges {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.scope-dimensions-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
}

.scope-dim-box {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.scope-dim-label {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
}

.scope-dim-content {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  align-items: center;
}

.scope-empty-text {
  font-size: 12px;
  color: var(--text-muted);
}

.shortcuts-panel {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.section-heading {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: var(--text-primary);
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.section-subheading {
  margin: 2px 0 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.shortcut-groups {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.shortcut-group-title {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--text-muted);
  margin-bottom: 8px;
}

.shortcut-cards-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
}

.shortcut-card {
  padding: 12px 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  text-align: left;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  gap: 6px;
  transition: all 0.15s ease;
}

.shortcut-card:hover {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
  transform: translateY(-1px);
}

.shortcut-card-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.shortcut-icon-wrap {
  width: 28px;
  height: 28px;
  border-radius: 6px;
  background-color: var(--bg-surface);
  border: 1px solid var(--border-subtle);
  color: var(--accent-primary);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 14px;
}

.shortcut-arrow {
  font-size: 12px;
  color: var(--text-muted);
}

.shortcut-label {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.shortcut-path {
  font-size: 11px;
  color: var(--text-muted);
}

.drawer-perm-list {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.perm-drawer-tag {
  margin: 0;
}

@media (max-width: 1120px) {
  .overview-cards-grid {
    grid-template-columns: 1fr;
  }

  .scope-dimensions-grid,
  .shortcut-cards-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 640px) {
  .scope-dimensions-grid,
  .shortcut-cards-grid {
    grid-template-columns: 1fr;
  }
}
</style>
