<script setup lang="ts">
import { computed, h, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { Key, TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  CheckCircleOutlined,
  CopyOutlined,
  DeleteOutlined,
  EditOutlined,
  ExclamationCircleOutlined,
  GroupOutlined,
  PlusOutlined,
  SearchOutlined,
  SlidersOutlined,
  ThunderboltOutlined,
} from '@ant-design/icons-vue';
import {
  batchCampaigns,
  deleteCampaign,
  fetchCampaigns,
  inlineUpdateCampaign,
  retryCampaignSync,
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
  AttributionWindow,
  BatchMutationAction,
  BatchMutationPayload,
  BatchMutationResponse,
  BatchValueType,
  CampaignListQuery,
  DisplayCurrency,
  ExportFormat,
  ProTableColumn,
  ProTablePaginationConfig,
} from '@/types/phase2';
import {
  isApprovalInterceptedResponse,
  type ApprovalInterceptedResult,
} from '@/types/phase5';
import { getCurrencySymbol } from '@/utils/decimal';
import CampaignCloneDrawer from './components/CampaignCloneDrawer.vue';
import CampaignFormDrawer from './components/CampaignFormDrawer.vue';
import CampaignMultiplierDrawer from './components/CampaignMultiplierDrawer.vue';

const { t } = useI18n();
const router = useRouter();
const authStore = useAuthStore();

const loading = ref(false);
const exporting = ref(false);
const deletingId = ref<number | null>(null);
const retryingIds = ref<Set<number>>(new Set());

const campaigns = ref<AdCampaignItem[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);
const total = ref(0);
const selectedRowKeys = ref<Key[]>([]);

const formDrawerOpen = ref(false);
const editingCampaign = ref<AdCampaignItem | null>(null);
const multiplierDrawerOpen = ref(false);
const multiplierCampaign = ref<AdCampaignItem | null>(null);
const cloneDrawerOpen = ref(false);
const cloneSourceCampaign = ref<AdCampaignItem | null>(null);

const batchModalOpen = ref(false);
const batchSubmitting = ref(false);
const batchResultSummary = ref<BatchMutationResponse | null>(null);
const batchForm = reactive<{
  operation: 'enable' | 'pause' | 'adjust_budget';
  mode: 'fixed' | 'delta_percent' | 'delta_fixed';
  value: number | null;
  forceAsync: boolean;
}>({
  operation: 'enable',
  mode: 'delta_percent',
  value: 10,
  forceAsync: false,
});

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);

const canManage = computed(() => authStore.hasPermission('ads.campaigns.manage'));
const canBatch = computed(() =>
  authStore.hasPermission(['ads.campaigns.batch', 'ads.campaigns.manage']),
);

const warnThreshold = computed<number>(() => {
  const raw = authStore.activeTenant?.settings?.max_effective_bid_warning;
  const num = Number(raw);
  return Number.isFinite(num) && num > 1 ? num : 2.5;
});

const defaultCurrency = computed<DisplayCurrency>(() => {
  const cur = authStore.activeTenant?.default_currency;
  if (cur === 'CAD' || cur === 'MXN') {
    return cur;
  }
  return 'USD';
});

const attributionWindow = ref<AttributionWindow>('14d');
const displayCurrency = ref<DisplayCurrency>(defaultCurrency.value);
const mockFault = ref<string>('');

const filters = reactive<{
  keyword: string;
  ad_account_id: number | undefined;
  account_type: string | undefined;
  marketplace: string | undefined;
  brand: string | undefined;
  campaign_type: string | undefined;
  status: string | undefined;
  sync_state: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  ad_account_id: undefined,
  account_type: undefined,
  marketplace: undefined,
  brand: undefined,
  campaign_type: undefined,
  status: undefined,
  sync_state: undefined,
  page: 1,
  per_page: 20,
});

const accountOptions = computed(() =>
  adAccounts.value.map((acc) => ({
    value: acc.id,
    label: `${acc.name} (${acc.account_type === '1p_supplier' ? '1P' : '3P'} · ${acc.marketplace} · ${acc.currency})`,
  })),
);

const accountTypeOptions = computed(() => [
  { value: '3p_seller', label: t('ads.common.accountTypes.3p_seller') },
  { value: '1p_supplier', label: t('ads.common.accountTypes.1p_supplier') },
]);

const marketplaceOptions = [
  { value: 'US', label: 'US' },
  { value: 'CA', label: 'CA' },
  { value: 'MX', label: 'MX' },
];

const brandOptions = computed(() => {
  const set = new Set<string>();
  for (const acc of adAccounts.value) {
    if (acc.brand && acc.brand.trim() !== '') {
      set.add(acc.brand.trim());
    }
  }
  for (const cmp of campaigns.value) {
    if (cmp.brand && cmp.brand.trim() !== '') {
      set.add(cmp.brand.trim());
    }
  }
  return Array.from(set)
    .sort()
    .map((brand) => ({ value: brand, label: brand }));
});

const campaignTypeOptions = computed(() => [
  { value: 'sponsored_products', label: t('ads.campaigns.types.sponsored_products') },
  { value: 'sponsored_brands', label: t('ads.campaigns.types.sponsored_brands') },
  { value: 'sponsored_videos', label: t('ads.campaigns.types.sponsored_videos') },
  { value: 'dss', label: t('ads.campaigns.types.dss') },
]);

const statusOptions = computed(() => [
  { value: 'enabled', label: t('ads.common.statuses.enabled') },
  { value: 'paused', label: t('ads.common.statuses.paused') },
  { value: 'scheduled', label: t('ads.common.statuses.scheduled') },
  { value: 'ended', label: t('ads.common.statuses.ended') },
  { value: 'proposal', label: t('ads.common.statuses.proposal') },
]);

const inlineStatusOptions = computed(() => [
  { value: 'enabled', label: t('ads.common.statuses.enabled') },
  { value: 'paused', label: t('ads.common.statuses.paused') },
  { value: 'scheduled', label: t('ads.common.statuses.scheduled') },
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

const mockFaultOptions = computed(() => [
  { value: '', label: t('ads.common.faultNone') },
  { value: 'transient_once', label: t('ads.common.faultTransientOnce') },
  { value: 'rate_limit', label: t('ads.common.faultRateLimit') },
  { value: 'reject', label: t('ads.common.faultReject') },
]);

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
}));

const selectedNumericIds = computed<number[]>(() =>
  selectedRowKeys.value.map((k) => Number(k)).filter((n) => Number.isFinite(n) && n > 0),
);

const columns = computed<Array<ProTableColumn<AdCampaignItem>>>(() => [
  {
    key: 'name',
    title: t('ads.campaigns.name'),
    dataIndex: 'name',
    width: 240,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'ad_account_name',
    title: t('ads.common.adAccount'),
    width: 190,
  },
  {
    key: 'campaign_type',
    title: t('ads.campaigns.campaignType'),
    width: 195,
  },
  {
    key: 'status',
    title: t('ads.common.status'),
    dataIndex: 'status',
    width: 145,
  },
  {
    key: 'daily_budget',
    title: t('ads.campaigns.dailyBudget'),
    dataIndex: 'daily_budget',
    width: 140,
    isNumeric: true,
  },
  {
    key: 'total_budget',
    title: t('ads.campaigns.totalBudget'),
    dataIndex: 'total_budget',
    width: 130,
    isNumeric: true,
  },
  {
    key: 'sync_state',
    title: t('ads.common.syncState'),
    dataIndex: 'sync_state',
    width: 165,
  },
  {
    key: 'ad_groups_count',
    title: t('ads.campaigns.adGroupsCount'),
    dataIndex: 'ad_groups_count',
    width: 100,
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
    key: 'tacos',
    title: t('ads.metrics.tacos'),
    width: 95,
    isNumeric: true,
    defaultVisible: false,
  },
  {
    key: 'date_range',
    title: t('ads.common.dateRange'),
    width: 180,
    defaultVisible: false,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 245,
    fixed: 'right',
    hideable: false,
  },
]);

function asCampaign(record: unknown): AdCampaignItem {
  return record as AdCampaignItem;
}

function buildQueryParams(): CampaignListQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    keyword: filters.keyword.trim() || undefined,
    ad_account_id: filters.ad_account_id,
    account_type: filters.account_type,
    marketplace: filters.marketplace,
    brand: filters.brand,
    campaign_type: filters.campaign_type,
    status: filters.status,
    sync_state: filters.sync_state,
    attribution_window: attributionWindow.value,
    display_currency: displayCurrency.value,
  };
}

async function loadAdAccounts(): Promise<void> {
  if (requiresTenantSelection.value || !authStore.hasPermission('settings.ad_accounts.view')) {
    return;
  }
  try {
    const res = await fetchAdAccounts({ per_page: 200 });
    adAccounts.value = res.items;
  } catch {
    // Non-critical reference list
  }
}

async function loadCampaigns(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchCampaigns(buildQueryParams(), {
      attributionWindow: attributionWindow.value,
      displayCurrency: displayCurrency.value,
    });
    campaigns.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadCampaigns();
}

function handleReset(): void {
  filters.keyword = '';
  filters.ad_account_id = undefined;
  filters.account_type = undefined;
  filters.marketplace = undefined;
  filters.brand = undefined;
  filters.campaign_type = undefined;
  filters.status = undefined;
  filters.sync_state = undefined;
  filters.page = 1;
  void loadCampaigns();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadCampaigns();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function replaceRow(updated: AdCampaignItem): void {
  const idx = campaigns.value.findIndex((item) => item.id === updated.id);
  if (idx !== -1) {
    const next = [...campaigns.value];
    next[idx] = {
      ...next[idx],
      ...updated,
      metrics: updated.metrics ?? next[idx].metrics,
    };
    campaigns.value = next;
  }
}

function minBudgetForCampaign(record: AdCampaignItem): number {
  if (record.campaign_type === 'sponsored_products') {
    return 10;
  }
  if (record.campaign_type === 'dss') {
    return 25;
  }
  return 50;
}

function showApprovalInterceptedNotification(result: ApprovalInterceptedResult): void {
  notification.warning({
    message: t('approvals.messages.interceptedTitle'),
    description: t('approvals.messages.interceptedDesc', {
      id: result.approval_request.id,
    }),
    duration: 6,
    btn: () =>
      h(
        Button,
        {
          type: 'link',
          size: 'small',
          onClick: () => {
            void router.push('/approvals/requests');
          },
        },
        () => t('approvals.messages.interceptedActionLink'),
      ),
  });
}

async function handleInlineUpdate(
  record: AdCampaignItem,
  field: 'daily_budget' | 'status',
  nextValue: string | number,
): Promise<void> {
  if (!canManage.value) {
    return;
  }
  const prevBudget = record.daily_budget;
  const prevStatus = record.status;
  const prevSyncState = record.sync_state;
  const prevSyncError = record.sync_error;

  if (field === 'daily_budget') {
    record.daily_budget = nextValue;
  } else {
    record.status = String(nextValue);
  }
  record.sync_state = 'pending';
  record.sync_error = null;

  try {
    const res = (await inlineUpdateCampaign(
      record.id,
      {
        field,
        value: nextValue,
        idempotency_key: newIdempotencyKey(),
      },
      {
        attributionWindow: attributionWindow.value,
        displayCurrency: displayCurrency.value,
        mockFault: mockFault.value || undefined,
      },
    )) as AdCampaignItem | ApprovalInterceptedResult;

    if (isApprovalInterceptedResponse(res)) {
      record.daily_budget = prevBudget;
      record.status = prevStatus;
      record.sync_state = prevSyncState;
      record.sync_error = prevSyncError;
      showApprovalInterceptedNotification(res);
      void loadCampaigns();
      return;
    }

    replaceRow(res);
    if (res.sync_state === 'failed') {
      message.error(res.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.inlineEdit.saveSuccess'));
    }
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    if (apiErr.status === 429 || apiErr.code === 42901) {
      record.sync_state = 'failed';
      record.sync_error = apiErr.message || t('proTable.syncStates.syncErrorFallback');
      message.error(record.sync_error);
      void loadCampaigns();
    } else {
      record.daily_budget = prevBudget;
      record.status = prevStatus;
      record.sync_state = prevSyncState;
      record.sync_error = prevSyncError;
      message.error(apiErr.message || t('common.requestFailed'));
    }
  }
}

async function handleRetry(record: AdCampaignItem): Promise<void> {
  if (!canManage.value || retryingIds.value.has(record.id)) {
    return;
  }
  retryingIds.value = new Set([...retryingIds.value, record.id]);
  record.sync_state = 'pending';

  try {
    const updated = await retryCampaignSync(record.id, {
      attributionWindow: attributionWindow.value,
      displayCurrency: displayCurrency.value,
      mockFault: mockFault.value || undefined,
    });
    replaceRow(updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.syncStates.retrySuccess'));
    }
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    record.sync_state = 'failed';
    record.sync_error = apiErr.message || t('proTable.syncStates.syncErrorFallback');
    message.error(record.sync_error);
  } finally {
    const next = new Set(retryingIds.value);
    next.delete(record.id);
    retryingIds.value = next;
  }
}

function openCreateDrawer(): void {
  editingCampaign.value = null;
  formDrawerOpen.value = true;
}

function openEditDrawer(record: AdCampaignItem): void {
  editingCampaign.value = record;
  formDrawerOpen.value = true;
}

function openMultiplierDrawer(record: AdCampaignItem): void {
  multiplierCampaign.value = record;
  multiplierDrawerOpen.value = true;
}

function openCloneDrawer(record: AdCampaignItem): void {
  cloneSourceCampaign.value = record;
  cloneDrawerOpen.value = true;
}

function drillToAdGroups(record: AdCampaignItem): void {
  if (record.campaign_type === 'dss') {
    void router.push({
      path: '/ads/dss',
      query: { campaign_id: String(record.id) },
    });
    return;
  }
  void router.push({
    path: '/ads/ad-groups',
    query: { campaign_id: String(record.id) },
  });
}

function handleFormSaved(saved: AdCampaignItem): void {
  const existingIdx = campaigns.value.findIndex((c) => c.id === saved.id);
  if (existingIdx !== -1) {
    replaceRow(saved);
  } else {
    void loadCampaigns();
  }
}

function handleFormIntercepted(_res: ApprovalInterceptedResult): void {
  void loadCampaigns();
}

function handleMultipliersSaved(updated: AdCampaignItem): void {
  replaceRow(updated);
}

function handleCloned(): void {
  void loadCampaigns();
}

async function handleDelete(record: AdCampaignItem): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteCampaign(record.id);
    message.success(t('common.deleteSuccess'));
    if (campaigns.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadCampaigns();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

const batchOperationOptions = computed(() => [
  { value: 'enable' as const, label: t('ads.batch.enable') },
  { value: 'pause' as const, label: t('ads.batch.pause') },
  { value: 'adjust_budget' as const, label: t('ads.batch.adjustBudget') },
]);

const batchModeOptions = computed(() => [
  { value: 'fixed' as const, label: t('ads.batch.modeSetFixed') },
  { value: 'delta_percent' as const, label: t('ads.batch.modeAdjustPct') },
  { value: 'delta_fixed' as const, label: t('ads.batch.modeAdjustFixed') },
]);

const batchNeedsValue = computed(() => batchForm.operation === 'adjust_budget');
const batchPrecision = computed(() => (batchForm.mode === 'delta_percent' ? 2 : 2));
const batchMin = computed(() => {
  if (batchForm.mode === 'fixed') return 0.01;
  if (batchForm.mode === 'delta_percent') return -95;
  return -10000;
});
const batchMax = computed(() => (batchForm.mode === 'delta_percent' ? 1000 : 1000000));
const batchWillExecuteAsync = computed(
  () => selectedNumericIds.value.length > 100 || batchForm.forceAsync,
);
const currencySymbol = computed(() => getCurrencySymbol(displayCurrency.value));

function openBatchModal(): void {
  batchResultSummary.value = null;
  batchForm.operation = 'enable';
  batchForm.mode = 'delta_percent';
  batchForm.value = 10;
  batchForm.forceAsync = selectedNumericIds.value.length > 100;
  batchModalOpen.value = true;
}

function resolveCampaignBatchAction(): {
  action: BatchMutationAction;
  valueType?: BatchValueType;
} {
  if (batchForm.operation === 'enable') {
    return { action: 'enable' };
  }
  if (batchForm.operation === 'pause') {
    return { action: 'pause' };
  }
  if (batchForm.mode === 'fixed') {
    return { action: 'set_daily_budget', valueType: 'fixed' };
  }
  if (batchForm.mode === 'delta_percent') {
    return { action: 'adjust_daily_budget_pct', valueType: 'delta_percent' };
  }
  return { action: 'adjust_daily_budget_fixed', valueType: 'delta_fixed' };
}

async function handleExecuteBatch(): Promise<void> {
  if (batchSubmitting.value || selectedNumericIds.value.length === 0) {
    return;
  }
  if (
    batchNeedsValue.value &&
    (batchForm.value === null || !Number.isFinite(batchForm.value))
  ) {
    message.warning(t('proTable.inlineEdit.invalidValue'));
    return;
  }

  const { action, valueType } = resolveCampaignBatchAction();
  const payload: BatchMutationPayload = {
    ids: selectedNumericIds.value,
    action,
    ...(batchNeedsValue.value
      ? {
          value_type: valueType,
          value: batchForm.value,
        }
      : {}),
    force_async: batchForm.forceAsync || undefined,
  };

  batchSubmitting.value = true;
  try {
    const rawRes = (await batchCampaigns(
      payload,
      mockFault.value ? { mockFault: mockFault.value } : undefined,
    )) as BatchMutationResponse | ApprovalInterceptedResult;

    if (isApprovalInterceptedResponse(rawRes)) {
      batchModalOpen.value = false;
      selectedRowKeys.value = [];
      showApprovalInterceptedNotification(rawRes);
      await loadCampaigns();
      return;
    }

    batchResultSummary.value = rawRes;
    selectedRowKeys.value = [];
    await loadCampaigns();

    if (rawRes.mode === 'async') {
      message.success(
        t('ads.batch.asyncNotice', {
          taskId: rawRes.task_id ?? rawRes.task?.id ?? '--',
          total: rawRes.total,
        }),
      );
    } else if (rawRes.failed > 0) {
      message.warning(
        t('ads.batch.syncNotice', {
          succeeded: rawRes.succeeded,
          failed: rawRes.failed,
        }),
      );
    } else {
      message.success(
        t('ads.batch.syncNotice', {
          succeeded: rawRes.succeeded,
          failed: rawRes.failed,
        }),
      );
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    batchSubmitting.value = false;
  }
}

async function handleExport(format: ExportFormat): Promise<void> {
  if (exporting.value) {
    return;
  }
  exporting.value = true;
  try {
    const query = buildQueryParams();
    const task = await createExportTask({
      dataset: 'campaigns',
      format,
      filters: {
        keyword: query.keyword,
        ad_account_id: query.ad_account_id,
        account_type: query.account_type,
        marketplace: query.marketplace,
        brand: query.brand,
        campaign_type: query.campaign_type,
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

function campaignTypeColor(type: string): string {
  switch (type) {
    case 'sponsored_products':
      return 'blue';
    case 'sponsored_brands':
      return 'purple';
    case 'sponsored_videos':
      return 'cyan';
    case 'dss':
      return 'geekblue';
    default:
      return 'default';
  }
}

function statusTagColor(status: string): string {
  switch (status) {
    case 'enabled':
      return 'success';
    case 'paused':
      return 'default';
    case 'scheduled':
      return 'processing';
    case 'ended':
      return 'warning';
    default:
      return 'default';
  }
}

onMounted(async () => {
  await loadAdAccounts();
  await loadCampaigns();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('ads.campaigns.title') }}</h1>
        <p class="page-header-subtitle">{{ t('ads.campaigns.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'ads.campaigns.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('ads.campaigns.create') }}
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
        table-key="ads-campaigns"
        :columns="columns"
        :data-source="campaigns"
        :loading="loading"
        :pagination="paginationConfig"
        :selectable="canBatch"
        v-model:selected-row-keys="selectedRowKeys"
        :exporting="exporting"
        :scroll-x="2300"
        @refresh="loadCampaigns"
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
            class="filter-select-lg"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.account_type"
            :options="accountTypeOptions"
            :placeholder="t('ads.common.accountType')"
            allow-clear
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.marketplace"
            :options="marketplaceOptions"
            :placeholder="t('ads.common.marketplace')"
            allow-clear
            size="small"
            class="filter-select-xs"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.brand"
            :options="brandOptions"
            :placeholder="t('ads.common.brand')"
            allow-clear
            show-search
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.campaign_type"
            :options="campaignTypeOptions"
            :placeholder="t('ads.campaigns.campaignType')"
            allow-clear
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

          <a-button type="primary" size="small" @click="handleSearch">
            <template #icon><SearchOutlined /></template>
            {{ t('common.search') }}
          </a-button>
          <a-button size="small" @click="handleReset">
            {{ t('common.reset') }}
          </a-button>
        </template>

        <template #toolbar-extra>
          <div class="toolbar-extra-row">
            <div class="extra-control">
              <span class="extra-label">{{ t('ads.common.attributionWindow') }}:</span>
              <a-segmented
                v-model:value="attributionWindow"
                :options="windowOptions"
                size="small"
                @change="handleSearch"
              />
            </div>

            <div class="extra-control">
              <span class="extra-label">{{ t('ads.common.displayCurrency') }}:</span>
              <a-select
                v-model:value="displayCurrency"
                :options="currencyOptions"
                size="small"
                class="filter-select-sm"
                @change="handleSearch"
              />
            </div>

            <div class="extra-control">
              <span class="extra-label">{{ t('ads.common.mockFaultLabel') }}:</span>
              <a-select
                v-model:value="mockFault"
                :options="mockFaultOptions"
                size="small"
                class="filter-select-lg"
                :status="mockFault === 'rate_limit' || mockFault === 'reject' ? 'warning' : undefined"
              />
            </div>
          </div>
        </template>

        <template #batch-actions="{ selectedRowKeys: keys }">
          <a-button
            v-permission="['ads.campaigns.batch', 'ads.campaigns.manage']"
            type="primary"
            size="small"
            :disabled="keys.length === 0"
            @click="openBatchModal"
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
                  @click="drillToAdGroups(asCampaign(record))"
                >
                  {{ asCampaign(record).name }}
                </button>
                <ExternalChangeBadge
                  :externally-modified="asCampaign(record).externally_modified"
                  :summary="asCampaign(record).external_change_summary"
                />
              </div>
              <span class="entity-sub mono-text">{{ asCampaign(record).external_id }}</span>
            </div>
          </template>

          <template v-else-if="column.key === 'ad_account_name'">
            <div class="account-cell">
              <span class="account-name">
                {{ asCampaign(record).ad_account_name || `#${asCampaign(record).ad_account_id}` }}
              </span>
              <div class="account-badges">
                <a-tag v-if="asCampaign(record).account_type" color="blue" class="mini-tag">
                  {{ asCampaign(record).account_type === '1p_supplier' ? '1P' : '3P' }}
                </a-tag>
                <a-tag v-if="asCampaign(record).marketplace" color="geekblue" class="mini-tag mono-text">
                  {{ asCampaign(record).marketplace }}
                </a-tag>
                <span v-if="asCampaign(record).brand" class="brand-text">
                  {{ asCampaign(record).brand }}
                </span>
              </div>
            </div>
          </template>

          <template v-else-if="column.key === 'campaign_type'">
            <div class="type-cell">
              <a-tag :color="campaignTypeColor(asCampaign(record).campaign_type)" class="mini-tag">
                {{ t(`ads.campaigns.types.${asCampaign(record).campaign_type}`) }}
              </a-tag>
              <span class="targeting-sub">
                {{ t(`ads.campaigns.targetingTypes.${asCampaign(record).targeting_type}`) }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'status'">
            <InlineEditableCell
              v-if="
                canManage &&
                ['enabled', 'paused', 'scheduled'].includes(asCampaign(record).status)
              "
              :value="asCampaign(record).status"
              type="select"
              :options="inlineStatusOptions"
              :sync-state="asCampaign(record).sync_state"
              :sync-error="asCampaign(record).sync_error"
              :editable="canManage"
              @save="(val) => handleInlineUpdate(asCampaign(record), 'status', val)"
            />
            <a-tag v-else :color="statusTagColor(asCampaign(record).status)">
              {{ t(`ads.common.statuses.${asCampaign(record).status}`) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'daily_budget'">
            <InlineEditableCell
              :value="asCampaign(record).daily_budget"
              type="currency"
              :currency="asCampaign(record).currency || displayCurrency"
              :decimals="2"
              :min="minBudgetForCampaign(asCampaign(record))"
              :max="1000000"
              :step="5"
              :sync-state="asCampaign(record).sync_state"
              :sync-error="asCampaign(record).sync_error"
              :editable="canManage"
              @save="(val) => handleInlineUpdate(asCampaign(record), 'daily_budget', val)"
            />
          </template>

          <template v-else-if="column.key === 'total_budget'">
            <MetricNumber
              :value="asCampaign(record).total_budget"
              type="currency"
              :currency="asCampaign(record).currency || displayCurrency"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'sync_state'">
            <SyncStateBadge
              :state="asCampaign(record).sync_state"
              :error="asCampaign(record).sync_error"
              :retrying="retryingIds.has(asCampaign(record).id)"
              :last-synced-at="asCampaign(record).last_synced_at"
              :disabled="!canManage"
              @retry="handleRetry(asCampaign(record))"
            />
          </template>

          <template v-else-if="column.key === 'ad_groups_count'">
            <a-tooltip
              v-if="asCampaign(record).campaign_type === 'dss'"
              :title="t('ads.campaigns.lineItemsCount')"
            >
              <button
                type="button"
                class="count-link-btn tabular-nums"
                @click="drillToAdGroups(asCampaign(record))"
              >
                {{ asCampaign(record).dss_line_items_count ?? 0 }}
              </button>
            </a-tooltip>
            <button
              v-else
              type="button"
              class="count-link-btn tabular-nums"
              @click="drillToAdGroups(asCampaign(record))"
            >
              {{ asCampaign(record).ad_groups_count ?? 0 }}
            </button>
          </template>

          <template v-else-if="column.key === 'impressions'">
            <MetricNumber :value="asCampaign(record).metrics?.impressions" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'clicks'">
            <MetricNumber :value="asCampaign(record).metrics?.clicks" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'ctr'">
            <MetricNumber :value="asCampaign(record).metrics?.ctr" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'cpc'">
            <MetricNumber
              :value="asCampaign(record).metrics?.cpc"
              type="currency"
              :currency="asCampaign(record).metrics?.currency || displayCurrency"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'spend'">
            <MetricNumber
              :value="asCampaign(record).metrics?.spend"
              type="currency"
              :currency="asCampaign(record).metrics?.currency || displayCurrency"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'sales'">
            <MetricNumber
              :value="asCampaign(record).metrics?.sales"
              type="currency"
              :currency="asCampaign(record).metrics?.currency || displayCurrency"
              :advertised-sales="asCampaign(record).metrics?.advertised_sales"
              :other-sales="asCampaign(record).metrics?.other_sales"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'orders'">
            <MetricNumber :value="asCampaign(record).metrics?.orders" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'roas'">
            <MetricNumber
              :value="asCampaign(record).metrics?.roas"
              type="decimal"
              :decimals="2"
              suffix="x"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'acos'">
            <MetricNumber :value="asCampaign(record).metrics?.acos" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'tacos'">
            <MetricNumber :value="asCampaign(record).metrics?.tacos" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'date_range'">
            <span class="tabular-nums date-range-text">
              {{ asCampaign(record).start_date || '--' }} → {{ asCampaign(record).end_date || '∞' }}
            </span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <a-tooltip :title="t('ads.campaigns.multipliers')">
                <a-button
                  type="link"
                  size="small"
                  @click="openMultiplierDrawer(asCampaign(record))"
                >
                  <template #icon><SlidersOutlined /></template>
                </a-button>
              </a-tooltip>

              <a-tooltip
                :title="
                  asCampaign(record).campaign_type === 'dss'
                    ? t('ads.campaigns.manageLineItems')
                    : t('ads.adGroups.drilldown')
                "
              >
                <a-button
                  type="link"
                  size="small"
                  @click="drillToAdGroups(asCampaign(record))"
                >
                  <template #icon><GroupOutlined /></template>
                </a-button>
              </a-tooltip>

              <span v-permission="'ads.campaigns.manage'" class="row-actions">
                <a-tooltip :title="t('common.edit')">
                  <a-button
                    type="link"
                    size="small"
                    @click="openEditDrawer(asCampaign(record))"
                  >
                    <template #icon><EditOutlined /></template>
                  </a-button>
                </a-tooltip>

                <a-tooltip :title="t('ads.campaigns.clone')">
                  <a-button
                    type="link"
                    size="small"
                    @click="openCloneDrawer(asCampaign(record))"
                  >
                    <template #icon><CopyOutlined /></template>
                  </a-button>
                </a-tooltip>

                <a-popconfirm
                  :title="t('common.confirmDelete', { name: asCampaign(record).name })"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  @confirm="handleDelete(asCampaign(record))"
                >
                  <a-button
                    type="link"
                    size="small"
                    danger
                    :loading="deletingId === asCampaign(record).id"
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

    <CampaignFormDrawer
      v-model:open="formDrawerOpen"
      :campaign="editingCampaign"
      :ad-accounts="adAccounts"
      :default-ad-account-id="filters.ad_account_id"
      :warn-threshold="warnThreshold"
      :mock-fault="mockFault || undefined"
      @saved="handleFormSaved"
      @intercepted="handleFormIntercepted"
    />

    <CampaignMultiplierDrawer
      v-model:open="multiplierDrawerOpen"
      :campaign="multiplierCampaign"
      :warn-threshold="warnThreshold"
      :mock-fault="mockFault || undefined"
      @saved="handleMultipliersSaved"
    />

    <CampaignCloneDrawer
      v-model:open="cloneDrawerOpen"
      :campaign="cloneSourceCampaign"
      :ad-accounts="adAccounts"
      :mock-fault="mockFault || undefined"
      @cloned="handleCloned"
    />

    <a-modal
      v-model:open="batchModalOpen"
      :title="t('ads.batch.title')"
      :width="520"
      :destroy-on-close="true"
    >
      <div class="batch-modal-body">
        <div class="selection-banner">
          <ThunderboltOutlined class="banner-icon" />
          <span class="tabular-nums">
            {{ t('proTable.selectedCount', { count: selectedNumericIds.length }) }}
          </span>
        </div>

        <a-form layout="vertical">
          <a-form-item :label="t('ads.batch.title')">
            <a-select v-model:value="batchForm.operation" :options="batchOperationOptions" />
          </a-form-item>

          <template v-if="batchNeedsValue">
            <a-form-item :label="t('ads.batch.modeLabel')">
              <a-select v-model:value="batchForm.mode" :options="batchModeOptions" />
            </a-form-item>

            <a-form-item :label="t('ads.batch.valueLabel')">
              <a-input-number
                v-model:value="batchForm.value"
                :min="batchMin"
                :max="batchMax"
                :precision="batchPrecision"
                :step="batchForm.mode === 'delta_percent' ? 5 : 5"
                :prefix="batchForm.mode === 'delta_percent' ? undefined : currencySymbol"
                :addon-after="batchForm.mode === 'delta_percent' ? '%' : displayCurrency"
                class="full-width-input tabular-nums"
              />
            </a-form-item>
          </template>

          <a-form-item>
            <a-checkbox
              v-model:checked="batchForm.forceAsync"
              :disabled="selectedNumericIds.length > 100"
            >
              {{ t('ads.batch.forceAsync') }}
            </a-checkbox>
          </a-form-item>
        </a-form>

        <a-alert
          v-if="batchWillExecuteAsync && !batchResultSummary"
          type="info"
          show-icon
          :message="
            t('ads.batch.asyncNotice', {
              taskId: '--',
              total: selectedNumericIds.length,
            })
          "
        />

        <div v-if="batchResultSummary" class="batch-result-box">
          <a-alert
            v-if="batchResultSummary.mode === 'async'"
            type="info"
            show-icon
            :message="
              t('ads.batch.asyncNotice', {
                taskId: batchResultSummary.task_id ?? batchResultSummary.task?.id ?? '--',
                total: batchResultSummary.total,
              })
            "
          >
            <template #action>
              <a-button
                size="small"
                type="primary"
                ghost
                @click="
                  batchModalOpen = false;
                  void router.push('/tasks');
                "
              >
                {{ t('menu.asyncTasks') }}
              </a-button>
            </template>
          </a-alert>

          <template v-else>
            <a-alert
              :type="batchResultSummary.failed > 0 ? 'warning' : 'success'"
              show-icon
              :message="
                t('ads.batch.syncNotice', {
                  succeeded: batchResultSummary.succeeded,
                  failed: batchResultSummary.failed,
                })
              "
            >
              <template #icon>
                <ExclamationCircleOutlined v-if="batchResultSummary.failed > 0" />
                <CheckCircleOutlined v-else />
              </template>
            </a-alert>

            <div
              v-if="batchResultSummary.errors && batchResultSummary.errors.length > 0"
              class="batch-errors-list"
            >
              <div
                v-for="errItem in batchResultSummary.errors.slice(0, 8)"
                :key="errItem.id"
                class="batch-error-row"
              >
                <span class="mono-text">#{{ errItem.id }}</span>
                <span>{{ errItem.message }}</span>
              </div>
            </div>
          </template>
        </div>
      </div>

      <template #footer>
        <div class="modal-footer">
          <a-button @click="batchModalOpen = false">
            {{ batchResultSummary ? t('common.close') : t('common.cancel') }}
          </a-button>
          <a-button
            type="primary"
            :loading="batchSubmitting"
            :disabled="selectedNumericIds.length === 0"
            @click="handleExecuteBatch"
          >
            {{ t('ads.batch.confirmExecute') }}
          </a-button>
        </div>
      </template>
    </a-modal>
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

.filter-select-lg {
  width: 220px;
}

.filter-select {
  width: 165px;
}

.filter-select-sm {
  width: 120px;
}

.filter-select-xs {
  width: 90px;
}

.toolbar-extra-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 16px;
}

.extra-control {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.extra-label {
  font-size: 12px;
  font-weight: 500;
  color: var(--text-secondary);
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

.account-cell {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.account-name {
  font-size: 12px;
  font-weight: 500;
  color: var(--text-primary);
}

.account-badges {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}

.mini-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
}

.brand-text {
  font-size: 11px;
  color: var(--text-secondary);
}

.type-cell {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.targeting-sub {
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

.date-range-text {
  font-size: 12px;
  color: var(--text-secondary);
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}

.batch-modal-body {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.selection-banner {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--accent-primary);
  background-color: var(--accent-primary-soft);
  color: var(--accent-primary);
  font-weight: 600;
}

.banner-icon {
  font-size: 14px;
}

.full-width-input {
  width: 100%;
}

.full-width-input :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.batch-result-box {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.batch-errors-list {
  max-height: 160px;
  overflow-y: auto;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
  padding: 8px 10px;
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.batch-error-row {
  display: flex;
  gap: 8px;
  font-size: 12px;
  color: var(--status-danger);
}

.modal-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
