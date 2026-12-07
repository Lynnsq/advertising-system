<script setup lang="ts">
import { computed, h, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import type { Key, TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  DeleteOutlined,
  EditOutlined,
  PlusOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import {
  createAdKeyword,
  deleteAdKeyword,
  fetchAdGroups,
  fetchAdKeywords,
  fetchCampaigns,
  inlineUpdateAdKeyword,
  retryAdKeywordSync,
  updateAdKeyword,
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
  AdGroupItem,
  AdKeywordCreatePayload,
  AdKeywordItem,
  AdKeywordListQuery,
  AdKeywordUpdatePayload,
  AttributionWindow,
  BatchMutationResponse,
  DisplayCurrency,
  ExportFormat,
  ProTableColumn,
  ProTablePaginationConfig,
} from '@/types/phase2';
import { formatCurrency } from '@/utils/decimal';
import BatchActionModal from './BatchActionModal.vue';

const props = withDefaults(
  defineProps<{
    adGroupId?: number;
    campaignId?: number;
    adAccountId?: number;
    campaignType?: string;
    targetingType?: string;
    adAccounts?: AdAccountItem[];
    campaigns?: AdCampaignItem[];
    adGroups?: AdGroupItem[];
    embedded?: boolean;
    attributionWindow?: AttributionWindow;
    displayCurrency?: DisplayCurrency;
  }>(),
  {
    adGroupId: undefined,
    campaignId: undefined,
    adAccountId: undefined,
    campaignType: undefined,
    targetingType: undefined,
    adAccounts: undefined,
    campaigns: undefined,
    adGroups: undefined,
    embedded: false,
    attributionWindow: undefined,
    displayCurrency: undefined,
  },
);

const emit = defineEmits<{
  'update:attributionWindow': [value: AttributionWindow];
  'update:displayCurrency': [value: DisplayCurrency];
  mutated: [];
}>();

const { t } = useI18n();
const router = useRouter();
const authStore = useAuthStore();

const loading = ref(false);
const exporting = ref(false);
const saving = ref(false);
const deletingId = ref<number | null>(null);
const retryingIds = ref<Set<number>>(new Set());

const keywords = ref<AdKeywordItem[]>([]);
const total = ref(0);
const selectedRowKeys = ref<Key[]>([]);
const batchModalOpen = ref(false);

const localAccounts = ref<AdAccountItem[]>([]);
const localCampaigns = ref<AdCampaignItem[]>([]);
const localAdGroups = ref<AdGroupItem[]>([]);

const activeWindow = ref<AttributionWindow>(props.attributionWindow ?? '14d');
const activeCurrency = ref<DisplayCurrency>(
  props.displayCurrency ??
    ((authStore.activeTenant?.default_currency as DisplayCurrency | undefined) || 'USD'),
);
const mockFault = ref<string>('');

const filters = reactive<{
  keyword: string;
  ad_account_id: number | undefined;
  campaign_id: number | undefined;
  ad_group_id: number | undefined;
  match_type: string | undefined;
  status: string | undefined;
  sync_state: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  ad_account_id: props.adAccountId,
  campaign_id: props.campaignId,
  ad_group_id: props.adGroupId,
  match_type: undefined,
  status: undefined,
  sync_state: undefined,
  page: 1,
  per_page: 20,
});

const drawerOpen = ref(false);
const editingKeyword = ref<AdKeywordItem | null>(null);
const formRef = ref<FormInstance>();
const formState = reactive<{
  ad_group_id: number | undefined;
  keyword_text: string;
  match_type: string;
  bid: number | null;
  status: string;
}>({
  ad_group_id: undefined,
  keyword_text: '',
  match_type: 'exact',
  bid: 0.5,
  status: 'enabled',
});

const canManage = computed(() => authStore.hasPermission('ads.keywords.manage'));
const resolvedAccounts = computed(() => props.adAccounts ?? localAccounts.value);
const resolvedCampaigns = computed(() => props.campaigns ?? localCampaigns.value);
const resolvedAdGroups = computed(() => props.adGroups ?? localAdGroups.value);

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

const matchTypeOptions = computed(() => [
  { value: 'exact', label: t('ads.keywords.matchTypes.exact') },
  { value: 'phrase', label: t('ads.keywords.matchTypes.phrase') },
  { value: 'broad', label: t('ads.keywords.matchTypes.broad') },
]);

const statusOptions = computed(() => [
  { value: 'enabled', label: t('ads.common.statuses.enabled') },
  { value: 'paused', label: t('ads.common.statuses.paused') },
]);

const syncStateOptions = computed(() => [
  { value: 'synced', label: t('proTable.syncStates.synced') },
  { value: 'pending', label: t('proTable.syncStates.pending') },
  { value: 'failed', label: t('proTable.syncStates.failed') },
]);

const accountOptions = computed(() =>
  resolvedAccounts.value.map((a) => ({
    value: a.id,
    label: `${a.name} (${a.external_id})`,
  })),
);

const campaignOptions = computed(() =>
  resolvedCampaigns.value
    .filter((c) => !filters.ad_account_id || c.ad_account_id === filters.ad_account_id)
    .map((c) => ({
      value: c.id,
      label: c.name,
    })),
);

const filterAdGroupOptions = computed(() =>
  resolvedAdGroups.value
    .filter((g) => !filters.campaign_id || g.campaign_id === filters.campaign_id)
    .map((g) => ({
      value: g.id,
      label: g.campaign_name ? `${g.name} (${g.campaign_name})` : g.name,
    })),
);

const formAdGroupOptions = computed(() => {
  const list = resolvedAdGroups.value.map((g) => ({
    value: g.id,
    label: g.campaign_name ? `${g.name} · ${g.campaign_name}` : g.name,
  }));
  const targetId = formState.ad_group_id;
  if (targetId && !list.some((opt) => opt.value === targetId)) {
    const label = editingKeyword.value?.ad_group_name || `#${targetId}`;
    list.unshift({ value: targetId, label });
  }
  return list;
});

function resolveMinBidForContext(campaignType?: string | null, targetingType?: string | null): number {
  if (campaignType === 'sponsored_brands' || campaignType === 'sponsored_videos') {
    return 0.5;
  }
  if (campaignType === 'sponsored_products' && targetingType === 'auto') {
    return 0.2;
  }
  return 0.3;
}

const formMinBid = computed<number>(() => {
  if (formState.ad_group_id) {
    const matchedGroup = resolvedAdGroups.value.find((g) => g.id === formState.ad_group_id);
    if (matchedGroup) {
      return resolveMinBidForContext(matchedGroup.campaign_type, matchedGroup.targeting_type);
    }
  }
  return resolveMinBidForContext(props.campaignType, props.targetingType);
});

const formMinBidHint = computed(() =>
  t('ads.multiplier.minBidHint', {
    minBid: formatCurrency(formMinBid.value, activeCurrency.value, 2),
  }),
);

function minBidForRecord(record: AdKeywordItem): number {
  const matchedGroup = resolvedAdGroups.value.find((g) => g.id === record.ad_group_id);
  if (matchedGroup) {
    return resolveMinBidForContext(matchedGroup.campaign_type, matchedGroup.targeting_type);
  }
  return resolveMinBidForContext(props.campaignType, props.targetingType);
}

const formRules = computed<Record<string, Rule[]>>(() => ({
  ad_group_id: [
    { required: true, message: t('ads.common.adGroup'), trigger: 'change' },
  ],
  keyword_text: [
    { required: true, message: t('ads.keywords.keywordPlaceholder'), trigger: 'blur' },
  ],
  match_type: [
    { required: true, message: t('ads.keywords.matchType'), trigger: 'change' },
  ],
  bid: [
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

const columns = computed<Array<ProTableColumn<AdKeywordItem>>>(() => {
  const cols: Array<ProTableColumn<AdKeywordItem>> = [
    {
      key: 'keyword_text',
      title: t('ads.keywords.keywordText'),
      dataIndex: 'keyword_text',
      width: 210,
      fixed: 'left',
      hideable: false,
    },
    {
      key: 'match_type',
      title: t('ads.keywords.matchType'),
      dataIndex: 'match_type',
      width: 140,
    },
  ];

  if (!props.embedded) {
    cols.push(
      {
        key: 'ad_account_name',
        title: t('ads.common.adAccount'),
        dataIndex: 'ad_account_name',
        width: 165,
        defaultVisible: true,
      },
      {
        key: 'campaign_name',
        title: t('ads.common.campaign'),
        dataIndex: 'campaign_name',
        width: 185,
        defaultVisible: true,
      },
      {
        key: 'ad_group_name',
        title: t('ads.common.adGroup'),
        dataIndex: 'ad_group_name',
        width: 170,
        defaultVisible: true,
      },
    );
  }

  cols.push(
    {
      key: 'status',
      title: t('ads.common.status'),
      dataIndex: 'status',
      width: 135,
    },
    {
      key: 'bid',
      title: t('ads.keywords.bid'),
      dataIndex: 'bid',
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
      width: 95,
      isNumeric: true,
      defaultVisible: !props.embedded,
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
      key: 'cvr',
      title: t('ads.metrics.cvr'),
      width: 95,
      isNumeric: true,
      defaultVisible: false,
    },
  );

  if (canManage.value) {
    cols.push({
      key: 'actions',
      title: t('common.actions'),
      width: 130,
      fixed: 'right',
      hideable: false,
    });
  }

  return cols;
});

function asKeyword(record: unknown): AdKeywordItem {
  return record as AdKeywordItem;
}

function buildQueryParams(): AdKeywordListQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    keyword: filters.keyword.trim() || undefined,
    ad_account_id: props.adAccountId ?? filters.ad_account_id,
    campaign_id: props.campaignId ?? filters.campaign_id,
    ad_group_id: props.adGroupId ?? filters.ad_group_id,
    match_type: filters.match_type,
    status: filters.status,
    sync_state: filters.sync_state,
    attribution_window: activeWindow.value,
    display_currency: activeCurrency.value,
  };
}

async function loadReferenceOptions(): Promise<void> {
  if (props.embedded) {
    return;
  }
  const tasks: Promise<void>[] = [];
  if (!props.adAccounts && authStore.hasPermission('settings.ad_accounts.view')) {
    tasks.push(
      fetchAdAccounts({ per_page: 200 })
        .then((res) => {
          localAccounts.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (!props.campaigns && authStore.hasPermission('ads.campaigns.view')) {
    tasks.push(
      fetchCampaigns({ per_page: 200 })
        .then((res) => {
          localCampaigns.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (!props.adGroups && authStore.hasPermission('ads.ad_groups.view')) {
    tasks.push(
      fetchAdGroups({ per_page: 200 })
        .then((res) => {
          localAdGroups.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  await Promise.allSettled(tasks);
}

async function loadKeywords(): Promise<void> {
  if (loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchAdKeywords(buildQueryParams(), {
      attributionWindow: activeWindow.value,
      displayCurrency: activeCurrency.value,
    });
    keywords.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadKeywords();
}

function handleReset(): void {
  filters.keyword = '';
  filters.ad_account_id = props.adAccountId;
  filters.campaign_id = props.campaignId;
  filters.ad_group_id = props.adGroupId;
  filters.match_type = undefined;
  filters.status = undefined;
  filters.sync_state = undefined;
  filters.page = 1;
  void loadKeywords();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadKeywords();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function handleWindowChange(val: unknown): void {
  if (val === '3d' || val === '14d' || val === '30d') {
    activeWindow.value = val;
    emit('update:attributionWindow', val);
    filters.page = 1;
    void loadKeywords();
  }
}

function handleCurrencyChange(val: unknown): void {
  if (val === 'USD' || val === 'CAD' || val === 'MXN') {
    activeCurrency.value = val;
    emit('update:displayCurrency', val);
    filters.page = 1;
    void loadKeywords();
  }
}

function replaceRow(updated: AdKeywordItem): void {
  const idx = keywords.value.findIndex((item) => item.id === updated.id);
  if (idx !== -1) {
    const next = [...keywords.value];
    next[idx] = {
      ...next[idx],
      ...updated,
      metrics: updated.metrics ?? next[idx].metrics,
    };
    keywords.value = next;
  }
}

async function handleInlineUpdate(
  record: AdKeywordItem,
  field: 'bid' | 'status',
  nextValue: string | number,
): Promise<void> {
  if (!canManage.value) {
    return;
  }
  const prevBid = record.bid;
  const prevStatus = record.status;
  const prevSyncState = record.sync_state;
  const prevSyncError = record.sync_error;

  // Optimistic update to pending
  if (field === 'bid') {
    record.bid = nextValue;
  } else {
    record.status = String(nextValue);
  }
  record.sync_state = 'pending';
  record.sync_error = null;

  try {
    const updated = await inlineUpdateAdKeyword(
      record.id,
      {
        field,
        value: nextValue,
        idempotency_key: newIdempotencyKey(),
      },
      {
        attributionWindow: activeWindow.value,
        displayCurrency: activeCurrency.value,
        mockFault: mockFault.value || undefined,
      },
    );

    replaceRow(updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.inlineEdit.saveSuccess'));
      emit('mutated');
    }
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    if (apiErr.status === 429 || apiErr.code === 42901) {
      record.sync_state = 'failed';
      record.sync_error = apiErr.message || t('proTable.syncStates.syncErrorFallback');
      message.error(record.sync_error);
      void loadKeywords();
    } else {
      record.bid = prevBid;
      record.status = prevStatus;
      record.sync_state = prevSyncState;
      record.sync_error = prevSyncError;
      message.error(apiErr.message || t('common.requestFailed'));
    }
  }
}

async function handleRetry(record: AdKeywordItem): Promise<void> {
  if (!canManage.value || retryingIds.value.has(record.id)) {
    return;
  }
  const nextSet = new Set(retryingIds.value);
  nextSet.add(record.id);
  retryingIds.value = nextSet;
  record.sync_state = 'pending';

  try {
    const updated = await retryAdKeywordSync(record.id, {
      attributionWindow: activeWindow.value,
      displayCurrency: activeCurrency.value,
      mockFault: mockFault.value || undefined,
    });
    replaceRow(updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.syncStates.retrySuccess'));
      emit('mutated');
    }
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    record.sync_state = 'failed';
    record.sync_error = apiErr.message || t('proTable.syncStates.syncErrorFallback');
    message.error(record.sync_error);
  } finally {
    const cleared = new Set(retryingIds.value);
    cleared.delete(record.id);
    retryingIds.value = cleared;
  }
}

function openCreateDrawer(): void {
  editingKeyword.value = null;
  formState.ad_group_id =
    props.adGroupId ?? filters.ad_group_id ?? resolvedAdGroups.value[0]?.id;
  formState.keyword_text = '';
  formState.match_type = 'exact';
  formState.bid = Math.max(0.5, formMinBid.value);
  formState.status = 'enabled';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: AdKeywordItem): void {
  editingKeyword.value = record;
  formState.ad_group_id = record.ad_group_id;
  formState.keyword_text = record.keyword_text;
  formState.match_type = record.match_type;
  formState.bid = Number(record.bid);
  formState.status = record.status;
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

async function handleSaveKeyword(): Promise<void> {
  if (saving.value) {
    return;
  }
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }
  if (!formState.ad_group_id || formState.bid === null) {
    return;
  }

  saving.value = true;
  try {
    const options = {
      attributionWindow: activeWindow.value,
      displayCurrency: activeCurrency.value,
      mockFault: mockFault.value || undefined,
    };

    if (editingKeyword.value) {
      const payload: AdKeywordUpdatePayload = {
        keyword_text: formState.keyword_text.trim(),
        match_type: formState.match_type,
        bid: formState.bid,
        status: formState.status,
      };
      const updated = await updateAdKeyword(editingKeyword.value.id, payload, options);
      replaceRow(updated);
      message.success(t('common.updateSuccess'));
    } else {
      const payload: AdKeywordCreatePayload = {
        ad_group_id: formState.ad_group_id,
        keyword_text: formState.keyword_text.trim(),
        match_type: formState.match_type,
        bid: formState.bid,
        status: formState.status,
      };
      await createAdKeyword(payload, options);
      message.success(t('common.createSuccess'));
      await loadKeywords();
    }

    drawerOpen.value = false;
    emit('mutated');
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: AdKeywordItem): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteAdKeyword(record.id);
    message.success(t('common.deleteSuccess'));
    if (keywords.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadKeywords();
    emit('mutated');
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

async function handleBatchCompleted(_res: BatchMutationResponse): Promise<void> {
  selectedRowKeys.value = [];
  await loadKeywords();
  emit('mutated');
}

async function handleExport(format: ExportFormat): Promise<void> {
  if (exporting.value) {
    return;
  }
  exporting.value = true;
  try {
    const query = buildQueryParams();
    const task = await createExportTask({
      dataset: 'keywords',
      format,
      filters: {
        keyword: query.keyword,
        ad_account_id: query.ad_account_id,
        campaign_id: query.campaign_id,
        ad_group_id: query.ad_group_id,
        match_type: query.match_type,
        status: query.status,
        sync_state: query.sync_state,
      },
      attribution_window: activeWindow.value,
      display_currency: activeCurrency.value,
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

function matchTypeTagColor(matchType: string): string {
  switch (matchType) {
    case 'exact':
      return 'blue';
    case 'phrase':
      return 'cyan';
    case 'broad':
      return 'purple';
    default:
      return 'default';
  }
}

watch(
  () => props.attributionWindow,
  (val) => {
    if (val && val !== activeWindow.value) {
      activeWindow.value = val;
      void loadKeywords();
    }
  },
);

watch(
  () => props.displayCurrency,
  (val) => {
    if (val && val !== activeCurrency.value) {
      activeCurrency.value = val;
      void loadKeywords();
    }
  },
);

watch(
  () => props.adGroupId,
  (nextId) => {
    filters.ad_group_id = nextId;
    filters.page = 1;
    selectedRowKeys.value = [];
    void loadKeywords();
  },
);

onMounted(async () => {
  await loadReferenceOptions();
  await loadKeywords();
});
</script>

<template>
  <div class="keywords-table-panel">
    <ProTable
      :table-key="embedded ? 'ads-adgroup-keywords' : 'ads-keywords'"
      :columns="columns"
      :data-source="keywords"
      :loading="loading"
      :pagination="paginationConfig"
      :selectable="canManage"
      v-model:selected-row-keys="selectedRowKeys"
      :exporting="exporting"
      :scroll-x="embedded ? 1320 : 1850"
      @refresh="loadKeywords"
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

        <template v-if="!embedded">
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
        </template>

        <a-select
          v-model:value="filters.match_type"
          :options="matchTypeOptions"
          :placeholder="t('ads.keywords.matchType')"
          allow-clear
          size="small"
          class="filter-select-sm"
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
          v-if="!embedded"
          v-model:value="filters.sync_state"
          :options="syncStateOptions"
          :placeholder="t('ads.common.syncState')"
          allow-clear
          size="small"
          class="filter-select-sm"
          @change="handleSearch"
        />

        <a-select
          :value="activeWindow"
          :options="windowOptions"
          size="small"
          class="filter-select-sm"
          @change="handleWindowChange"
        />

        <a-select
          :value="activeCurrency"
          :options="currencyOptions"
          size="small"
          class="filter-select-sm"
          @change="handleCurrencyChange"
        />

        <a-select
          v-if="!embedded"
          v-model:value="mockFault"
          :options="mockFaultOptions"
          size="small"
          class="filter-select"
          :aria-label="t('ads.common.mockFaultLabel')"
        />

        <a-button type="primary" size="small" @click="handleSearch">
          <template #icon><SearchOutlined /></template>
          {{ t('common.search') }}
        </a-button>
        <a-button size="small" @click="handleReset">
          {{ t('common.reset') }}
        </a-button>
      </template>

      <template #actions>
        <a-button
          v-permission="'ads.keywords.manage'"
          type="primary"
          size="small"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('ads.keywords.create') }}
        </a-button>
      </template>

      <template #batch-actions="{ selectedRowKeys: keys }">
        <a-button
          v-permission="'ads.keywords.manage'"
          type="primary"
          size="small"
          :disabled="keys.length === 0"
          @click="batchModalOpen = true"
        >
          {{ t('ads.batch.title') }}
        </a-button>
      </template>

      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'keyword_text'">
          <div class="keyword-cell">
            <div class="keyword-title-row">
              <span class="keyword-main">{{ asKeyword(record).keyword_text }}</span>
              <ExternalChangeBadge
                :externally-modified="asKeyword(record).externally_modified"
                :summary="asKeyword(record).external_change_summary"
              />
            </div>
            <span class="keyword-ext mono-text">{{ asKeyword(record).external_id }}</span>
          </div>
        </template>

        <template v-else-if="column.key === 'match_type'">
          <a-tag :color="matchTypeTagColor(asKeyword(record).match_type)">
            {{ t(`ads.keywords.matchTypes.${asKeyword(record).match_type}`) }}
          </a-tag>
        </template>

        <template v-else-if="column.key === 'status'">
          <InlineEditableCell
            :value="asKeyword(record).status"
            type="select"
            :options="statusOptions"
            :sync-state="asKeyword(record).sync_state"
            :sync-error="asKeyword(record).sync_error"
            :editable="canManage"
            @save="(val) => handleInlineUpdate(asKeyword(record), 'status', val)"
          />
        </template>

        <template v-else-if="column.key === 'bid'">
          <InlineEditableCell
            :value="asKeyword(record).bid"
            type="currency"
            :currency="asKeyword(record).currency || activeCurrency"
            :decimals="4"
            :min="minBidForRecord(asKeyword(record))"
            :max="1000"
            :step="0.05"
            :sync-state="asKeyword(record).sync_state"
            :sync-error="asKeyword(record).sync_error"
            :editable="canManage"
            @save="(val) => handleInlineUpdate(asKeyword(record), 'bid', val)"
          />
        </template>

        <template v-else-if="column.key === 'sync_state'">
          <SyncStateBadge
            :state="asKeyword(record).sync_state"
            :error="asKeyword(record).sync_error"
            :retrying="retryingIds.has(asKeyword(record).id)"
            :disabled="!canManage"
            @retry="handleRetry(asKeyword(record))"
          />
        </template>

        <template v-else-if="column.key === 'impressions'">
          <MetricNumber :value="asKeyword(record).metrics?.impressions" type="number" muted-zero />
        </template>

        <template v-else-if="column.key === 'clicks'">
          <MetricNumber :value="asKeyword(record).metrics?.clicks" type="number" muted-zero />
        </template>

        <template v-else-if="column.key === 'ctr'">
          <MetricNumber :value="asKeyword(record).metrics?.ctr" type="percent" muted-zero />
        </template>

        <template v-else-if="column.key === 'cpc'">
          <MetricNumber
            :value="asKeyword(record).metrics?.cpc"
            type="currency"
            :currency="asKeyword(record).metrics?.currency || activeCurrency"
            :decimals="2"
            muted-zero
          />
        </template>

        <template v-else-if="column.key === 'spend'">
          <MetricNumber
            :value="asKeyword(record).metrics?.spend"
            type="currency"
            :currency="asKeyword(record).metrics?.currency || activeCurrency"
            strong
            muted-zero
          />
        </template>

        <template v-else-if="column.key === 'sales'">
          <MetricNumber
            :value="asKeyword(record).metrics?.sales"
            type="currency"
            :currency="asKeyword(record).metrics?.currency || activeCurrency"
            :advertised-sales="asKeyword(record).metrics?.advertised_sales"
            :other-sales="asKeyword(record).metrics?.other_sales"
            strong
            muted-zero
          />
        </template>

        <template v-else-if="column.key === 'orders'">
          <MetricNumber :value="asKeyword(record).metrics?.orders" type="number" muted-zero />
        </template>

        <template v-else-if="column.key === 'roas'">
          <MetricNumber
            :value="asKeyword(record).metrics?.roas"
            type="decimal"
            :decimals="2"
            suffix="x"
            muted-zero
          />
        </template>

        <template v-else-if="column.key === 'acos'">
          <MetricNumber :value="asKeyword(record).metrics?.acos" type="percent" muted-zero />
        </template>

        <template v-else-if="column.key === 'cvr'">
          <MetricNumber :value="asKeyword(record).metrics?.cvr" type="percent" muted-zero />
        </template>

        <template v-else-if="column.key === 'actions'">
          <div v-permission="'ads.keywords.manage'" class="row-actions">
            <a-button type="link" size="small" @click="openEditDrawer(asKeyword(record))">
              <template #icon><EditOutlined /></template>
              {{ t('common.edit') }}
            </a-button>
            <a-popconfirm
              :title="t('common.confirmDelete', { name: asKeyword(record).keyword_text })"
              :ok-text="t('common.confirm')"
              :cancel-text="t('common.cancel')"
              @confirm="handleDelete(asKeyword(record))"
            >
              <a-button
                type="link"
                size="small"
                danger
                :loading="deletingId === asKeyword(record).id"
              >
                <template #icon><DeleteOutlined /></template>
              </a-button>
            </a-popconfirm>
          </div>
        </template>
      </template>
    </ProTable>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editingKeyword ? t('ads.keywords.edit') : t('ads.keywords.create')"
      :width="460"
      :destroy-on-close="true"
    >
      <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
        <a-form-item :label="t('ads.common.adGroup')" name="ad_group_id">
          <a-select
            v-model:value="formState.ad_group_id"
            :options="formAdGroupOptions"
            :disabled="Boolean(adGroupId) || Boolean(editingKeyword)"
            show-search
            option-filter-prop="label"
          />
        </a-form-item>

        <a-form-item :label="t('ads.keywords.keywordText')" name="keyword_text">
          <a-input
            v-model:value="formState.keyword_text"
            :placeholder="t('ads.keywords.keywordPlaceholder')"
          />
        </a-form-item>

        <a-form-item :label="t('ads.keywords.matchType')" name="match_type">
          <a-select v-model:value="formState.match_type" :options="matchTypeOptions" />
        </a-form-item>

        <a-form-item
          :label="t('ads.keywords.bid')"
          name="bid"
          :extra="formMinBidHint"
        >
          <a-input-number
            v-model:value="formState.bid"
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
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'ads.keywords.manage'"
            type="primary"
            :loading="saving"
            @click="handleSaveKeyword"
          >
            {{ t('common.save') }}
          </a-button>
        </div>
      </template>
    </a-drawer>

    <BatchActionModal
      v-model:open="batchModalOpen"
      entity-type="keywords"
      :selected-ids="selectedNumericIds"
      :currency="activeCurrency"
      :mock-fault="mockFault || undefined"
      @completed="handleBatchCompleted"
    />
  </div>
</template>

<style scoped>
.keywords-table-panel {
  width: 100%;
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

.keyword-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.keyword-title-row {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.keyword-main {
  font-weight: 600;
  color: var(--text-primary);
}

.keyword-ext {
  font-size: 11px;
  color: var(--text-muted);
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
