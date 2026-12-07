<script setup lang="ts">
import { computed, h, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { Key, TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  CheckCircleOutlined,
  DeleteOutlined,
  EditOutlined,
  ExclamationCircleOutlined,
  PlusOutlined,
  SearchOutlined,
  ThunderboltOutlined,
} from '@ant-design/icons-vue';
import { fetchCampaigns } from '@/api/ads';
import { fetchCreatives } from '@/api/creatives';
import {
  batchMutateDssLineItems,
  deleteDssLineItem,
  fetchDssLineItems,
  inlineUpdateDssLineItem,
  retryDssLineItemSync,
} from '@/api/dss';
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
  BatchMutationPayload,
  BatchMutationResponse,
  BatchValueType,
  DisplayCurrency,
  ExportFormat,
  ProTableColumn,
  ProTablePaginationConfig,
} from '@/types/phase2';
import type { AdCreativeItem } from '@/types/phase4';
import {
  DSS_AUDIENCE_SEGMENTS,
  DSS_PLACEMENT_SLOTS,
  isApprovalInterceptedResponse,
  type ApprovalInterceptedResult,
  type DssLineItem,
  type DssLineItemListQuery,
} from '@/types/phase5';
import {
  divideBigIntHalfUp,
  formatScaledInt,
  getCurrencySymbol,
  parseDecimalToScaledInt,
} from '@/utils/decimal';
import CampaignFormDrawer from './components/CampaignFormDrawer.vue';
import DssLineItemFormDrawer from './components/DssLineItemFormDrawer.vue';

type DssBatchAction =
  | 'enable'
  | 'pause'
  | 'set_cpm_bid'
  | 'adjust_cpm_bid_pct'
  | 'adjust_cpm_bid_fixed'
  | 'set_budget'
  | 'adjust_budget_pct'
  | 'adjust_budget_fixed';

const { t, te } = useI18n();
const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();

const loading = ref(false);
const exporting = ref(false);
const deletingId = ref<number | null>(null);
const retryingIds = ref<Set<number>>(new Set());

const lineItems = ref<DssLineItem[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);
const campaigns = ref<AdCampaignItem[]>([]);
const creatives = ref<AdCreativeItem[]>([]);
const total = ref(0);
const lastPage = ref(1);
const selectedRowKeys = ref<Key[]>([]);

const formDrawerOpen = ref(false);
const editingLineItem = ref<DssLineItem | null>(null);
const campaignDrawerOpen = ref(false);

const batchModalOpen = ref(false);
const batchSubmitting = ref(false);
const batchResultSummary = ref<BatchMutationResponse | null>(null);
const batchForm = reactive<{
  action: DssBatchAction;
  value: number | null;
  forceAsync: boolean;
}>({
  action: 'enable',
  value: 10,
  forceAsync: false,
});

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('ads.dss.manage'));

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
  audience_segment: string | undefined;
  placement_slot: string | undefined;
  externally_modified: boolean;
  page: number;
  per_page: number;
}>({
  keyword: '',
  ad_account_id: undefined,
  campaign_id: parseRouteCampaignId(),
  status: undefined,
  sync_state: undefined,
  audience_segment: undefined,
  placement_slot: undefined,
  externally_modified: false,
  page: 1,
  per_page: 20,
});

const accountOptions = computed(() =>
  adAccounts.value.map((acc) => ({
    value: acc.id,
    label: `${acc.name} (${acc.account_type === '1p_supplier' ? '1P' : '3P'} · ${acc.marketplace})`,
  })),
);

const dssCampaignOptions = computed(() =>
  campaigns.value
    .filter((c) => c.campaign_type === 'dss')
    .filter((c) => !filters.ad_account_id || c.ad_account_id === filters.ad_account_id)
    .map((c) => ({
      value: c.id,
      label: c.ad_account_name ? `${c.name} (${c.ad_account_name})` : c.name,
    })),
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

const audienceSegmentOptions = computed(() =>
  DSS_AUDIENCE_SEGMENTS.map((seg) => ({
    value: seg,
    label: te(`dss.audienceSegments.${seg}`) ? t(`dss.audienceSegments.${seg}`) : seg,
  })),
);

const placementSlotOptions = computed(() =>
  DSS_PLACEMENT_SLOTS.map((slot) => ({
    value: slot,
    label: te(`dss.placementSlots.${slot}`) ? t(`dss.placementSlots.${slot}`) : slot,
  })),
);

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

const visibleLineItems = computed<DssLineItem[]>(() => {
  if (!filters.audience_segment) {
    return lineItems.value;
  }
  const seg = filters.audience_segment;
  return lineItems.value.filter(
    (item) => Array.isArray(item.audience_segments) && item.audience_segments.includes(seg),
  );
});

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total:
    filters.audience_segment && lastPage.value === 1
      ? visibleLineItems.value.length
      : total.value,
}));

const selectedNumericIds = computed<number[]>(() =>
  selectedRowKeys.value.map((k) => Number(k)).filter((n) => Number.isFinite(n) && n > 0),
);

const summaryKpis = computed(() => {
  let totalImpressions = 0n;
  let totalClicks = 0n;
  let totalSpend2 = 0n;
  let totalSales2 = 0n;

  for (const item of visibleLineItems.value) {
    const m = item.metrics;
    if (!m) {
      continue;
    }
    const impr = Number(m.impressions ?? 0);
    if (Number.isFinite(impr) && impr > 0) {
      totalImpressions += BigInt(Math.round(impr));
    }
    const clk = Number(m.clicks ?? 0);
    if (Number.isFinite(clk) && clk > 0) {
      totalClicks += BigInt(Math.round(clk));
    }
    const spendScaled = parseDecimalToScaledInt(m.spend, 2);
    if (spendScaled !== null) {
      totalSpend2 += spendScaled;
    }
    const salesScaled = parseDecimalToScaledInt(m.sales, 2);
    if (salesScaled !== null) {
      totalSales2 += salesScaled;
    }
  }

  let avgCpm = '0.0000';
  if (totalImpressions > 0n) {
    // spend is scaled by 10^2; CPM(scale 4) = (spend2 * 10^2 * 1000 * 10^4) / impressions / 10^2
    // => divideBigIntHalfUp(totalSpend2 * 1000n * 100n, totalImpressions) gives scale 4
    const cpmScaled4 = divideBigIntHalfUp(totalSpend2 * 100_000n, totalImpressions);
    avgCpm = formatScaledInt(cpmScaled4, 4, false);
  }

  let roas = '0.00';
  if (totalSpend2 > 0n) {
    const roasScaled2 = divideBigIntHalfUp(totalSales2 * 100n, totalSpend2);
    roas = formatScaledInt(roasScaled2, 2, false);
  }

  return {
    impressions: totalImpressions.toString(),
    clicks: totalClicks.toString(),
    spend: formatScaledInt(totalSpend2, 2, false),
    avgCpm,
    sales: formatScaledInt(totalSales2, 2, false),
    roas,
  };
});

const batchActionOptions = computed(() => [
  { value: 'enable' as const, label: t('ads.batch.enable') },
  { value: 'pause' as const, label: t('ads.batch.pause') },
  { value: 'set_cpm_bid' as const, label: t('dss.batch.setCpmBid') },
  { value: 'adjust_cpm_bid_pct' as const, label: t('dss.batch.adjustCpmBidPct') },
  { value: 'adjust_cpm_bid_fixed' as const, label: t('dss.batch.adjustCpmBidFixed') },
  { value: 'set_budget' as const, label: t('dss.batch.setBudget') },
  { value: 'adjust_budget_pct' as const, label: t('dss.batch.adjustBudgetPct') },
  { value: 'adjust_budget_fixed' as const, label: t('dss.batch.adjustBudgetFixed') },
]);

const batchNeedsValue = computed(
  () => batchForm.action !== 'enable' && batchForm.action !== 'pause',
);

const batchIsPercent = computed(() => batchForm.action.endsWith('_pct'));
const batchIsFixedDelta = computed(() => batchForm.action.endsWith('_fixed'));
const batchIsCpmBid = computed(() => batchForm.action.includes('cpm_bid'));

const batchPrecision = computed(() => {
  if (batchIsPercent.value) {
    return 2;
  }
  return batchIsCpmBid.value ? 4 : 2;
});

const batchMin = computed(() => {
  if (batchIsPercent.value) {
    return -95;
  }
  if (batchIsFixedDelta.value) {
    return -10000;
  }
  return batchIsCpmBid.value ? 2 : 50;
});

const batchMax = computed(() => (batchIsPercent.value ? 1000 : 10000000));
const batchWillExecuteAsync = computed(
  () => selectedNumericIds.value.length > 100 || batchForm.forceAsync,
);
const currencySymbol = computed(() => getCurrencySymbol(displayCurrency.value));

const columns = computed<Array<ProTableColumn<DssLineItem>>>(() => [
  {
    key: 'name',
    title: t('dss.fields.name'),
    dataIndex: 'name',
    width: 260,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'campaign_name',
    title: t('dss.fields.campaign'),
    dataIndex: 'campaign_name',
    width: 195,
  },
  {
    key: 'ad_account_name',
    title: t('ads.common.adAccount'),
    width: 175,
  },
  {
    key: 'audience_segments',
    title: t('dss.fields.audienceSegments'),
    width: 220,
  },
  {
    key: 'placement_slots',
    title: t('dss.fields.placementSlots'),
    width: 210,
  },
  {
    key: 'creative_name',
    title: t('dss.fields.creative'),
    width: 195,
  },
  {
    key: 'status',
    title: t('dss.fields.status'),
    dataIndex: 'status',
    width: 130,
  },
  {
    key: 'cpm_bid',
    title: t('dss.fields.cpmBid'),
    dataIndex: 'cpm_bid',
    width: 135,
    isNumeric: true,
  },
  {
    key: 'budget',
    title: t('dss.fields.budget'),
    dataIndex: 'budget',
    width: 145,
    isNumeric: true,
  },
  {
    key: 'impressions',
    title: t('ads.metrics.impressions'),
    width: 115,
    isNumeric: true,
  },
  {
    key: 'clicks',
    title: t('ads.metrics.clicks'),
    width: 95,
    isNumeric: true,
  },
  {
    key: 'spend',
    title: t('ads.metrics.spend'),
    width: 120,
    isNumeric: true,
  },
  {
    key: 'cpm',
    title: t('dss.metrics.cpm'),
    width: 115,
    isNumeric: true,
  },
  {
    key: 'sales',
    title: t('ads.metrics.sales'),
    width: 130,
    isNumeric: true,
  },
  {
    key: 'roas',
    title: t('ads.metrics.roas'),
    width: 95,
    isNumeric: true,
  },
  {
    key: 'sync_state',
    title: t('ads.common.syncState'),
    dataIndex: 'sync_state',
    width: 165,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 120,
    fixed: 'right',
    hideable: false,
  },
]);

function asItem(record: unknown): DssLineItem {
  return record as DssLineItem;
}

function buildQueryParams(): DssLineItemListQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    keyword: filters.keyword.trim() || undefined,
    ad_account_id: filters.ad_account_id,
    campaign_id: filters.campaign_id,
    status: filters.status,
    sync_state: filters.sync_state,
    audience_segment: filters.audience_segment,
    placement_slot: filters.placement_slot,
    externally_modified: filters.externally_modified ? true : undefined,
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
      fetchAdAccounts({ per_page: 100 })
        .then((res) => {
          adAccounts.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (authStore.hasPermission('ads.campaigns.view')) {
    tasks.push(
      fetchCampaigns({ per_page: 100, campaign_type: 'dss' })
        .then((res) => {
          campaigns.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (authStore.hasPermission('ads.creatives.view')) {
    tasks.push(
      fetchCreatives({ per_page: 100, creative_type: 'dss_display' })
        .then((res) => {
          creatives.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  await Promise.allSettled(tasks);
}

async function loadLineItems(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchDssLineItems(buildQueryParams(), {
      attributionWindow: attributionWindow.value,
      displayCurrency: displayCurrency.value,
    });
    lineItems.value = res.items;
    total.value = res.pagination.total;
    lastPage.value = res.pagination.last_page;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadLineItems();
}

function handleReset(): void {
  filters.keyword = '';
  filters.ad_account_id = undefined;
  filters.campaign_id = undefined;
  filters.status = undefined;
  filters.sync_state = undefined;
  filters.audience_segment = undefined;
  filters.placement_slot = undefined;
  filters.externally_modified = false;
  filters.page = 1;
  if (route.query.campaign_id) {
    void router.replace({ path: '/ads/dss', query: {} });
  }
  void loadLineItems();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadLineItems();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function replaceRow(updated: DssLineItem): void {
  const idx = lineItems.value.findIndex((item) => item.id === updated.id);
  if (idx !== -1) {
    const next = [...lineItems.value];
    next[idx] = {
      ...next[idx],
      ...updated,
      metrics: updated.metrics ?? next[idx].metrics,
    };
    lineItems.value = next;
  }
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
  record: DssLineItem,
  field: 'cpm_bid' | 'budget' | 'status',
  nextValue: string | number,
): Promise<void> {
  if (!canManage.value) {
    return;
  }
  const prevCpmBid = record.cpm_bid;
  const prevBudget = record.budget;
  const prevStatus = record.status;
  const prevSyncState = record.sync_state;
  const prevSyncError = record.sync_error;

  if (field === 'cpm_bid') {
    record.cpm_bid = nextValue;
  } else if (field === 'budget') {
    record.budget = nextValue;
  } else {
    record.status = String(nextValue);
  }
  record.sync_state = 'pending';
  record.sync_error = null;

  try {
    const res = await inlineUpdateDssLineItem(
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
    );

    if (isApprovalInterceptedResponse(res)) {
      record.cpm_bid = prevCpmBid;
      record.budget = prevBudget;
      record.status = prevStatus;
      record.sync_state = prevSyncState;
      record.sync_error = prevSyncError;
      showApprovalInterceptedNotification(res);
      void loadLineItems();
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
      void loadLineItems();
    } else {
      record.cpm_bid = prevCpmBid;
      record.budget = prevBudget;
      record.status = prevStatus;
      record.sync_state = prevSyncState;
      record.sync_error = prevSyncError;
      message.error(apiErr.message || t('common.requestFailed'));
    }
  }
}

async function handleRetry(record: DssLineItem): Promise<void> {
  if (!canManage.value || retryingIds.value.has(record.id)) {
    return;
  }
  retryingIds.value = new Set([...retryingIds.value, record.id]);
  record.sync_state = 'pending';

  try {
    const updated = await retryDssLineItemSync(record.id, {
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
  editingLineItem.value = null;
  formDrawerOpen.value = true;
}

function openEditDrawer(record: DssLineItem): void {
  editingLineItem.value = record;
  formDrawerOpen.value = true;
}

function openCreateDssCampaignDrawer(): void {
  campaignDrawerOpen.value = true;
}

function handleLineItemSaved(saved: DssLineItem): void {
  const existingIdx = lineItems.value.findIndex((item) => item.id === saved.id);
  if (existingIdx !== -1) {
    replaceRow(saved);
  } else {
    void loadLineItems();
  }
}

function handleLineItemIntercepted(_res: ApprovalInterceptedResult): void {
  void loadLineItems();
}

async function handleDssCampaignSaved(saved: AdCampaignItem): Promise<void> {
  if (saved.campaign_type === 'dss' && !campaigns.value.some((c) => c.id === saved.id)) {
    campaigns.value = [saved, ...campaigns.value];
  }
  await loadReferenceData();
}

async function handleDelete(record: DssLineItem): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteDssLineItem(record.id);
    message.success(t('common.deleteSuccess'));
    if (lineItems.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadLineItems();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

function openBatchModal(initialAction: DssBatchAction = 'enable'): void {
  batchResultSummary.value = null;
  batchForm.action = initialAction;
  batchForm.value = initialAction === 'set_cpm_bid'
    ? 5
    : initialAction === 'set_budget'
      ? 500
      : 10;
  batchForm.forceAsync = selectedNumericIds.value.length > 100;
  batchModalOpen.value = true;
}

function resolveBatchValueType(action: DssBatchAction): BatchValueType | undefined {
  if (action === 'enable' || action === 'pause') {
    return undefined;
  }
  if (action.endsWith('_pct')) {
    return 'delta_percent';
  }
  if (action.endsWith('_fixed')) {
    return 'delta_fixed';
  }
  return 'fixed';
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

  const valueType = resolveBatchValueType(batchForm.action);
  const payload: BatchMutationPayload = {
    ids: selectedNumericIds.value,
    action: batchForm.action,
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
    const rawRes = (await batchMutateDssLineItems(payload, {
      mockFault: mockFault.value || undefined,
    })) as BatchMutationResponse | ApprovalInterceptedResult;

    if (isApprovalInterceptedResponse(rawRes)) {
      batchModalOpen.value = false;
      selectedRowKeys.value = [];
      showApprovalInterceptedNotification(rawRes);
      await loadLineItems();
      return;
    }

    batchResultSummary.value = rawRes;
    selectedRowKeys.value = [];
    await loadLineItems();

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
      dataset: 'dss_line_items',
      format,
      filters: {
        keyword: query.keyword,
        ad_account_id: query.ad_account_id,
        campaign_id: query.campaign_id,
        status: query.status,
        sync_state: query.sync_state,
        audience_segment: query.audience_segment,
        placement_slot: query.placement_slot,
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

function resolveSegmentLabel(seg: string): string {
  const key = `dss.audienceSegments.${seg}`;
  return te(key) ? t(key) : seg;
}

function resolveSlotLabel(slot: string): string {
  const key = `dss.placementSlots.${slot}`;
  return te(key) ? t(key) : slot;
}

function reviewStatusColor(status: string | null | undefined): string {
  switch (status) {
    case 'approved':
      return 'success';
    case 'pending_review':
      return 'processing';
    case 'rejected':
      return 'error';
    default:
      return 'default';
  }
}

function resolveReviewLabel(status: string | null | undefined): string {
  if (!status) {
    return '--';
  }
  const key = `creatives.statuses.${status}`;
  return te(key) ? t(key) : status;
}

watch(
  () => route.query.campaign_id,
  () => {
    const nextId = parseRouteCampaignId();
    if (nextId !== filters.campaign_id) {
      filters.campaign_id = nextId;
      filters.page = 1;
      void loadLineItems();
    }
  },
);

onMounted(async () => {
  await loadReferenceData();
  await loadLineItems();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('dss.title') }}</h1>
        <p class="page-header-subtitle">{{ t('dss.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'ads.campaigns.manage'"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDssCampaignDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ `${t('ads.campaigns.create')} (DSS)` }}
        </a-button>

        <a-button
          v-permission="'ads.dss.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('dss.create') }}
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
      <div class="dss-kpi-strip">
        <div class="b2b-card dss-kpi-card">
          <span class="dss-kpi-label">{{ t('ads.metrics.impressions') }}</span>
          <MetricNumber :value="summaryKpis.impressions" type="number" strong class="dss-kpi-val" />
        </div>
        <div class="b2b-card dss-kpi-card">
          <span class="dss-kpi-label">{{ t('ads.metrics.spend') }}</span>
          <MetricNumber
            :value="summaryKpis.spend"
            type="currency"
            :currency="displayCurrency"
            :decimals="2"
            strong
            class="dss-kpi-val"
          />
        </div>
        <div class="b2b-card dss-kpi-card is-cpm-card">
          <span class="dss-kpi-label">{{ t('dss.metrics.cpm') }}</span>
          <MetricNumber
            :value="summaryKpis.avgCpm"
            type="currency"
            :currency="displayCurrency"
            :decimals="4"
            strong
            class="dss-kpi-val"
          />
        </div>
        <div class="b2b-card dss-kpi-card">
          <span class="dss-kpi-label">{{ t('ads.metrics.clicks') }}</span>
          <MetricNumber :value="summaryKpis.clicks" type="number" strong class="dss-kpi-val" />
        </div>
        <div class="b2b-card dss-kpi-card">
          <span class="dss-kpi-label">{{ t('ads.metrics.sales') }}</span>
          <MetricNumber
            :value="summaryKpis.sales"
            type="currency"
            :currency="displayCurrency"
            :decimals="2"
            strong
            class="dss-kpi-val"
          />
        </div>
        <div class="b2b-card dss-kpi-card">
          <span class="dss-kpi-label">{{ t('ads.metrics.roas') }}</span>
          <MetricNumber
            :value="summaryKpis.roas"
            type="decimal"
            :decimals="2"
            suffix="x"
            strong
            class="dss-kpi-val"
          />
        </div>
      </div>

      <ProTable
        table-key="ads-dss-line-items"
        :columns="columns"
        :data-source="visibleLineItems"
        :loading="loading"
        :pagination="paginationConfig"
        :selectable="canManage"
        v-model:selected-row-keys="selectedRowKeys"
        :exporting="exporting"
        :scroll-x="2550"
        @refresh="loadLineItems"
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
            v-model:value="filters.campaign_id"
            :options="dssCampaignOptions"
            :placeholder="t('dss.fields.campaign')"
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
            :placeholder="t('dss.fields.status')"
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
            v-model:value="filters.audience_segment"
            :options="audienceSegmentOptions"
            :placeholder="t('dss.fields.audienceSegments')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select-lg"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.placement_slot"
            :options="placementSlotOptions"
            :placeholder="t('dss.fields.placementSlots')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select-lg"
            @change="handleSearch"
          />

          <a-checkbox
            v-model:checked="filters.externally_modified"
            class="ext-filter-check"
            @change="handleSearch"
          >
            {{ t('externalChange.badge') }}
          </a-checkbox>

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
          <div v-permission="'ads.dss.manage'" class="dss-batch-bar">
            <a-button
              size="small"
              :disabled="keys.length === 0"
              @click="openBatchModal('enable')"
            >
              {{ t('ads.batch.enable') }}
            </a-button>
            <a-button
              size="small"
              :disabled="keys.length === 0"
              @click="openBatchModal('pause')"
            >
              {{ t('ads.batch.pause') }}
            </a-button>
            <a-button
              size="small"
              type="primary"
              ghost
              :disabled="keys.length === 0"
              @click="openBatchModal('adjust_cpm_bid_pct')"
            >
              {{ t('dss.batch.adjustCpmBid') }}
            </a-button>
            <a-button
              size="small"
              type="primary"
              :disabled="keys.length === 0"
              @click="openBatchModal('adjust_budget_pct')"
            >
              {{ t('dss.batch.adjustBudget') }}
            </a-button>
          </div>
        </template>

        <template #emptyText>
          <a-empty :description="t('dss.empty')" />
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <div class="name-cell">
              <div class="name-title-row">
                <button
                  v-if="canManage"
                  type="button"
                  class="entity-link-btn"
                  @click="openEditDrawer(asItem(record))"
                >
                  {{ asItem(record).name }}
                </button>
                <span v-else class="entity-plain-name">{{ asItem(record).name }}</span>

                <ExternalChangeBadge
                  :externally-modified="asItem(record).externally_modified"
                  :summary="asItem(record).external_change_summary"
                />
              </div>
              <span class="entity-sub mono-text">{{ asItem(record).external_id }}</span>
            </div>
          </template>

          <template v-else-if="column.key === 'campaign_name'">
            <div class="campaign-cell">
              <span class="campaign-name">
                {{ asItem(record).campaign_name || `#${asItem(record).campaign_id}` }}
              </span>
              <a-tag color="geekblue" class="mini-tag">CPM</a-tag>
            </div>
          </template>

          <template v-else-if="column.key === 'ad_account_name'">
            <div class="account-cell">
              <span class="account-name">
                {{ asItem(record).ad_account_name || `#${asItem(record).ad_account_id}` }}
              </span>
              <a-tag v-if="asItem(record).marketplace" color="blue" class="mini-tag mono-text">
                {{ asItem(record).marketplace }}
              </a-tag>
            </div>
          </template>

          <template v-else-if="column.key === 'audience_segments'">
            <div class="tags-wrap">
              <a-tag
                v-for="seg in asItem(record).audience_segments"
                :key="seg"
                color="purple"
                class="mini-tag"
              >
                {{ resolveSegmentLabel(seg) }}
              </a-tag>
              <span v-if="!asItem(record).audience_segments?.length" class="muted-dash">--</span>
            </div>
          </template>

          <template v-else-if="column.key === 'placement_slots'">
            <div class="tags-wrap">
              <a-tag
                v-for="slot in asItem(record).placement_slots"
                :key="slot"
                color="cyan"
                class="mini-tag"
              >
                {{ resolveSlotLabel(slot) }}
              </a-tag>
              <span v-if="!asItem(record).placement_slots?.length" class="muted-dash">--</span>
            </div>
          </template>

          <template v-else-if="column.key === 'creative_name'">
            <div v-if="asItem(record).creative_id" class="creative-cell">
              <span class="creative-title">
                {{ asItem(record).creative_name || `#${asItem(record).creative_id}` }}
              </span>
              <a-tag
                v-if="asItem(record).creative_review_status"
                :color="reviewStatusColor(asItem(record).creative_review_status)"
                class="mini-tag"
              >
                {{ resolveReviewLabel(asItem(record).creative_review_status) }}
              </a-tag>
            </div>
            <span v-else class="muted-dash">{{ t('dss.fields.noCreative') }}</span>
          </template>

          <template v-else-if="column.key === 'status'">
            <InlineEditableCell
              :value="asItem(record).status"
              type="select"
              :options="statusOptions"
              :sync-state="asItem(record).sync_state"
              :sync-error="asItem(record).sync_error"
              :editable="canManage"
              @save="(val) => handleInlineUpdate(asItem(record), 'status', val)"
            />
          </template>

          <template v-else-if="column.key === 'cpm_bid'">
            <InlineEditableCell
              :value="asItem(record).cpm_bid"
              type="currency"
              :currency="asItem(record).currency || displayCurrency"
              :decimals="4"
              :min="2"
              :max="10000"
              :step="0.25"
              :sync-state="asItem(record).sync_state"
              :sync-error="asItem(record).sync_error"
              :editable="canManage"
              @save="(val) => handleInlineUpdate(asItem(record), 'cpm_bid', val)"
            />
          </template>

          <template v-else-if="column.key === 'budget'">
            <InlineEditableCell
              :value="asItem(record).budget"
              type="currency"
              :currency="asItem(record).currency || displayCurrency"
              :decimals="2"
              :min="50"
              :max="10000000"
              :step="25"
              :sync-state="asItem(record).sync_state"
              :sync-error="asItem(record).sync_error"
              :editable="canManage"
              @save="(val) => handleInlineUpdate(asItem(record), 'budget', val)"
            />
          </template>

          <template v-else-if="column.key === 'impressions'">
            <MetricNumber :value="asItem(record).metrics?.impressions" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'clicks'">
            <MetricNumber :value="asItem(record).metrics?.clicks" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'spend'">
            <MetricNumber
              :value="asItem(record).metrics?.spend"
              type="currency"
              :currency="asItem(record).metrics?.currency || displayCurrency"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'cpm'">
            <MetricNumber
              :value="asItem(record).metrics?.cpm"
              type="currency"
              :currency="asItem(record).metrics?.currency || displayCurrency"
              :decimals="4"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'sales'">
            <MetricNumber
              :value="asItem(record).metrics?.sales"
              type="currency"
              :currency="asItem(record).metrics?.currency || displayCurrency"
              :advertised-sales="asItem(record).metrics?.advertised_sales"
              :other-sales="asItem(record).metrics?.other_sales"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'roas'">
            <MetricNumber
              :value="asItem(record).metrics?.roas"
              type="decimal"
              :decimals="2"
              suffix="x"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'sync_state'">
            <SyncStateBadge
              :state="asItem(record).sync_state"
              :error="asItem(record).sync_error"
              :retrying="retryingIds.has(asItem(record).id)"
              :last-synced-at="asItem(record).last_synced_at"
              :disabled="!canManage"
              @retry="handleRetry(asItem(record))"
            />
          </template>

          <template v-else-if="column.key === 'actions'">
            <div v-permission="'ads.dss.manage'" class="row-actions">
              <a-tooltip :title="t('common.edit')">
                <a-button
                  type="link"
                  size="small"
                  @click="openEditDrawer(asItem(record))"
                >
                  <template #icon><EditOutlined /></template>
                </a-button>
              </a-tooltip>

              <a-popconfirm
                :title="t('common.confirmDelete', { name: asItem(record).name })"
                :ok-text="t('common.confirm')"
                :cancel-text="t('common.cancel')"
                @confirm="handleDelete(asItem(record))"
              >
                <a-button
                  type="link"
                  size="small"
                  danger
                  :loading="deletingId === asItem(record).id"
                >
                  <template #icon><DeleteOutlined /></template>
                </a-button>
              </a-popconfirm>
            </div>
          </template>
        </template>
      </ProTable>
    </template>

    <DssLineItemFormDrawer
      v-model:open="formDrawerOpen"
      :line-item="editingLineItem"
      :campaigns="campaigns"
      :creatives="creatives"
      :default-campaign-id="filters.campaign_id"
      :mock-fault="mockFault || undefined"
      @saved="handleLineItemSaved"
      @intercepted="handleLineItemIntercepted"
    />

    <CampaignFormDrawer
      v-model:open="campaignDrawerOpen"
      :campaign="null"
      :ad-accounts="adAccounts"
      :default-ad-account-id="filters.ad_account_id"
      default-campaign-type="dss"
      default-targeting-type="audience"
      :warn-threshold="warnThreshold"
      :mock-fault="mockFault || undefined"
      @saved="handleDssCampaignSaved"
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
            <a-select v-model:value="batchForm.action" :options="batchActionOptions" />
          </a-form-item>

          <a-form-item v-if="batchNeedsValue" :label="t('ads.batch.valueLabel')">
            <a-input-number
              v-model:value="batchForm.value"
              :min="batchMin"
              :max="batchMax"
              :precision="batchPrecision"
              :step="batchIsPercent ? 5 : batchIsCpmBid ? 0.25 : 25"
              :prefix="batchIsPercent ? undefined : currencySymbol"
              :addon-after="batchIsPercent ? '%' : displayCurrency"
              class="full-width-input tabular-nums"
            />
          </a-form-item>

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
  flex-wrap: wrap;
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

.dss-kpi-strip {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 10px;
}

@media (max-width: 1280px) {
  .dss-kpi-strip {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 680px) {
  .dss-kpi-strip {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.dss-kpi-card {
  padding: 10px 14px;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
}

.dss-kpi-card.is-cpm-card {
  border-top: 2px solid var(--accent-primary);
}

.dss-kpi-label {
  width: 100%;
  text-align: left;
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
}

.dss-kpi-val {
  font-size: 18px;
}

.filter-input {
  width: 185px;
}

.filter-select-lg {
  width: 210px;
}

.filter-select-sm {
  width: 120px;
}

.ext-filter-check {
  font-size: 12px;
  color: var(--text-secondary);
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

.dss-batch-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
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

.entity-plain-name {
  font-weight: 600;
  color: var(--text-primary);
}

.entity-sub {
  font-size: 11px;
  color: var(--text-muted);
}

.campaign-cell,
.account-cell,
.creative-cell {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 3px;
}

.campaign-name,
.account-name,
.creative-title {
  font-size: 12px;
  font-weight: 500;
  color: var(--text-primary);
}

.tags-wrap {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.mini-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
}

.muted-dash {
  font-size: 12px;
  color: var(--text-muted);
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
