<script setup lang="ts">
import { computed, h, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import type { Key, TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  DeleteOutlined,
  EditOutlined,
  FolderOpenOutlined,
  PlusOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import {
  createAdGroup,
  deleteAdGroup,
  fetchAdGroups,
  fetchCampaigns,
  inlineUpdateAdGroup,
  retryAdGroupSync,
  updateAdGroup,
} from '@/api/ads';
import { extractApiError, newIdempotencyKey } from '@/api/http';
import { fetchAdAccounts } from '@/api/settings';
import { createExportTask } from '@/api/tasks';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import ExternalChangeBadge from '@/components/ProTable/ExternalChangeBadge.vue';
import InlineEditableCell from '@/components/ProTable/InlineEditableCell.vue';
import ProTable from '@/components/ProTable/ProTable.vue';
import SyncStateBadge from '@/components/ProTable/SyncStateBadge.vue';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem } from '@/types/phase1';
import type {
  AdCampaignItem,
  AdGroupCreatePayload,
  AdGroupItem,
  AdGroupListQuery,
  AdGroupUpdatePayload,
  AttributionWindow,
  BatchMutationResponse,
  DisplayCurrency,
  ExportFormat,
  ProTableColumn,
  ProTablePaginationConfig,
} from '@/types/phase2';
import { formatCurrency } from '@/utils/decimal';
import AdGroupDetailDrawer from './components/AdGroupDetailDrawer.vue';
import BatchActionModal from './components/BatchActionModal.vue';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();

const loading = ref(false);
const exporting = ref(false);
const saving = ref(false);
const deletingId = ref<number | null>(null);
const retryingIds = ref<Set<number>>(new Set());

const adGroups = ref<AdGroupItem[]>([]);
const campaigns = ref<AdCampaignItem[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);
const total = ref(0);
const selectedRowKeys = ref<Key[]>([]);

const formDrawerOpen = ref(false);
const editingGroup = ref<AdGroupItem | null>(null);
const formRef = ref<FormInstance>();
const detailDrawerOpen = ref(false);
const detailAdGroup = ref<AdGroupItem | null>(null);
const batchModalOpen = ref(false);

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('ads.ad_groups.manage'));

const defaultCurrency = computed<DisplayCurrency>(() => {
  const cur = authStore.activeTenant?.default_currency;
  return cur === 'CAD' || cur === 'MXN' ? cur : 'USD';
});

const attributionWindow = ref<AttributionWindow>('14d');
const displayCurrency = ref<DisplayCurrency>(defaultCurrency.value);

function parseRouteCampaignId(): number | undefined {
  const raw = route.query.campaign_id;
  const num = typeof raw === 'string' ? Number(raw) : NaN;
  return Number.isInteger(num) && num > 0 ? num : undefined;
}

const filters = reactive<{
  keyword: string;
  ad_account_id: number | undefined;
  campaign_id: number | undefined;
  status: string | undefined;
  sync_state: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  ad_account_id: undefined,
  campaign_id: parseRouteCampaignId(),
  status: undefined,
  sync_state: undefined,
  page: 1,
  per_page: 20,
});

const formState = reactive<{
  campaign_id: number | undefined;
  name: string;
  default_bid: number | null;
  status: string;
}>({
  campaign_id: undefined,
  name: '',
  default_bid: 0.75,
  status: 'enabled',
});

const accountOptions = computed(() =>
  adAccounts.value.map((a) => ({
    value: a.id,
    label: `${a.name} (${a.external_id})`,
  })),
);

const campaignOptions = computed(() =>
  campaigns.value
    .filter((c) => !filters.ad_account_id || c.ad_account_id === filters.ad_account_id)
    .filter((c) => c.campaign_type !== 'dss')
    .map((c) => ({
      value: c.id,
      label: `${c.name} (${c.campaign_type === 'sponsored_products' ? 'SP' : c.campaign_type === 'sponsored_brands' ? 'SB' : c.campaign_type === 'dss' ? 'DSS' : 'SV'})`,
    })),
);

const formCampaignOptions = computed(() => {
  const list = campaigns.value
    .filter((c) => c.campaign_type !== 'dss')
    .map((c) => ({
      value: c.id,
      label: `${c.name} · ${c.ad_account_name || `#${c.ad_account_id}`}`,
    }));
  if (
    editingGroup.value &&
    !list.some((opt) => opt.value === editingGroup.value?.campaign_id)
  ) {
    list.unshift({
      value: editingGroup.value.campaign_id,
      label: editingGroup.value.campaign_name || `#${editingGroup.value.campaign_id}`,
    });
  }
  return list;
});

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

function resolveMinBid(campaignType?: string | null, targetingType?: string | null): number {
  if (campaignType === 'sponsored_brands' || campaignType === 'sponsored_videos') {
    return 0.5;
  }
  if (campaignType === 'sponsored_products' && targetingType === 'auto') {
    return 0.2;
  }
  return 0.3;
}

const formMinBid = computed<number>(() => {
  const cmp = campaigns.value.find((c) => c.id === formState.campaign_id);
  if (cmp) {
    return resolveMinBid(cmp.campaign_type, cmp.targeting_type);
  }
  return resolveMinBid(editingGroup.value?.campaign_type, editingGroup.value?.targeting_type);
});

const formMinBidHint = computed(() =>
  t('ads.multiplier.minBidHint', {
    minBid: formatCurrency(formMinBid.value, displayCurrency.value, 2),
  }),
);

const formRules = computed<Record<string, Rule[]>>(() => ({
  campaign_id: [{ required: true, message: t('ads.common.campaign'), trigger: 'change' }],
  name: [{ required: true, message: t('ads.adGroups.namePlaceholder'), trigger: 'blur' }],
  default_bid: [
    {
      required: true,
      validator: async (_rule: unknown, val: unknown) => {
        const num = typeof val === 'number' ? val : Number(val);
        if (!Number.isFinite(num) || num < formMinBid.value) {
          throw new Error(formMinBidHint.value);
        }
      },
      trigger: 'change',
    },
  ],
}));

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
}));

const selectedNumericIds = computed<number[]>(() =>
  selectedRowKeys.value.map((k) => Number(k)).filter((n) => Number.isFinite(n) && n > 0),
);

const columns = computed<Array<ProTableColumn<AdGroupItem>>>(() => [
  {
    key: 'name',
    title: t('ads.adGroups.name'),
    dataIndex: 'name',
    width: 230,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'campaign_name',
    title: t('ads.common.campaign'),
    dataIndex: 'campaign_name',
    width: 200,
  },
  {
    key: 'ad_account_name',
    title: t('ads.common.adAccount'),
    dataIndex: 'ad_account_name',
    width: 170,
  },
  {
    key: 'status',
    title: t('ads.common.status'),
    dataIndex: 'status',
    width: 135,
  },
  {
    key: 'default_bid',
    title: t('ads.adGroups.defaultBid'),
    dataIndex: 'default_bid',
    width: 135,
    isNumeric: true,
  },
  {
    key: 'sync_state',
    title: t('ads.common.syncState'),
    dataIndex: 'sync_state',
    width: 165,
  },
  {
    key: 'counts',
    title: `${t('ads.adGroups.itemsCount')} / ${t('ads.adGroups.keywordsCount')}`,
    width: 140,
    isNumeric: true,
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
  {
    key: 'actions',
    title: t('common.actions'),
    width: 185,
    fixed: 'right',
    hideable: false,
  },
]);

function asAdGroup(record: unknown): AdGroupItem {
  return record as AdGroupItem;
}

function buildQueryParams(): AdGroupListQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    keyword: filters.keyword.trim() || undefined,
    ad_account_id: filters.ad_account_id,
    campaign_id: filters.campaign_id,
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
  await Promise.allSettled(tasks);
}

async function loadAdGroups(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchAdGroups(buildQueryParams(), {
      attributionWindow: attributionWindow.value,
      displayCurrency: displayCurrency.value,
    });
    adGroups.value = res.items;
    total.value = res.pagination.total;
    if (detailAdGroup.value) {
      const refreshed = res.items.find((g) => g.id === detailAdGroup.value?.id);
      if (refreshed) {
        detailAdGroup.value = refreshed;
      }
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadAdGroups();
}

function handleReset(): void {
  filters.keyword = '';
  filters.ad_account_id = undefined;
  filters.campaign_id = undefined;
  filters.status = undefined;
  filters.sync_state = undefined;
  filters.page = 1;
  if (route.query.campaign_id) {
    void router.replace({ path: '/ads/ad-groups', query: {} });
  }
  void loadAdGroups();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadAdGroups();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function replaceRow(updated: AdGroupItem): void {
  const idx = adGroups.value.findIndex((g) => g.id === updated.id);
  if (idx !== -1) {
    const next = [...adGroups.value];
    next[idx] = {
      ...next[idx],
      ...updated,
      metrics: updated.metrics ?? next[idx].metrics,
    };
    adGroups.value = next;
  }
}

async function handleInlineUpdate(
  record: AdGroupItem,
  field: 'default_bid' | 'status',
  nextValue: string | number,
): Promise<void> {
  if (!canManage.value) {
    return;
  }
  const prevBid = record.default_bid;
  const prevStatus = record.status;
  const prevSync = record.sync_state;
  const prevErr = record.sync_error;

  if (field === 'default_bid') {
    record.default_bid = nextValue;
  } else {
    record.status = String(nextValue);
  }
  record.sync_state = 'pending';
  record.sync_error = null;

  try {
    const updated = await inlineUpdateAdGroup(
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
      void loadAdGroups();
    } else {
      record.default_bid = prevBid;
      record.status = prevStatus;
      record.sync_state = prevSync;
      record.sync_error = prevErr;
      message.error(apiErr.message || t('common.requestFailed'));
    }
  }
}

async function handleRetry(record: AdGroupItem): Promise<void> {
  if (!canManage.value || retryingIds.value.has(record.id)) {
    return;
  }
  retryingIds.value = new Set([...retryingIds.value, record.id]);
  record.sync_state = 'pending';
  try {
    const updated = await retryAdGroupSync(record.id, {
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

function openDetailDrawer(record: AdGroupItem): void {
  detailAdGroup.value = record;
  detailDrawerOpen.value = true;
}

function openCreateDrawer(): void {
  editingGroup.value = null;
  formState.campaign_id = filters.campaign_id ?? campaigns.value[0]?.id;
  formState.name = '';
  formState.default_bid = Math.max(0.5, formMinBid.value);
  formState.status = 'enabled';
  formDrawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: AdGroupItem): void {
  editingGroup.value = record;
  formState.campaign_id = record.campaign_id;
  formState.name = record.name;
  formState.default_bid = Number(record.default_bid);
  formState.status = record.status;
  formDrawerOpen.value = true;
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
  if (!formState.campaign_id || formState.default_bid === null) {
    return;
  }

  saving.value = true;
  try {
    const opts = {
      attributionWindow: attributionWindow.value,
      displayCurrency: displayCurrency.value,
    };
    if (editingGroup.value) {
      const payload: AdGroupUpdatePayload = {
        name: formState.name.trim(),
        default_bid: formState.default_bid,
        status: formState.status,
      };
      const updated = await updateAdGroup(editingGroup.value.id, payload, opts);
      replaceRow(updated);
      message.success(t('common.updateSuccess'));
    } else {
      const payload: AdGroupCreatePayload = {
        campaign_id: formState.campaign_id,
        name: formState.name.trim(),
        default_bid: formState.default_bid,
        status: formState.status,
      };
      await createAdGroup(payload, opts);
      message.success(t('common.createSuccess'));
      await loadAdGroups();
    }
    formDrawerOpen.value = false;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: AdGroupItem): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteAdGroup(record.id);
    message.success(t('common.deleteSuccess'));
    if (adGroups.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadAdGroups();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

async function handleBatchCompleted(_res: BatchMutationResponse): Promise<void> {
  selectedRowKeys.value = [];
  await loadAdGroups();
}

async function handleExport(format: ExportFormat): Promise<void> {
  if (exporting.value) {
    return;
  }
  exporting.value = true;
  try {
    const query = buildQueryParams();
    const task = await createExportTask({
      dataset: 'ad_groups',
      format,
      filters: {
        keyword: query.keyword,
        ad_account_id: query.ad_account_id,
        campaign_id: query.campaign_id,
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

watch(
  () => route.query.campaign_id,
  () => {
    const nextId = parseRouteCampaignId();
    if (nextId !== filters.campaign_id) {
      filters.campaign_id = nextId;
      filters.page = 1;
      void loadAdGroups();
    }
  },
);

onMounted(async () => {
  await loadReferenceData();
  await loadAdGroups();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('ads.adGroups.title') }}</h1>
        <p class="page-header-subtitle">{{ t('ads.adGroups.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'ads.ad_groups.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('ads.adGroups.create') }}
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
        table-key="ads-ad-groups"
        :columns="columns"
        :data-source="adGroups"
        :loading="loading"
        :pagination="paginationConfig"
        :selectable="canManage"
        v-model:selected-row-keys="selectedRowKeys"
        :exporting="exporting"
        :scroll-x="1980"
        @refresh="loadAdGroups"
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
            class="filter-select-lg"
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
            v-permission="'ads.ad_groups.manage'"
            type="primary"
            size="small"
            :disabled="keys.length === 0"
            @click="batchModalOpen = true"
          >
            {{ t('ads.batch.title') }}
          </a-button>
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <div class="name-cell">
              <div class="name-title-row">
                <button
                  type="button"
                  class="entity-link-btn"
                  @click="openDetailDrawer(asAdGroup(record))"
                >
                  {{ asAdGroup(record).name }}
                </button>
                <ExternalChangeBadge
                  :externally-modified="asAdGroup(record).externally_modified"
                  :summary="asAdGroup(record).external_change_summary"
                />
              </div>
              <span class="entity-sub mono-text">{{ asAdGroup(record).external_id }}</span>
            </div>
          </template>

          <template v-else-if="column.key === 'status'">
            <InlineEditableCell
              :value="asAdGroup(record).status"
              type="select"
              :options="statusOptions"
              :sync-state="asAdGroup(record).sync_state"
              :sync-error="asAdGroup(record).sync_error"
              :editable="canManage"
              @save="(val) => handleInlineUpdate(asAdGroup(record), 'status', val)"
            />
          </template>

          <template v-else-if="column.key === 'default_bid'">
            <InlineEditableCell
              :value="asAdGroup(record).default_bid"
              type="currency"
              :currency="asAdGroup(record).currency || displayCurrency"
              :decimals="4"
              :min="resolveMinBid(asAdGroup(record).campaign_type, asAdGroup(record).targeting_type)"
              :max="1000"
              :step="0.05"
              :sync-state="asAdGroup(record).sync_state"
              :sync-error="asAdGroup(record).sync_error"
              :editable="canManage"
              @save="(val) => handleInlineUpdate(asAdGroup(record), 'default_bid', val)"
            />
          </template>

          <template v-else-if="column.key === 'sync_state'">
            <SyncStateBadge
              :state="asAdGroup(record).sync_state"
              :error="asAdGroup(record).sync_error"
              :retrying="retryingIds.has(asAdGroup(record).id)"
              :disabled="!canManage"
              @retry="handleRetry(asAdGroup(record))"
            />
          </template>

          <template v-else-if="column.key === 'counts'">
            <button
              type="button"
              class="count-link-btn tabular-nums"
              @click="openDetailDrawer(asAdGroup(record))"
            >
              {{ asAdGroup(record).items_count ?? 0 }} / {{ asAdGroup(record).keywords_count ?? 0 }}
            </button>
          </template>

          <template v-else-if="column.key === 'impressions'">
            <MetricNumber :value="asAdGroup(record).metrics?.impressions" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'clicks'">
            <MetricNumber :value="asAdGroup(record).metrics?.clicks" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'ctr'">
            <MetricNumber :value="asAdGroup(record).metrics?.ctr" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'cpc'">
            <MetricNumber
              :value="asAdGroup(record).metrics?.cpc"
              type="currency"
              :currency="asAdGroup(record).metrics?.currency || displayCurrency"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'spend'">
            <MetricNumber
              :value="asAdGroup(record).metrics?.spend"
              type="currency"
              :currency="asAdGroup(record).metrics?.currency || displayCurrency"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'sales'">
            <MetricNumber
              :value="asAdGroup(record).metrics?.sales"
              type="currency"
              :currency="asAdGroup(record).metrics?.currency || displayCurrency"
              :advertised-sales="asAdGroup(record).metrics?.advertised_sales"
              :other-sales="asAdGroup(record).metrics?.other_sales"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'orders'">
            <MetricNumber :value="asAdGroup(record).metrics?.orders" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'roas'">
            <MetricNumber
              :value="asAdGroup(record).metrics?.roas"
              type="decimal"
              :decimals="2"
              suffix="x"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'acos'">
            <MetricNumber :value="asAdGroup(record).metrics?.acos" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <a-button
                type="link"
                size="small"
                @click="openDetailDrawer(asAdGroup(record))"
              >
                <template #icon><FolderOpenOutlined /></template>
                {{ t('ads.adGroups.drilldown') }}
              </a-button>

              <span v-permission="'ads.ad_groups.manage'" class="row-actions">
                <a-tooltip :title="t('common.edit')">
                  <a-button
                    type="link"
                    size="small"
                    @click="openEditDrawer(asAdGroup(record))"
                  >
                    <template #icon><EditOutlined /></template>
                  </a-button>
                </a-tooltip>

                <a-popconfirm
                  :title="t('common.confirmDelete', { name: asAdGroup(record).name })"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  @confirm="handleDelete(asAdGroup(record))"
                >
                  <a-button
                    type="link"
                    size="small"
                    danger
                    :loading="deletingId === asAdGroup(record).id"
                  >
                    <template #icon><DeleteOutlined /></template>
                  </a-button>
                </a-popconfirm>
              </span>
            </div>
          </template>
        </template>
      </ProTable>
    </template>

    <a-drawer
      v-model:open="formDrawerOpen"
      :title="editingGroup ? t('ads.adGroups.edit') : t('ads.adGroups.create')"
      :width="480"
      :destroy-on-close="true"
    >
      <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
        <a-form-item :label="t('ads.common.campaign')" name="campaign_id">
          <a-select
            v-model:value="formState.campaign_id"
            :options="formCampaignOptions"
            :disabled="Boolean(editingGroup)"
            show-search
            option-filter-prop="label"
          />
        </a-form-item>

        <a-form-item :label="t('ads.adGroups.name')" name="name">
          <a-input
            v-model:value="formState.name"
            :placeholder="t('ads.adGroups.namePlaceholder')"
          />
        </a-form-item>

        <a-form-item
          :label="t('ads.adGroups.defaultBid')"
          name="default_bid"
          :extra="formMinBidHint"
        >
          <a-input-number
            v-model:value="formState.default_bid"
            :min="0.01"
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
          <a-button @click="formDrawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'ads.ad_groups.manage'"
            type="primary"
            :loading="saving"
            @click="handleSave"
          >
            {{ t('common.save') }}
          </a-button>
        </div>
      </template>
    </a-drawer>

    <AdGroupDetailDrawer
      v-model:open="detailDrawerOpen"
      :ad-group="detailAdGroup"
      :attribution-window="attributionWindow"
      :display-currency="displayCurrency"
      @updated="loadAdGroups"
    />

    <BatchActionModal
      v-model:open="batchModalOpen"
      entity-type="ad_groups"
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

.filter-select-lg {
  width: 220px;
}

.filter-select-sm {
  width: 120px;
}

.name-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.name-title-row {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.entity-link-btn {
  padding: 0;
  border: none;
  background: transparent;
  text-align: left;
  font-weight: 600;
  color: var(--accent-primary);
  cursor: pointer;
}

.entity-link-btn:hover {
  text-decoration: underline;
}

.entity-sub {
  font-size: 11px;
  color: var(--text-muted);
}

.count-link-btn {
  border: none;
  background: transparent;
  padding: 2px 6px;
  color: var(--accent-primary);
  font-weight: 600;
  cursor: pointer;
}

.count-link-btn:hover {
  text-decoration: underline;
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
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
