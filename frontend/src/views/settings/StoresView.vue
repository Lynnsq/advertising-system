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
import {
  createStore,
  deleteStore,
  fetchPlatforms,
  fetchStores,
  updateStore,
} from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdPlatformItem, StoreItem, StoreUpsertPayload } from '@/types/phase1';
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
const stores = ref<StoreItem[]>([]);
const platforms = ref<AdPlatformItem[]>([]);
const total = ref(0);

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);

const filters = reactive<{
  keyword: string;
  platform_id: number | undefined;
  marketplace: string | undefined;
  seller_type: string | undefined;
  status: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  platform_id: undefined,
  marketplace: undefined,
  seller_type: undefined,
  status: undefined,
  page: 1,
  per_page: 20,
});

const drawerOpen = ref(false);
const editingRecord = ref<StoreItem | null>(null);
const formRef = ref<FormInstance>();

const formState = reactive<{
  platform_id: number | undefined;
  code: string;
  name: string;
  marketplace: string;
  seller_type: string;
  seller_id: string;
  currency: string;
  timezone: string;
  status: string;
}>({
  platform_id: undefined,
  code: '',
  name: '',
  marketplace: 'US',
  seller_type: '3p_seller',
  seller_id: '',
  currency: 'USD',
  timezone: 'America/Los_Angeles',
  status: 'active',
});

const isEditMode = computed(() => editingRecord.value !== null);

const platformMap = computed<Record<number, AdPlatformItem>>(() => {
  const map: Record<number, AdPlatformItem> = {};
  for (const item of platforms.value) {
    map[item.id] = item;
  }
  return map;
});

const platformOptions = computed(() =>
  platforms.value.map((p) => ({
    value: p.id,
    label: `${p.name} (${p.code})`,
  })),
);

const marketplaceOptions = computed(() =>
  MARKETPLACE_OPTIONS.map((mp) => ({
    value: mp,
    label: mp,
  })),
);

const sellerTypeOptions = computed(() => [
  { value: '3p_seller', label: t('settings.stores.seller3p') },
  { value: '1p_supplier', label: t('settings.stores.seller1p') },
]);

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

const columns = computed<TableColumnsType<StoreItem>>(() => {
  const base: TableColumnsType<StoreItem> = [
    {
      title: t('settings.stores.code'),
      dataIndex: 'code',
      key: 'code',
      width: 150,
    },
    {
      title: t('settings.stores.name'),
      dataIndex: 'name',
      key: 'name',
      width: 190,
    },
    {
      title: t('settings.stores.platform'),
      dataIndex: 'platform_name',
      key: 'platform_name',
      width: 150,
    },
    {
      title: t('settings.stores.marketplace'),
      dataIndex: 'marketplace',
      key: 'marketplace',
      width: 100,
    },
    {
      title: t('settings.stores.sellerType'),
      dataIndex: 'seller_type',
      key: 'seller_type',
      width: 180,
    },
    {
      title: t('settings.stores.sellerId'),
      dataIndex: 'seller_id',
      key: 'seller_id',
      width: 150,
    },
    {
      title: t('settings.stores.currency'),
      dataIndex: 'currency',
      key: 'currency',
      width: 90,
    },
    {
      title: t('settings.stores.timezone'),
      dataIndex: 'timezone',
      key: 'timezone',
      width: 170,
    },
    {
      title: t('common.status'),
      dataIndex: 'status',
      key: 'status',
      width: 100,
    },
    {
      title: t('common.updatedAt'),
      dataIndex: 'updated_at',
      key: 'updated_at',
      width: 170,
    },
  ];

  if (authStore.hasPermission('settings.stores.manage')) {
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
    { required: true, message: t('settings.stores.platform'), trigger: 'change' },
  ],
  code: [{ required: true, message: t('settings.stores.codePlaceholder'), trigger: 'blur' }],
  name: [{ required: true, message: t('settings.stores.namePlaceholder'), trigger: 'blur' }],
  marketplace: [
    { required: true, message: t('settings.stores.marketplace'), trigger: 'change' },
  ],
  seller_type: [
    { required: true, message: t('settings.stores.sellerType'), trigger: 'change' },
  ],
  currency: [{ required: true, message: t('settings.stores.currency'), trigger: 'change' }],
  timezone: [{ required: true, message: t('settings.stores.timezone'), trigger: 'change' }],
}));

function asStore(record: unknown): StoreItem {
  return record as StoreItem;
}

function resolvePlatformName(record: StoreItem): string {
  return record.platform_name || platformMap.value[record.platform_id]?.name || `#${record.platform_id}`;
}

function handleMarketplaceChange(mp: unknown): void {
  if (isEditMode.value || typeof mp !== 'string') {
    return;
  }
  if (mp === 'US') {
    formState.currency = 'USD';
    formState.timezone = 'America/Los_Angeles';
  } else if (mp === 'CA') {
    formState.currency = 'CAD';
    formState.timezone = 'America/New_York';
  } else if (mp === 'MX') {
    formState.currency = 'MXN';
    formState.timezone = 'America/Los_Angeles';
  }
}

async function loadPlatformsList(): Promise<void> {
  try {
    platforms.value = await fetchPlatforms();
  } catch {
    platforms.value = [];
  }
}

async function loadStores(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchStores({
      page: filters.page,
      per_page: filters.per_page,
      keyword: filters.keyword.trim() || undefined,
      platform_id: filters.platform_id,
      marketplace: filters.marketplace,
      seller_type: filters.seller_type,
      status: filters.status,
    });
    stores.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadStores();
}

function handleReset(): void {
  filters.keyword = '';
  filters.platform_id = undefined;
  filters.marketplace = undefined;
  filters.seller_type = undefined;
  filters.status = undefined;
  filters.page = 1;
  void loadStores();
}

function handleTableChange(pagination: TablePaginationConfig): void {
  filters.page = pagination.current ?? 1;
  filters.per_page = pagination.pageSize ?? 20;
  void loadStores();
}

function openCreateDrawer(): void {
  editingRecord.value = null;
  formState.platform_id = platforms.value.find((p) => p.is_enabled)?.id ?? platforms.value[0]?.id;
  formState.code = '';
  formState.name = '';
  formState.marketplace = 'US';
  formState.seller_type = '3p_seller';
  formState.seller_id = '';
  formState.currency = 'USD';
  formState.timezone = 'America/Los_Angeles';
  formState.status = 'active';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: StoreItem): void {
  editingRecord.value = record;
  formState.platform_id = record.platform_id;
  formState.code = record.code;
  formState.name = record.name;
  formState.marketplace = record.marketplace;
  formState.seller_type = record.seller_type;
  formState.seller_id = record.seller_id ?? '';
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
  if (!formState.platform_id) {
    return;
  }

  saving.value = true;
  try {
    const payload: StoreUpsertPayload = {
      platform_id: formState.platform_id,
      code: formState.code.trim(),
      name: formState.name.trim(),
      marketplace: formState.marketplace,
      seller_type: formState.seller_type,
      seller_id: formState.seller_id.trim() || null,
      currency: formState.currency,
      timezone: formState.timezone,
      status: formState.status,
    };

    if (editingRecord.value) {
      await updateStore(editingRecord.value.id, payload);
      message.success(t('common.updateSuccess'));
    } else {
      await createStore(payload);
      message.success(t('common.createSuccess'));
    }

    drawerOpen.value = false;
    await loadStores();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: StoreItem): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteStore(record.id);
    message.success(t('common.deleteSuccess'));
    if (stores.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadStores();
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
  await loadPlatformsList();
  await loadStores();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('settings.stores.title') }}</h1>
        <p class="page-header-subtitle">{{ t('settings.stores.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button
          size="small"
          :disabled="requiresTenantSelection"
          :loading="loading"
          @click="loadStores"
        >
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <a-button
          v-permission="'settings.stores.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('settings.stores.create') }}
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
            ? '当前处于平台全局视角，请先选择一个租户工作区以管理其店铺数据。'
            : 'You are in Platform Scope. Select a tenant workspace below to manage its stores.'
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
            :placeholder="t('settings.stores.platform')"
            allow-clear
            size="small"
            class="filter-select"
          />
          <a-select
            v-model:value="filters.marketplace"
            :options="marketplaceOptions"
            :placeholder="t('settings.stores.marketplace')"
            allow-clear
            size="small"
            class="filter-select-sm"
          />
          <a-select
            v-model:value="filters.seller_type"
            :options="sellerTypeOptions"
            :placeholder="t('settings.stores.sellerType')"
            allow-clear
            size="small"
            class="filter-select"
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
          :data-source="stores"
          :loading="loading"
          :pagination="paginationConfig"
          row-key="id"
          size="small"
          :scroll="{ x: 1320 }"
          @change="handleTableChange"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'code'">
              <span class="mono-text code-cell">{{ asStore(record).code }}</span>
            </template>

            <template v-else-if="column.key === 'platform_name'">
              {{ resolvePlatformName(asStore(record)) }}
            </template>

            <template v-else-if="column.key === 'marketplace'">
              <a-tag color="geekblue" class="mono-text">
                {{ asStore(record).marketplace }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'seller_type'">
              <a-tag :color="asStore(record).seller_type === '3p_seller' ? 'blue' : 'purple'">
                {{
                  asStore(record).seller_type === '3p_seller'
                    ? t('settings.stores.seller3p')
                    : t('settings.stores.seller1p')
                }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'seller_id'">
              <span class="mono-text">{{ asStore(record).seller_id || '--' }}</span>
            </template>

            <template v-else-if="column.key === 'currency'">
              <span class="mono-text">{{ asStore(record).currency }}</span>
            </template>

            <template v-else-if="column.key === 'timezone'">
              <span class="mono-text">{{ asStore(record).timezone }}</span>
            </template>

            <template v-else-if="column.key === 'status'">
              <a-tag :color="asStore(record).status === 'active' ? 'success' : 'default'">
                {{ asStore(record).status === 'active' ? t('common.active') : t('common.inactive') }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'updated_at'">
              <span class="tabular-nums">
                {{ formatDateTime(asStore(record).updated_at, appStore.timezone) }}
              </span>
            </template>

            <template v-else-if="column.key === 'actions'">
              <div v-permission="'settings.stores.manage'" class="row-actions">
                <a-button type="link" size="small" @click="openEditDrawer(asStore(record))">
                  <template #icon><EditOutlined /></template>
                  {{ t('common.edit') }}
                </a-button>

                <a-popconfirm
                  :title="t('common.confirmDelete', { name: asStore(record).name })"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  @confirm="handleDelete(asStore(record))"
                >
                  <a-button
                    type="link"
                    size="small"
                    danger
                    :loading="deletingId === asStore(record).id"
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
      :title="isEditMode ? t('settings.stores.edit') : t('settings.stores.create')"
      :width="500"
      :destroy-on-close="true"
    >
      <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
        <a-form-item :label="t('settings.stores.platform')" name="platform_id">
          <a-select
            v-model:value="formState.platform_id"
            :options="platformOptions"
            :disabled="isEditMode"
          />
        </a-form-item>

        <a-form-item :label="t('settings.stores.code')" name="code">
          <a-input
            v-model:value="formState.code"
            :placeholder="t('settings.stores.codePlaceholder')"
            :disabled="isEditMode"
            class="mono-text"
          />
        </a-form-item>

        <a-form-item :label="t('settings.stores.name')" name="name">
          <a-input
            v-model:value="formState.name"
            :placeholder="t('settings.stores.namePlaceholder')"
          />
        </a-form-item>

        <div class="form-grid-2">
          <a-form-item :label="t('settings.stores.marketplace')" name="marketplace">
            <a-select
              v-model:value="formState.marketplace"
              :options="marketplaceOptions"
              @change="handleMarketplaceChange"
            />
          </a-form-item>

          <a-form-item :label="t('settings.stores.sellerType')" name="seller_type">
            <a-select v-model:value="formState.seller_type" :options="sellerTypeOptions" />
          </a-form-item>
        </div>

        <a-form-item :label="t('settings.stores.sellerId')" name="seller_id">
          <a-input v-model:value="formState.seller_id" class="mono-text" />
        </a-form-item>

        <div class="form-grid-2">
          <a-form-item :label="t('settings.stores.currency')" name="currency">
            <a-select v-model:value="formState.currency" :options="currencyOptions" show-search />
          </a-form-item>

          <a-form-item :label="t('common.status')" name="status">
            <a-select v-model:value="formState.status" :options="statusOptions" />
          </a-form-item>
        </div>

        <a-form-item :label="t('settings.stores.timezone')" name="timezone">
          <a-select v-model:value="formState.timezone" :options="timezoneOptions" />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'settings.stores.manage'"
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
  width: 200px;
}

.filter-select {
  width: 170px;
}

.filter-select-sm {
  width: 120px;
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

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
