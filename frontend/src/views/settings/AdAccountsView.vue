<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message, type TableColumnsType, type TablePaginationConfig } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import {
  DeleteOutlined,
  EditOutlined,
  PlusOutlined,
  ReloadOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import { fetchUsers } from '@/api/iam';
import {
  createAdAccount,
  deleteAdAccount,
  fetchAdAccounts,
  fetchCredentials,
  fetchPlatforms,
  fetchStores,
  updateAdAccount,
} from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type {
  AdAccountItem,
  AdAccountUpsertPayload,
  AdPlatformItem,
  PlatformCredentialItem,
  StoreItem,
  UserProfile,
} from '@/types/phase1';
import { formatDateTime, TIMEZONE_OPTIONS } from '@/utils/dayjs';

const MARKETPLACE_OPTIONS = ['US', 'CA', 'MX'] as const;
const CURRENCY_OPTIONS = ['USD', 'CAD', 'MXN', 'EUR', 'GBP', 'CNY'] as const;

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const saving = ref(false);
const deletingId = ref<number | null>(null);

const accounts = ref<AdAccountItem[]>([]);
const platforms = ref<AdPlatformItem[]>([]);
const stores = ref<StoreItem[]>([]);
const credentials = ref<PlatformCredentialItem[]>([]);
const users = ref<UserProfile[]>([]);
const total = ref(0);

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);

const filters = reactive<{
  keyword: string;
  platform_id: number | undefined;
  store_id: number | undefined;
  account_type: string | undefined;
  marketplace: string | undefined;
  brand: string;
  status: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  platform_id: undefined,
  store_id: undefined,
  account_type: undefined,
  marketplace: undefined,
  brand: '',
  status: undefined,
  page: 1,
  per_page: 20,
});

const drawerOpen = ref(false);
const editingRecord = ref<AdAccountItem | null>(null);
const formRef = ref<FormInstance>();

const formState = reactive<{
  platform_id: number | undefined;
  store_id: number | undefined;
  credential_id: number | undefined;
  external_id: string;
  name: string;
  account_type: string;
  brand: string;
  product_line: string;
  owner_user_id: number | undefined;
  marketplace: string;
  currency: string;
  timezone: string;
  status: string;
}>({
  platform_id: undefined,
  store_id: undefined,
  credential_id: undefined,
  external_id: '',
  name: '',
  account_type: '3p_seller',
  brand: '',
  product_line: '',
  owner_user_id: undefined,
  marketplace: 'US',
  currency: 'USD',
  timezone: 'America/Los_Angeles',
  status: 'active',
});

const isEditMode = computed(() => editingRecord.value !== null);

const platformOptions = computed(() =>
  platforms.value.map((p) => ({
    value: p.id,
    label: `${p.name} (${p.code})`,
  })),
);

const filterStoreOptions = computed(() =>
  stores.value
    .filter((s) => !filters.platform_id || s.platform_id === filters.platform_id)
    .map((s) => ({
      value: s.id,
      label: `${s.code} · ${s.name}`,
    })),
);

const formStoreOptions = computed(() => {
  const list = stores.value
    .filter((s) => !formState.platform_id || s.platform_id === formState.platform_id)
    .map((s) => ({
      value: s.id,
      label: `${s.code} · ${s.name}`,
    }));
  if (
    editingRecord.value &&
    editingRecord.value.store_id &&
    !list.some((item) => item.value === editingRecord.value?.store_id)
  ) {
    list.unshift({
      value: editingRecord.value.store_id,
      label: editingRecord.value.store_name || `Store #${editingRecord.value.store_id}`,
    });
  }
  return list;
});

const formCredentialOptions = computed(() => {
  const list = credentials.value
    .filter((c) => !formState.platform_id || c.platform_id === formState.platform_id)
    .map((c) => ({
      value: c.id,
      label: `${c.name} (${c.status})`,
    }));
  if (
    editingRecord.value &&
    editingRecord.value.credential_id &&
    !list.some((item) => item.value === editingRecord.value?.credential_id)
  ) {
    list.unshift({
      value: editingRecord.value.credential_id,
      label:
        editingRecord.value.credential_name ||
        `Credential #${editingRecord.value.credential_id}`,
    });
  }
  return list;
});

const userOptions = computed(() => {
  const list = users.value.map((u) => ({
    value: u.id,
    label: `${u.name} (${u.email})`,
  }));
  if (
    editingRecord.value &&
    editingRecord.value.owner_user_id &&
    !list.some((item) => item.value === editingRecord.value?.owner_user_id)
  ) {
    list.unshift({
      value: editingRecord.value.owner_user_id,
      label:
        editingRecord.value.owner_name || `User #${editingRecord.value.owner_user_id}`,
    });
  }
  return list;
});

const accountTypeOptions = computed(() => [
  { value: '3p_seller', label: t('settings.stores.seller3p') },
  { value: '1p_supplier', label: t('settings.stores.seller1p') },
]);

const marketplaceOptions = computed(() =>
  MARKETPLACE_OPTIONS.map((mp) => ({
    value: mp,
    label: mp,
  })),
);

const currencyOptions = computed(() =>
  CURRENCY_OPTIONS.map((c) => ({
    value: c,
    label: c,
  })),
);

const timezoneOptions = computed(() =>
  TIMEZONE_OPTIONS.map((item) => ({
    value: item.value,
    label: appStore.locale === 'zh-CN' ? item.labelZh : item.labelEn,
  })),
);

const statusOptions = computed(() => [
  { value: 'active', label: t('common.active') },
  { value: 'paused', label: t('common.suspended') },
  { value: 'inactive', label: t('common.inactive') },
]);

const paginationConfig = computed<TablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (count: number) => t('common.total', { total: count }),
}));

const columns = computed<TableColumnsType<AdAccountItem>>(() => {
  const base: TableColumnsType<AdAccountItem> = [
    {
      title: t('settings.adAccounts.externalId'),
      dataIndex: 'external_id',
      key: 'external_id',
      width: 150,
    },
    {
      title: t('settings.adAccounts.name'),
      dataIndex: 'name',
      key: 'name',
      width: 180,
    },
    {
      title: t('settings.adAccounts.accountType'),
      dataIndex: 'account_type',
      key: 'account_type',
      width: 170,
    },
    {
      title: t('settings.adAccounts.store'),
      dataIndex: 'store_name',
      key: 'store_name',
      width: 170,
    },
    {
      title: t('settings.adAccounts.brand'),
      dataIndex: 'brand',
      key: 'brand',
      width: 130,
    },
    {
      title: t('settings.adAccounts.productLine'),
      dataIndex: 'product_line',
      key: 'product_line',
      width: 150,
    },
    {
      title: t('settings.adAccounts.owner'),
      dataIndex: 'owner_name',
      key: 'owner_name',
      width: 140,
    },
    {
      title: t('settings.adAccounts.marketplace'),
      dataIndex: 'marketplace',
      key: 'marketplace',
      width: 90,
    },
    {
      title: t('settings.adAccounts.currency'),
      dataIndex: 'currency',
      key: 'currency',
      width: 90,
    },
    {
      title: t('common.status'),
      dataIndex: 'status',
      key: 'status',
      width: 100,
    },
    {
      title: t('settings.adAccounts.syncStatus'),
      dataIndex: 'sync_status',
      key: 'sync_status',
      width: 110,
    },
    {
      title: t('settings.adAccounts.lastSyncedAt'),
      dataIndex: 'last_synced_at',
      key: 'last_synced_at',
      width: 170,
    },
  ];

  if (authStore.hasPermission('settings.ad_accounts.manage')) {
    base.push({
      title: t('common.actions'),
      key: 'actions',
      width: 150,
      fixed: 'right',
    });
  }

  return base;
});

const formRules = computed<Record<string, Rule[]>>(() => ({
  platform_id: [
    { required: true, message: t('settings.adAccounts.platform'), trigger: 'change' },
  ],
  store_id: [{ required: true, message: t('settings.adAccounts.store'), trigger: 'change' }],
  external_id: [
    { required: true, message: t('settings.adAccounts.externalIdPlaceholder'), trigger: 'blur' },
  ],
  name: [
    { required: true, message: t('settings.adAccounts.namePlaceholder'), trigger: 'blur' },
  ],
  account_type: [
    { required: true, message: t('settings.adAccounts.accountType'), trigger: 'change' },
  ],
  marketplace: [
    { required: true, message: t('settings.adAccounts.marketplace'), trigger: 'change' },
  ],
  currency: [
    { required: true, message: t('settings.adAccounts.currency'), trigger: 'change' },
  ],
  timezone: [
    { required: true, message: t('settings.adAccounts.timezone'), trigger: 'change' },
  ],
}));

function asAccount(record: unknown): AdAccountItem {
  return record as AdAccountItem;
}

function resolveStatusColor(status: string): string {
  switch (status) {
    case 'active':
      return 'success';
    case 'paused':
      return 'warning';
    default:
      return 'default';
  }
}

function resolveStatusLabel(status: string): string {
  switch (status) {
    case 'active':
      return t('common.active');
    case 'paused':
      return t('common.suspended');
    case 'inactive':
      return t('common.inactive');
    default:
      return status;
  }
}

function resolveSyncStatusColor(syncStatus: string): string {
  switch (syncStatus) {
    case 'synced':
      return 'success';
    case 'pending':
    case 'syncing':
      return 'processing';
    case 'failed':
      return 'error';
    default:
      return 'default';
  }
}

function handleStoreSelect(storeId: unknown): void {
  if (isEditMode.value || typeof storeId !== 'number') {
    return;
  }
  const matched = stores.value.find((s) => s.id === storeId);
  if (!matched) {
    return;
  }
  formState.platform_id = matched.platform_id;
  formState.account_type = matched.seller_type;
  formState.marketplace = matched.marketplace;
  formState.currency = matched.currency;
  formState.timezone = matched.timezone;
}

async function loadReferenceData(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  const [platformsRes, storesRes, credentialsRes, usersRes] = await Promise.allSettled([
    fetchPlatforms(),
    authStore.hasPermission('settings.stores.view')
      ? fetchStores({ per_page: 200 })
      : Promise.resolve({
          items: [],
          pagination: { current_page: 1, per_page: 200, total: 0, last_page: 1 },
        }),
    authStore.hasPermission('settings.credentials.view')
      ? fetchCredentials({ per_page: 200 })
      : Promise.resolve({
          items: [],
          pagination: { current_page: 1, per_page: 200, total: 0, last_page: 1 },
        }),
    authStore.hasPermission('iam.users.view')
      ? fetchUsers({ per_page: 200 })
      : Promise.resolve({
          items: [],
          pagination: { current_page: 1, per_page: 200, total: 0, last_page: 1 },
        }),
  ]);

  if (platformsRes.status === 'fulfilled') {
    platforms.value = platformsRes.value;
  }
  if (storesRes.status === 'fulfilled') {
    stores.value = storesRes.value.items;
  }
  if (credentialsRes.status === 'fulfilled') {
    credentials.value = credentialsRes.value.items;
  }
  if (usersRes.status === 'fulfilled') {
    users.value = usersRes.value.items;
  }
}

async function loadAdAccounts(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchAdAccounts({
      page: filters.page,
      per_page: filters.per_page,
      keyword: filters.keyword.trim() || undefined,
      platform_id: filters.platform_id,
      store_id: filters.store_id,
      account_type: filters.account_type,
      marketplace: filters.marketplace,
      brand: filters.brand.trim() || undefined,
      status: filters.status,
    });
    accounts.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadAdAccounts();
}

function handleReset(): void {
  filters.keyword = '';
  filters.platform_id = undefined;
  filters.store_id = undefined;
  filters.account_type = undefined;
  filters.marketplace = undefined;
  filters.brand = '';
  filters.status = undefined;
  filters.page = 1;
  void loadAdAccounts();
}

function handleTableChange(pagination: TablePaginationConfig): void {
  filters.page = pagination.current ?? 1;
  filters.per_page = pagination.pageSize ?? 20;
  void loadAdAccounts();
}

function openCreateDrawer(): void {
  editingRecord.value = null;
  const defaultStore = stores.value[0];
  formState.platform_id =
    defaultStore?.platform_id ??
    platforms.value.find((p) => p.is_enabled)?.id ??
    platforms.value[0]?.id;
  formState.store_id = defaultStore?.id;
  formState.credential_id = credentials.value.find((c) => c.status === 'active')?.id;
  formState.external_id = '';
  formState.name = '';
  formState.account_type = defaultStore?.seller_type ?? '3p_seller';
  formState.brand = '';
  formState.product_line = '';
  formState.owner_user_id = undefined;
  formState.marketplace = defaultStore?.marketplace ?? 'US';
  formState.currency = defaultStore?.currency ?? 'USD';
  formState.timezone = defaultStore?.timezone ?? 'America/Los_Angeles';
  formState.status = 'active';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: AdAccountItem): void {
  editingRecord.value = record;
  formState.platform_id = record.platform_id;
  formState.store_id = record.store_id;
  formState.credential_id = record.credential_id ?? undefined;
  formState.external_id = record.external_id;
  formState.name = record.name;
  formState.account_type = record.account_type;
  formState.brand = record.brand ?? '';
  formState.product_line = record.product_line ?? '';
  formState.owner_user_id = record.owner_user_id ?? undefined;
  formState.marketplace = record.marketplace;
  formState.currency = record.currency;
  formState.timezone = record.timezone;
  formState.status = record.status;
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

async function handleSave(): Promise<void> {
  if (saving.value) {
    return;
  }
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }
  if (!formState.platform_id || !formState.store_id) {
    return;
  }

  saving.value = true;
  try {
    const payload: AdAccountUpsertPayload = {
      platform_id: formState.platform_id,
      store_id: formState.store_id,
      credential_id: formState.credential_id ?? null,
      external_id: formState.external_id.trim(),
      name: formState.name.trim(),
      account_type: formState.account_type,
      brand: formState.brand.trim() || null,
      product_line: formState.product_line.trim() || null,
      owner_user_id: formState.owner_user_id ?? null,
      marketplace: formState.marketplace,
      currency: formState.currency,
      timezone: formState.timezone,
      status: formState.status,
    };

    if (editingRecord.value) {
      await updateAdAccount(editingRecord.value.id, payload);
      message.success(t('common.updateSuccess'));
    } else {
      await createAdAccount(payload);
      message.success(t('common.createSuccess'));
    }

    drawerOpen.value = false;
    await loadAdAccounts();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: AdAccountItem): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteAdAccount(record.id);
    message.success(t('common.deleteSuccess'));
    if (accounts.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadAdAccounts();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

onMounted(async () => {
  await loadReferenceData();
  await loadAdAccounts();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('settings.adAccounts.title') }}</h1>
        <p class="page-header-subtitle">{{ t('settings.adAccounts.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button
          size="small"
          :disabled="requiresTenantSelection"
          :loading="loading"
          @click="loadAdAccounts"
        >
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <a-button
          v-permission="'settings.ad_accounts.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('settings.adAccounts.create') }}
        </a-button>
      </div>
    </div>

    <div v-if="requiresTenantSelection" class="b2b-card tenant-required-card">
      <a-alert
        type="info"
        show-icon
        :message="t('layout.tenantSwitcher')"
        :description="
          appStore.locale === 'zh-CN'
            ? '当前处于平台全局视角，请先选择一个租户工作区以管理其广告账号。'
            : 'You are in Platform Scope. Select a tenant workspace below to manage its ad accounts.'
        "
      />
      <div v-if="authStore.availableTenants.length > 0" class="quick-tenants-row">
        <a-button
          v-for="tenant in authStore.availableTenants"
          :key="tenant.id"
          size="small"
          type="primary"
          ghost
          :loading="authStore.switchingTenant"
          @click="handleSwitchTenant(tenant.id)"
        >
          {{ tenant.name }} ({{ tenant.code }})
        </a-button>
      </div>
    </div>

    <template v-else>
      <div class="b2b-card filter-toolbar">
        <div class="filter-controls">
          <a-input
            v-model:value="filters.keyword"
            :placeholder="t('common.keywordPlaceholder')"
            allow-clear
            size="small"
            class="filter-input"
            @press-enter="handleSearch"
          />
          <a-select
            v-model:value="filters.platform_id"
            :options="platformOptions"
            :placeholder="t('settings.adAccounts.platform')"
            allow-clear
            size="small"
            class="filter-select"
          />
          <a-select
            v-model:value="filters.store_id"
            :options="filterStoreOptions"
            :placeholder="t('settings.adAccounts.store')"
            allow-clear
            size="small"
            class="filter-select"
          />
          <a-select
            v-model:value="filters.account_type"
            :options="accountTypeOptions"
            :placeholder="t('settings.adAccounts.accountType')"
            allow-clear
            size="small"
            class="filter-select"
          />
          <a-select
            v-model:value="filters.marketplace"
            :options="marketplaceOptions"
            :placeholder="t('settings.adAccounts.marketplace')"
            allow-clear
            size="small"
            class="filter-select-sm"
          />
          <a-input
            v-model:value="filters.brand"
            :placeholder="t('settings.adAccounts.brand')"
            allow-clear
            size="small"
            class="filter-input-sm"
            @press-enter="handleSearch"
          />
          <a-select
            v-model:value="filters.status"
            :options="statusOptions"
            :placeholder="t('common.status')"
            allow-clear
            size="small"
            class="filter-select-sm"
          />
        </div>

        <div class="filter-actions">
          <a-button type="primary" size="small" @click="handleSearch">
            <template #icon><SearchOutlined /></template>
            {{ t('common.search') }}
          </a-button>
          <a-button size="small" @click="handleReset">
            {{ t('common.reset') }}
          </a-button>
        </div>
      </div>

      <div class="b2b-card table-card">
        <a-table
          :columns="columns"
          :data-source="accounts"
          :loading="loading"
          :pagination="paginationConfig"
          row-key="id"
          size="small"
          :scroll="{ x: 1680 }"
          @change="handleTableChange"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'external_id'">
              <span class="mono-text code-cell">{{ asAccount(record).external_id }}</span>
            </template>

            <template v-else-if="column.key === 'account_type'">
              <a-tag :color="asAccount(record).account_type === '3p_seller' ? 'blue' : 'purple'">
                {{
                  asAccount(record).account_type === '3p_seller'
                    ? t('settings.stores.seller3p')
                    : t('settings.stores.seller1p')
                }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'store_name'">
              {{ asAccount(record).store_name || `#${asAccount(record).store_id}` }}
            </template>

            <template v-else-if="column.key === 'brand'">
              {{ asAccount(record).brand || '--' }}
            </template>

            <template v-else-if="column.key === 'product_line'">
              {{ asAccount(record).product_line || '--' }}
            </template>

            <template v-else-if="column.key === 'owner_name'">
              {{ asAccount(record).owner_name || '--' }}
            </template>

            <template v-else-if="column.key === 'marketplace'">
              <a-tag color="geekblue" class="mono-text">
                {{ asAccount(record).marketplace }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'currency'">
              <span class="mono-text">{{ asAccount(record).currency }}</span>
            </template>

            <template v-else-if="column.key === 'status'">
              <a-tag :color="resolveStatusColor(asAccount(record).status)">
                {{ resolveStatusLabel(asAccount(record).status) }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'sync_status'">
              <a-tag :color="resolveSyncStatusColor(asAccount(record).sync_status)" class="mono-text">
                {{ asAccount(record).sync_status }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'last_synced_at'">
              <span class="tabular-nums">
                {{ formatDateTime(asAccount(record).last_synced_at, appStore.timezone) }}
              </span>
            </template>

            <template v-else-if="column.key === 'actions'">
              <div v-permission="'settings.ad_accounts.manage'" class="row-actions">
                <a-button type="link" size="small" @click="openEditDrawer(asAccount(record))">
                  <template #icon><EditOutlined /></template>
                  {{ t('common.edit') }}
                </a-button>

                <a-popconfirm
                  :title="t('common.confirmDelete', { name: asAccount(record).name })"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  @confirm="handleDelete(asAccount(record))"
                >
                  <a-button
                    type="link"
                    size="small"
                    danger
                    :loading="deletingId === asAccount(record).id"
                  >
                    <template #icon><DeleteOutlined /></template>
                    {{ t('common.delete') }}
                  </a-button>
                </a-popconfirm>
              </div>
            </template>
          </template>
        </a-table>
      </div>
    </template>

    <a-drawer
      v-model:open="drawerOpen"
      :title="isEditMode ? t('settings.adAccounts.edit') : t('settings.adAccounts.create')"
      :width="560"
      :destroy-on-close="true"
    >
      <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
        <div class="form-grid-2">
          <a-form-item :label="t('settings.adAccounts.platform')" name="platform_id">
            <a-select
              v-model:value="formState.platform_id"
              :options="platformOptions"
              :disabled="isEditMode"
            />
          </a-form-item>

          <a-form-item :label="t('settings.adAccounts.store')" name="store_id">
            <a-select
              v-model:value="formState.store_id"
              :options="formStoreOptions"
              @change="handleStoreSelect"
            />
          </a-form-item>
        </div>

        <a-form-item :label="t('settings.adAccounts.credential')" name="credential_id">
          <a-select
            v-model:value="formState.credential_id"
            :options="formCredentialOptions"
            allow-clear
          />
        </a-form-item>

        <div class="form-grid-2">
          <a-form-item :label="t('settings.adAccounts.externalId')" name="external_id">
            <a-input
              v-model:value="formState.external_id"
              :placeholder="t('settings.adAccounts.externalIdPlaceholder')"
              :disabled="isEditMode"
              class="mono-text"
            />
          </a-form-item>

          <a-form-item :label="t('settings.adAccounts.accountType')" name="account_type">
            <a-select v-model:value="formState.account_type" :options="accountTypeOptions" />
          </a-form-item>
        </div>

        <a-form-item :label="t('settings.adAccounts.name')" name="name">
          <a-input
            v-model:value="formState.name"
            :placeholder="t('settings.adAccounts.namePlaceholder')"
          />
        </a-form-item>

        <div class="form-grid-2">
          <a-form-item :label="t('settings.adAccounts.brand')" name="brand">
            <a-input v-model:value="formState.brand" />
          </a-form-item>

          <a-form-item :label="t('settings.adAccounts.productLine')" name="product_line">
            <a-input v-model:value="formState.product_line" />
          </a-form-item>
        </div>

        <a-form-item :label="t('settings.adAccounts.owner')" name="owner_user_id">
          <a-select
            v-model:value="formState.owner_user_id"
            :options="userOptions"
            allow-clear
            show-search
            option-filter-prop="label"
          />
        </a-form-item>

        <div class="form-grid-3">
          <a-form-item :label="t('settings.adAccounts.marketplace')" name="marketplace">
            <a-select v-model:value="formState.marketplace" :options="marketplaceOptions" />
          </a-form-item>

          <a-form-item :label="t('settings.adAccounts.currency')" name="currency">
            <a-select v-model:value="formState.currency" :options="currencyOptions" show-search />
          </a-form-item>

          <a-form-item :label="t('common.status')" name="status">
            <a-select v-model:value="formState.status" :options="statusOptions" />
          </a-form-item>
        </div>

        <a-form-item :label="t('settings.adAccounts.timezone')" name="timezone">
          <a-select v-model:value="formState.timezone" :options="timezoneOptions" />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'settings.ad_accounts.manage'"
            type="primary"
            :loading="saving"
            @click="handleSave"
          >
            {{ t('common.save') }}
          </a-button>
        </div>
      </template>
    </a-drawer>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.tenant-required-card {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.quick-tenants-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.filter-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.filter-input {
  width: 190px;
}

.filter-input-sm {
  width: 130px;
}

.filter-select {
  width: 165px;
}

.filter-select-sm {
  width: 115px;
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.code-cell {
  font-weight: 600;
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.form-grid-3 {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
