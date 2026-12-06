<script setup lang="ts">
import { computed, h, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import type { Key, TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  DeleteOutlined,
  EditOutlined,
  PlusOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import {
  createAdItem,
  deleteAdItem,
  fetchAdGroups,
  fetchAdItems,
  fetchCampaigns,
  inlineUpdateAdItem,
  retryAdItemSync,
  updateAdItem,
} from '@/api/ads';
import { checkCatalogReadiness, fetchCatalogProducts } from '@/api/catalog';
import { extractApiError, newIdempotencyKey } from '@/api/http';
import { fetchAdAccounts } from '@/api/settings';
import { createExportTask } from '@/api/tasks';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import InlineEditableCell from '@/components/ProTable/InlineEditableCell.vue';
import ProTable from '@/components/ProTable/ProTable.vue';
import SyncStateBadge from '@/components/ProTable/SyncStateBadge.vue';
import RetailReadinessBadge from '@/components/RetailReadinessBadge/RetailReadinessBadge.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem } from '@/types/phase1';
import type {
  AdCampaignItem,
  AdGroupItem,
  AdItemListQuery,
  AdItemRecord,
  AttributionWindow,
  BatchMutationResponse,
  CatalogProductItem,
  DisplayCurrency,
  ExportFormat,
  ProTableColumn,
  ProTablePaginationConfig,
  ReadinessVerdict,
} from '@/types/phase2';
import BatchActionModal from './components/BatchActionModal.vue';

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const exporting = ref(false);
const saving = ref(false);
const deletingId = ref<number | null>(null);
const retryingIds = ref<Set<number>>(new Set());

const items = ref<AdItemRecord[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);
const campaigns = ref<AdCampaignItem[]>([]);
const adGroups = ref<AdGroupItem[]>([]);
const catalogProducts = ref<CatalogProductItem[]>([]);
const total = ref(0);
const selectedRowKeys = ref<Key[]>([]);

const drawerOpen = ref(false);
const editingItem = ref<AdItemRecord | null>(null);
const formRef = ref<FormInstance>();
const checkingReadiness = ref(false);
const checkedVerdict = ref<ReadinessVerdict | null>(null);
const batchModalOpen = ref(false);

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('ads.items.manage'));

const defaultCurrency = computed<DisplayCurrency>(() => {
  const cur = authStore.activeTenant?.default_currency;
  return cur === 'CAD' || cur === 'MXN' ? cur : 'USD';
});

const attributionWindow = ref<AttributionWindow>('14d');
const displayCurrency = ref<DisplayCurrency>(defaultCurrency.value);

const filters = reactive<{
  keyword: string;
  ad_account_id: number | undefined;
  campaign_id: number | undefined;
  ad_group_id: number | undefined;
  status: string | undefined;
  sync_state: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  ad_account_id: undefined,
  campaign_id: undefined,
  ad_group_id: undefined,
  status: undefined,
  sync_state: undefined,
  page: 1,
  per_page: 20,
});

const formState = reactive<{
  ad_group_id: number | undefined;
  catalog_product_id: number | undefined;
  bid: number | null;
  status: string;
}>({
  ad_group_id: undefined,
  catalog_product_id: undefined,
  bid: 0.5,
  status: 'enabled',
});

const accountOptions = computed(() =>
  adAccounts.value.map((a) => ({ value: a.id, label: `${a.name} (${a.external_id})` })),
);

const campaignOptions = computed(() =>
  campaigns.value
    .filter((c) => !filters.ad_account_id || c.ad_account_id === filters.ad_account_id)
    .map((c) => ({ value: c.id, label: c.name })),
);

const filterAdGroupOptions = computed(() =>
  adGroups.value
    .filter((g) => !filters.campaign_id || g.campaign_id === filters.campaign_id)
    .map((g) => ({ value: g.id, label: `${g.name} (${g.campaign_name || `#${g.campaign_id}`})` })),
);

const formAdGroupOptions = computed(() => {
  const list = adGroups.value.map((g) => ({
    value: g.id,
    label: g.campaign_name ? `${g.name} · ${g.campaign_name}` : g.name,
  }));
  if (editingItem.value && !list.some((o) => o.value === editingItem.value?.ad_group_id)) {
    list.unshift({
      value: editingItem.value.ad_group_id,
      label: editingItem.value.ad_group_name || `#${editingItem.value.ad_group_id}`,
    });
  }
  return list;
});

const catalogOptions = computed(() =>
  catalogProducts.value.map((p) => ({
    value: p.id,
    label: `${p.sku} · ${p.item_id} · ${p.title}`,
  })),
);

const selectedCatalogProduct = computed<CatalogProductItem | null>(
  () => catalogProducts.value.find((p) => p.id === formState.catalog_product_id) ?? null,
);

const statusOptions = computed(() => [
  { value: 'enabled', label: t('ads.common.statuses.enabled') },
  { value: 'paused', label: t('ads.common.statuses.paused') },
]);

const syncStateOptions = computed(() => [
  { value: 'synced', label: t('proTable.syncStates.synced') },
  { value: 'pending', label: t('proTable.syncStates.pending') },
  { value: 'failed', label: t('proTable.syncStates.failed') },
]);

const windowOptions = computed(() => [
  { value: '3d', label: t('ads.common.window3d') },
  { value: '14d', label: t('ads.common.window14d') },
  { value: '30d', label: t('ads.common.window30d') },
]);

const currencyOptions = computed(() => [
  { value: 'USD', label: t('phase2.currency.USD') },
  { value: 'CAD', label: t('phase2.currency.CAD') },
  { value: 'MXN', label: t('phase2.currency.MXN') },
]);

const formRules = computed<Record<string, Rule[]>>(() => ({
  ad_group_id: [{ required: true, message: t('ads.common.adGroup'), trigger: 'change' }],
  catalog_product_id: editingItem.value
    ? []
    : [{ required: true, message: t('ads.items.selectProduct'), trigger: 'change' }],
}));

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
}));

const selectedNumericIds = computed<number[]>(() =>
  selectedRowKeys.value.map((k) => Number(k)).filter((n) => Number.isFinite(n) && n > 0),
);

const columns = computed<Array<ProTableColumn<AdItemRecord>>>(() => {
  const cols: Array<ProTableColumn<AdItemRecord>> = [
    {
      key: 'title',
      title: t('ads.items.productTitle'),
      dataIndex: 'title',
      width: 240,
      fixed: 'left',
      hideable: false,
    },
    {
      key: 'readiness',
      title: t('ads.items.readiness'),
      width: 175,
    },
    {
      key: 'campaign_ad_group',
      title: `${t('ads.common.campaign')} / ${t('ads.common.adGroup')}`,
      width: 210,
    },
    {
      key: 'status',
      title: t('ads.common.status'),
      dataIndex: 'status',
      width: 170,
    },
    {
      key: 'bid',
      title: t('ads.items.bid'),
      dataIndex: 'bid',
      width: 125,
      isNumeric: true,
    },
    {
      key: 'sync_state',
      title: t('ads.common.syncState'),
      dataIndex: 'sync_state',
      width: 165,
    },
    {
      key: 'impressions',
      title: t('ads.metrics.impressions'),
      width: 110,
      isNumeric: true,
    },
    {
      key: 'clicks',
      title: t('ads.metrics.clicks'),
      width: 95,
      isNumeric: true,
    },
    {
      key: 'ctr',
      title: t('ads.metrics.ctr'),
      width: 90,
      isNumeric: true,
    },
    {
      key: 'cpc',
      title: t('ads.metrics.cpc'),
      width: 105,
      isNumeric: true,
    },
    {
      key: 'spend',
      title: t('ads.metrics.spend'),
      width: 120,
      isNumeric: true,
    },
    {
      key: 'sales',
      title: t('ads.metrics.sales'),
      width: 130,
      isNumeric: true,
    },
    {
      key: 'orders',
      title: t('ads.metrics.orders'),
      width: 90,
      isNumeric: true,
    },
    {
      key: 'roas',
      title: t('ads.metrics.roas'),
      width: 95,
      isNumeric: true,
    },
    {
      key: 'acos',
      title: t('ads.metrics.acos'),
      width: 95,
      isNumeric: true,
    },
  ];
  if (canManage.value) {
    cols.push({
      key: 'actions',
      title: t('common.actions'),
      width: 120,
      fixed: 'right',
      hideable: false,
    });
  }
  return cols;
});

function asAdItem(record: unknown): AdItemRecord {
  return record as AdItemRecord;
}

function resolveCheckMessage(check: {
  message?: string;
  message_en?: string;
  message_zh?: string;
}): string {
  if (appStore.locale === 'zh-CN') {
    return (check as Record<string, string>).message_zh || check.message || '';
  }
  return (check as Record<string, string>).message_en || check.message || '';
}

function buildQueryParams(): AdItemListQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    keyword: filters.keyword.trim() || undefined,
    ad_account_id: filters.ad_account_id,
    campaign_id: filters.campaign_id,
    ad_group_id: filters.ad_group_id,
    status: filters.status,
    sync_state: filters.sync_state,
    attribution_window: attributionWindow.value,
    display_currency: displayCurrency.value,
  };
}

async function loadReferenceData(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  const tasks: Promise<void>[] = [];
  if (authStore.hasPermission('settings.ad_accounts.view')) {
    tasks.push(
      fetchAdAccounts({ per_page: 200 })
        .then((res) => {
          adAccounts.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (authStore.hasPermission('ads.campaigns.view')) {
    tasks.push(
      fetchCampaigns({ per_page: 200 })
        .then((res) => {
          campaigns.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (authStore.hasPermission('ads.ad_groups.view')) {
    tasks.push(
      fetchAdGroups({ per_page: 200 })
        .then((res) => {
          adGroups.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (authStore.hasPermission('catalog.products.view')) {
    tasks.push(
      fetchCatalogProducts({ per_page: 200 })
        .then((res) => {
          catalogProducts.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  await Promise.allSettled(tasks);
}

async function loadItems(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchAdItems(buildQueryParams(), {
      attributionWindow: attributionWindow.value,
      displayCurrency: displayCurrency.value,
    });
    items.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadItems();
}

function handleReset(): void {
  filters.keyword = '';
  filters.ad_account_id = undefined;
  filters.campaign_id = undefined;
  filters.ad_group_id = undefined;
  filters.status = undefined;
  filters.sync_state = undefined;
  filters.page = 1;
  void loadItems();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadItems();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function replaceRow(updated: AdItemRecord): void {
  const idx = items.value.findIndex((i) => i.id === updated.id);
  if (idx !== -1) {
    const next = [...items.value];
    next[idx] = {
      ...next[idx],
      ...updated,
      metrics: updated.metrics ?? next[idx].metrics,
    };
    items.value = next;
  }
}

async function handleInlineUpdate(
  record: AdItemRecord,
  field: 'bid' | 'status',
  nextValue: string | number,
): Promise<void> {
  if (!canManage.value) {
    return;
  }
  const prevBid = record.bid;
  const prevStatus = record.status;
  const prevSync = record.sync_state;
  const prevErr = record.sync_error;

  if (field === 'bid') {
    record.bid = nextValue;
  } else {
    record.status = String(nextValue);
  }
  record.sync_state = 'pending';
  record.sync_error = null;

  try {
    const updated = await inlineUpdateAdItem(
      record.id,
      {
        field,
        value: nextValue,
        idempotency_key: newIdempotencyKey(),
      },
      {
        attributionWindow: attributionWindow.value,
        displayCurrency: displayCurrency.value,
      },
    );
    replaceRow(updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.inlineEdit.saveSuccess'));
    }
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    if (apiErr.status === 429 || apiErr.code === 42901) {
      record.sync_state = 'failed';
      record.sync_error = apiErr.message || t('proTable.syncStates.syncErrorFallback');
      message.error(record.sync_error);
      void loadItems();
    } else {
      record.bid = prevBid;
      record.status = prevStatus;
      record.sync_state = prevSync;
      record.sync_error = prevErr;
      message.error(apiErr.message || t('common.requestFailed'));
    }
  }
}

async function handleRetry(record: AdItemRecord): Promise<void> {
  if (!canManage.value || retryingIds.value.has(record.id)) {
    return;
  }
  retryingIds.value = new Set([...retryingIds.value, record.id]);
  record.sync_state = 'pending';
  try {
    const updated = await retryAdItemSync(record.id, {
      attributionWindow: attributionWindow.value,
      displayCurrency: displayCurrency.value,
    });
    replaceRow(updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.syncStates.retrySuccess'));
    }
  } catch (err: unknown) {
    record.sync_state = 'failed';
    record.sync_error = extractApiError(err).message || t('proTable.syncStates.syncErrorFallback');
    message.error(record.sync_error);
  } finally {
    const next = new Set(retryingIds.value);
    next.delete(record.id);
    retryingIds.value = next;
  }
}

function openCreateDrawer(): void {
  editingItem.value = null;
  formState.ad_group_id = filters.ad_group_id ?? adGroups.value[0]?.id;
  formState.catalog_product_id = undefined;
  formState.bid = 0.5;
  formState.status = 'enabled';
  checkedVerdict.value = null;
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: AdItemRecord): void {
  editingItem.value = record;
  formState.ad_group_id = record.ad_group_id;
  formState.catalog_product_id = record.catalog_product_id ?? undefined;
  formState.bid = record.bid !== null ? Number(record.bid) : null;
  formState.status = record.status;
  checkedVerdict.value = record.readiness ?? record.catalog_product?.readiness ?? null;
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

async function handleCatalogProductSelect(productId: unknown): Promise<void> {
  if (typeof productId !== 'number') {
    checkedVerdict.value = null;
    return;
  }
  checkingReadiness.value = true;
  try {
    const res = await checkCatalogReadiness({ product_ids: [productId] });
    checkedVerdict.value = res.verdict ?? res.items[0]?.readiness ?? null;
  } catch {
    checkedVerdict.value = selectedCatalogProduct.value?.readiness ?? null;
  } finally {
    checkingReadiness.value = false;
  }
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
  if (!formState.ad_group_id) {
    return;
  }

  saving.value = true;
  try {
    const opts = {
      attributionWindow: attributionWindow.value,
      displayCurrency: displayCurrency.value,
    };

    if (editingItem.value) {
      const updated = await updateAdItem(
        editingItem.value.id,
        {
          bid: formState.bid,
          status: formState.status,
        },
        opts,
      );
      replaceRow(updated);
      message.success(t('common.updateSuccess'));
    } else {
      if (!formState.catalog_product_id) {
        return;
      }
      const created = await createAdItem(
        {
          ad_group_id: formState.ad_group_id,
          catalog_product_id: formState.catalog_product_id,
          item_id: selectedCatalogProduct.value?.item_id,
          sku: selectedCatalogProduct.value?.sku,
          title: selectedCatalogProduct.value?.title,
          bid: formState.bid,
          status: formState.status,
        },
        opts,
      );
      const extraWarnings =
        (created as AdItemRecord & { readiness_warnings?: string[] }).readiness_warnings ??
        created.readiness?.warnings ??
        [];
      if (extraWarnings.length > 0) {
        message.warning(`${t('ads.items.readinessWarningNotice')} (${extraWarnings[0]})`);
      } else {
        message.success(t('common.createSuccess'));
      }
      await loadItems();
    }

    drawerOpen.value = false;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: AdItemRecord): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteAdItem(record.id);
    message.success(t('common.deleteSuccess'));
    if (items.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadItems();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

async function handleBatchCompleted(_res: BatchMutationResponse): Promise<void> {
  selectedRowKeys.value = [];
  await loadItems();
}

async function handleExport(format: ExportFormat): Promise<void> {
  if (exporting.value) {
    return;
  }
  exporting.value = true;
  try {
    const query = buildQueryParams();
    const task = await createExportTask({
      dataset: 'items',
      format,
      filters: {
        keyword: query.keyword,
        ad_account_id: query.ad_account_id,
        campaign_id: query.campaign_id,
        ad_group_id: query.ad_group_id,
        status: query.status,
        sync_state: query.sync_state,
      },
      attribution_window: attributionWindow.value,
      display_currency: displayCurrency.value,
    });
    notification.success({
      message: t('proTable.export'),
      description: t('proTable.exportQueued', { id: task.id }),
      btn: () =>
        h(
          Button,
          {
            type: 'link',
            size: 'small',
            onClick: () => {
              void router.push('/tasks');
            },
          },
          () => t('menu.asyncTasks'),
        ),
    });
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    exporting.value = false;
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
  await loadItems();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('ads.items.title') }}</h1>
        <p class="page-header-subtitle">{{ t('ads.items.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'ads.items.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('ads.items.create') }}
        </a-button>
      </div>
    </div>

    <div v-if="requiresTenantSelection" class="b2b-card tenant-required-card">
      <a-alert
        type="info"
        show-icon
        :message="t('layout.tenantSwitcher')"
        :description="t('overview.platformScopeHint')"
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
          <template #icon><BankOutlined /></template>
          {{ tenant.name }} ({{ tenant.code }})
        </a-button>
      </div>
    </div>

    <template v-else>
      <ProTable
        table-key="ads-items"
        :columns="columns"
        :data-source="items"
        :loading="loading"
        :pagination="paginationConfig"
        :selectable="canManage"
        v-model:selected-row-keys="selectedRowKeys"
        :exporting="exporting"
        :scroll-x="2020"
        @refresh="loadItems"
        @page-change="handlePageChange"
        @change="handleTableChange"
        @export="handleExport"
      >
        <template #filters>
          <a-input
            v-model:value="filters.keyword"
            :placeholder="t('phase2.filters.keyword')"
            allow-clear
            size="small"
            class="filter-input"
            @press-enter="handleSearch"
          />

          <a-select
            v-model:value="filters.ad_account_id"
            :options="accountOptions"
            :placeholder="t('ads.common.allAccounts')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.campaign_id"
            :options="campaignOptions"
            :placeholder="t('ads.common.campaign')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.ad_group_id"
            :options="filterAdGroupOptions"
            :placeholder="t('ads.common.adGroup')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.status"
            :options="statusOptions"
            :placeholder="t('ads.common.status')"
            allow-clear
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.sync_state"
            :options="syncStateOptions"
            :placeholder="t('ads.common.syncState')"
            allow-clear
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-select
            v-model:value="attributionWindow"
            :options="windowOptions"
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-select
            v-model:value="displayCurrency"
            :options="currencyOptions"
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-button type="primary" size="small" @click="handleSearch">
            <template #icon><SearchOutlined /></template>
            {{ t('common.search') }}
          </a-button>
          <a-button size="small" @click="handleReset">
            {{ t('common.reset') }}
          </a-button>
        </template>

        <template #batch-actions="{ selectedRowKeys: keys }">
          <a-button
            v-permission="'ads.items.manage'"
            type="primary"
            size="small"
            :disabled="keys.length === 0"
            @click="batchModalOpen = true"
          >
            {{ t('ads.batch.title') }}
          </a-button>
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'title'">
            <div class="item-title-cell">
              <span class="item-title">{{ asAdItem(record).title }}</span>
              <span class="item-meta mono-text">
                {{ asAdItem(record).sku }} · {{ asAdItem(record).item_id }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'readiness'">
            <RetailReadinessBadge
              :product="asAdItem(record).catalog_product"
              :readiness="asAdItem(record).readiness"
            />
          </template>

          <template v-else-if="column.key === 'campaign_ad_group'">
            <div class="item-title-cell">
              <span class="item-parent">
                {{ asAdItem(record).campaign_name || `#${asAdItem(record).campaign_id}` }}
              </span>
              <span class="item-meta">
                {{ asAdItem(record).ad_group_name || `#${asAdItem(record).ad_group_id}` }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'status'">
            <div class="status-cell">
              <InlineEditableCell
                :value="asAdItem(record).status"
                type="select"
                :options="statusOptions"
                :sync-state="asAdItem(record).sync_state"
                :sync-error="asAdItem(record).sync_error"
                :editable="canManage"
                @save="(val) => handleInlineUpdate(asAdItem(record), 'status', val)"
              />
              <a-tag v-if="asAdItem(record).paused_by_guard" color="warning" class="guard-tag">
                {{ t('ads.items.pausedByGuardTag') }}
              </a-tag>
            </div>
          </template>

          <template v-else-if="column.key === 'bid'">
            <InlineEditableCell
              :value="asAdItem(record).bid"
              type="currency"
              :currency="asAdItem(record).currency || displayCurrency"
              :decimals="4"
              :min="0.2"
              :max="1000"
              :step="0.05"
              :sync-state="asAdItem(record).sync_state"
              :sync-error="asAdItem(record).sync_error"
              :editable="canManage"
              @save="(val) => handleInlineUpdate(asAdItem(record), 'bid', val)"
            />
          </template>

          <template v-else-if="column.key === 'sync_state'">
            <SyncStateBadge
              :state="asAdItem(record).sync_state"
              :error="asAdItem(record).sync_error"
              :retrying="retryingIds.has(asAdItem(record).id)"
              :disabled="!canManage"
              @retry="handleRetry(asAdItem(record))"
            />
          </template>

          <template v-else-if="column.key === 'impressions'">
            <MetricNumber :value="asAdItem(record).metrics?.impressions" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'clicks'">
            <MetricNumber :value="asAdItem(record).metrics?.clicks" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'ctr'">
            <MetricNumber :value="asAdItem(record).metrics?.ctr" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'cpc'">
            <MetricNumber
              :value="asAdItem(record).metrics?.cpc"
              type="currency"
              :currency="asAdItem(record).metrics?.currency || displayCurrency"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'spend'">
            <MetricNumber
              :value="asAdItem(record).metrics?.spend"
              type="currency"
              :currency="asAdItem(record).metrics?.currency || displayCurrency"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'sales'">
            <MetricNumber
              :value="asAdItem(record).metrics?.sales"
              type="currency"
              :currency="asAdItem(record).metrics?.currency || displayCurrency"
              :advertised-sales="asAdItem(record).metrics?.advertised_sales"
              :other-sales="asAdItem(record).metrics?.other_sales"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'orders'">
            <MetricNumber :value="asAdItem(record).metrics?.orders" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'roas'">
            <MetricNumber
              :value="asAdItem(record).metrics?.roas"
              type="decimal"
              :decimals="2"
              suffix="x"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'acos'">
            <MetricNumber :value="asAdItem(record).metrics?.acos" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'actions'">
            <div v-permission="'ads.items.manage'" class="row-actions">
              <a-button type="link" size="small" @click="openEditDrawer(asAdItem(record))">
                <template #icon><EditOutlined /></template>
              </a-button>
              <a-popconfirm
                :title="t('common.confirmDelete', { name: asAdItem(record).sku })"
                :ok-text="t('common.confirm')"
                :cancel-text="t('common.cancel')"
                @confirm="handleDelete(asAdItem(record))"
              >
                <a-button
                  type="link"
                  size="small"
                  danger
                  :loading="deletingId === asAdItem(record).id"
                >
                  <template #icon><DeleteOutlined /></template>
                </a-button>
              </a-popconfirm>
            </div>
          </template>
        </template>
      </ProTable>
    </template>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editingItem ? t('ads.items.edit') : t('ads.items.create')"
      :width="540"
      :destroy-on-close="true"
    >
      <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
        <a-form-item :label="t('ads.common.adGroup')" name="ad_group_id">
          <a-select
            v-model:value="formState.ad_group_id"
            :options="formAdGroupOptions"
            :disabled="Boolean(editingItem)"
            show-search
            option-filter-prop="label"
          />
        </a-form-item>

        <a-form-item
          v-if="!editingItem"
          :label="t('ads.items.selectProduct')"
          name="catalog_product_id"
        >
          <a-select
            v-model:value="formState.catalog_product_id"
            :options="catalogOptions"
            show-search
            option-filter-prop="label"
            @change="handleCatalogProductSelect"
          />
        </a-form-item>

        <div
          v-if="(selectedCatalogProduct || checkedVerdict || checkingReadiness)"
          class="readiness-check-box"
        >
          <div class="readiness-check-header">
            <span class="readiness-check-title">{{ t('ads.items.readiness') }}</span>
            <a-spin v-if="checkingReadiness" size="small" />
            <RetailReadinessBadge
              v-else
              :product="selectedCatalogProduct || editingItem?.catalog_product"
              :readiness="checkedVerdict"
            />
          </div>

          <a-alert
            v-if="
              checkedVerdict &&
              (!checkedVerdict.retail_ready || !checkedVerdict.search_ingrid_eligible)
            "
            type="warning"
            show-icon
            :message="t('ads.items.readinessWarningNotice')"
          />

          <div v-if="checkedVerdict?.checks" class="readiness-checks-list">
            <div v-for="chk in checkedVerdict.checks" :key="chk.key" class="check-line">
              <a-tag :color="chk.passed ? 'success' : chk.status === 'warn' ? 'warning' : 'error'">
                {{ chk.passed ? t('common.yes') : t('common.no') }}
              </a-tag>
              <span class="check-msg">{{ resolveCheckMessage(chk) }}</span>
            </div>
          </div>
        </div>

        <a-form-item :label="t('ads.items.bid')" name="bid">
          <a-input-number
            v-model:value="formState.bid"
            :min="0.2"
            :max="1000"
            :step="0.05"
            :precision="4"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item :label="t('ads.common.status')" name="status">
          <a-select v-model:value="formState.status" :options="statusOptions" />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'ads.items.manage'"
            type="primary"
            :loading="saving"
            @click="handleSave"
          >
            {{ t('common.save') }}
          </a-button>
        </div>
      </template>
    </a-drawer>

    <BatchActionModal
      v-model:open="batchModalOpen"
      entity-type="items"
      :selected-ids="selectedNumericIds"
      :currency="displayCurrency"
      @completed="handleBatchCompleted"
    />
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

.filter-input {
  width: 185px;
}

.filter-select {
  width: 165px;
}

.filter-select-sm {
  width: 120px;
}

.item-title-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.item-title {
  font-weight: 600;
  color: var(--text-primary);
}

.item-parent {
  font-weight: 500;
  color: var(--text-primary);
}

.item-meta {
  font-size: 11px;
  color: var(--text-muted);
}

.status-cell {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.guard-tag {
  margin: 0;
  font-size: 11px;
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}

.readiness-check-box {
  padding: 10px 12px;
  margin-bottom: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.readiness-check-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.readiness-check-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.readiness-checks-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.check-line {
  display: flex;
  align-items: flex-start;
  gap: 6px;
  font-size: 12px;
}

.check-msg {
  color: var(--text-secondary);
}

.full-width-num {
  width: 100%;
}

.full-width-num :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
