<script setup lang="ts">
import { computed, h, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import type { Key, TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  PlusCircleOutlined,
  SearchOutlined,
  StopOutlined,
} from '@ant-design/icons-vue';
import {
  fetchAdGroups,
  fetchCampaigns,
  fetchSearchTerms,
  harvestSearchTerms,
  negateSearchTerms,
} from '@/api/ads';
import { extractApiError } from '@/api/http';
import { fetchAdAccounts } from '@/api/settings';
import { createExportTask } from '@/api/tasks';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import ProTable from '@/components/ProTable/ProTable.vue';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem } from '@/types/phase1';
import type {
  AdCampaignItem,
  AdGroupItem,
  AttributionWindow,
  DisplayCurrency,
  ExportFormat,
  MetricSummary,
  ProTableColumn,
  ProTablePaginationConfig,
  SearchTermItem,
  SearchTermQuery,
} from '@/types/phase2';
import { formatCurrency } from '@/utils/decimal';

const { t } = useI18n();
const router = useRouter();
const authStore = useAuthStore();

const loading = ref(false);
const exporting = ref(false);
const harvesting = ref(false);
const negating = ref(false);

const searchTerms = ref<SearchTermItem[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);
const campaigns = ref<AdCampaignItem[]>([]);
const adGroups = ref<AdGroupItem[]>([]);
const total = ref(0);
const selectedRowKeys = ref<Key[]>([]);
const selectedRowsCache = ref<SearchTermItem[]>([]);

const harvestDrawerOpen = ref(false);
const harvestTargets = ref<SearchTermItem[]>([]);
const harvestFormRef = ref<FormInstance>();
const harvestForm = reactive<{
  target_ad_group_id: number | undefined;
  match_type: string;
  bid: number | null;
}>({
  target_ad_group_id: undefined,
  match_type: 'exact',
  bid: 0.6,
});

const negateDrawerOpen = ref(false);
const negateTargets = ref<SearchTermItem[]>([]);
const negateFormRef = ref<FormInstance>();
const negateForm = reactive<{
  level: 'campaign' | 'ad_group';
  match_type: string;
}>({
  level: 'campaign',
  match_type: 'negative_exact',
});

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('ads.search_terms.manage'));

const defaultCurrency = computed<DisplayCurrency>(() => {
  const cur = authStore.activeTenant?.default_currency;
  return cur === 'CAD' || cur === 'MXN' ? cur : 'USD';
});

const attributionWindow = ref<AttributionWindow>('14d');
const displayCurrency = ref<DisplayCurrency>(defaultCurrency.value);
const dateRange = ref<[string, string] | undefined>(undefined);

const filters = reactive<{
  keyword: string;
  ad_account_id: number | undefined;
  campaign_id: number | undefined;
  ad_group_id: number | undefined;
  source_type: string | undefined;
  harvested_status: string | undefined;
  min_clicks: number | null;
  min_spend: number | null;
  min_orders: number | null;
  page: number;
  per_page: number;
}>({
  keyword: '',
  ad_account_id: undefined,
  campaign_id: undefined,
  ad_group_id: undefined,
  source_type: undefined,
  harvested_status: undefined,
  min_clicks: null,
  min_spend: null,
  min_orders: null,
  page: 1,
  per_page: 20,
});

const campaignMap = computed(() => {
  const map = new Map<number, AdCampaignItem>();
  for (const c of campaigns.value) {
    map.set(c.id, c);
  }
  return map;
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
    .map((g) => ({ value: g.id, label: g.name })),
);

const manualAdGroupOptions = computed(() => {
  const manual = adGroups.value.filter((g) => {
    const tType = g.targeting_type ?? campaignMap.value.get(g.campaign_id)?.targeting_type;
    return tType === 'manual';
  });
  const source = manual.length > 0 ? manual : adGroups.value;
  return source.map((g) => ({
    value: g.id,
    label: `${g.name} · ${g.campaign_name || `#${g.campaign_id}`}`,
  }));
});

const sourceTypeOptions = computed(() => [
  { value: 'auto', label: t('ads.searchTerms.sourceAuto') },
  { value: 'keyword', label: t('ads.searchTerms.sourceKeyword') },
]);

const harvestedStatusOptions = computed(() => [
  { value: 'none', label: t('ads.searchTerms.statuses.none') },
  { value: 'harvested', label: t('ads.searchTerms.statuses.harvested') },
  { value: 'negated', label: t('ads.searchTerms.statuses.negated') },
]);

const harvestMatchOptions = computed(() => [
  { value: 'exact', label: t('ads.keywords.matchTypes.exact') },
  { value: 'phrase', label: t('ads.keywords.matchTypes.phrase') },
  { value: 'broad', label: t('ads.keywords.matchTypes.broad') },
]);

const negateLevelOptions = computed(() => [
  { value: 'campaign', label: t('ads.negativeKeywords.campaignLevel') },
  { value: 'ad_group', label: t('ads.negativeKeywords.adGroupLevel') },
]);

const negateMatchOptions = computed(() => [
  { value: 'negative_exact', label: t('ads.negativeKeywords.matchTypes.negative_exact') },
  { value: 'negative_phrase', label: t('ads.negativeKeywords.matchTypes.negative_phrase') },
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

const harvestMinBid = computed<number>(() => {
  const target = adGroups.value.find((g) => g.id === harvestForm.target_ad_group_id);
  const cType =
    target?.campaign_type ??
    (target ? campaignMap.value.get(target.campaign_id)?.campaign_type : undefined);
  if (cType === 'sponsored_brands' || cType === 'sponsored_videos') {
    return 0.5;
  }
  return 0.3;
});

const harvestMinBidHint = computed(() =>
  t('ads.multiplier.minBidHint', {
    minBid: formatCurrency(harvestMinBid.value, displayCurrency.value, 2),
  }),
);

const harvestRules = computed<Record<string, Rule[]>>(() => ({
  target_ad_group_id: [
    { required: true, message: t('ads.searchTerms.targetAdGroup'), trigger: 'change' },
  ],
  target_bid: [
    {
      required: true,
      validator: async (_rule: unknown, val: unknown) => {
        const num = typeof val === 'number' ? val : Number(val);
        if (!Number.isFinite(num) || num < harvestMinBid.value) {
          throw new Error(harvestMinBidHint.value);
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

const columns = computed<Array<ProTableColumn<SearchTermItem>>>(() => {
  const cols: Array<ProTableColumn<SearchTermItem>> = [
    {
      key: 'search_term',
      title: t('ads.searchTerms.searchTerm'),
      dataIndex: 'search_term',
      width: 220,
      fixed: 'left',
      hideable: false,
    },
    {
      key: 'source_type',
      title: t('ads.searchTerms.sourceType'),
      dataIndex: 'source_type',
      width: 155,
    },
    {
      key: 'campaign_ad_group',
      title: `${t('ads.common.campaign')} / ${t('ads.common.adGroup')}`,
      width: 210,
    },
    {
      key: 'harvested_status',
      title: t('ads.searchTerms.harvestedStatus'),
      dataIndex: 'harvested_status',
      width: 130,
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
      key: 'cvr',
      title: t('ads.metrics.cvr'),
      width: 90,
      isNumeric: true,
      defaultVisible: false,
    },
  ];
  if (canManage.value) {
    cols.push({
      key: 'actions',
      title: t('common.actions'),
      width: 205,
      fixed: 'right',
      hideable: false,
    });
  }
  return cols;
});

function asSearchTerm(record: unknown): SearchTermItem {
  return record as SearchTermItem;
}

function getRowKey(record: SearchTermItem): string {
  if (record.id) {
    return String(record.id);
  }
  const accId = record.ad_account_id ?? record.account_id;
  return `${accId}:${record.campaign_id}:${record.ad_group_id}:${record.source_type}:${record.search_term}`;
}

function resolveMetric(
  item: SearchTermItem,
  key: keyof MetricSummary,
): string | number | null | undefined {
  const fromMetrics = item.metrics?.[key];
  if (fromMetrics !== undefined && fromMetrics !== null) {
    return fromMetrics as string | number;
  }
  return (item as unknown as Record<string, string | number | null | undefined>)[key];
}

function buildQueryParams(): SearchTermQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    keyword: filters.keyword.trim() || undefined,
    ad_account_id: filters.ad_account_id,
    campaign_id: filters.campaign_id,
    ad_group_id: filters.ad_group_id,
    source_type: filters.source_type,
    harvested_status: filters.harvested_status,
    min_clicks: filters.min_clicks ?? undefined,
    min_spend: filters.min_spend ?? undefined,
    min_orders: filters.min_orders ?? undefined,
    date_from: dateRange.value?.[0],
    date_to: dateRange.value?.[1],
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
  await Promise.allSettled(tasks);
}

async function loadSearchTerms(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchSearchTerms(buildQueryParams(), {
      attributionWindow: attributionWindow.value,
      displayCurrency: displayCurrency.value,
    });
    searchTerms.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadSearchTerms();
}

function handleReset(): void {
  filters.keyword = '';
  filters.ad_account_id = undefined;
  filters.campaign_id = undefined;
  filters.ad_group_id = undefined;
  filters.source_type = undefined;
  filters.harvested_status = undefined;
  filters.min_clicks = null;
  filters.min_spend = null;
  filters.min_orders = null;
  dateRange.value = undefined;
  filters.page = 1;
  void loadSearchTerms();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadSearchTerms();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function handleSelectionChange(_keys: Key[], rows: SearchTermItem[]): void {
  selectedRowsCache.value = rows;
}

function openHarvestDrawer(targets: SearchTermItem[]): void {
  if (targets.length === 0) {
    return;
  }
  harvestTargets.value = targets;
  harvestForm.target_ad_group_id = manualAdGroupOptions.value[0]?.value;
  harvestForm.match_type = 'exact';
  harvestForm.bid = 0.6;
  harvestDrawerOpen.value = true;
  harvestFormRef.value?.clearValidate();
}

function openNegateDrawer(targets: SearchTermItem[]): void {
  if (targets.length === 0) {
    return;
  }
  negateTargets.value = targets;
  negateForm.level = 'campaign';
  negateForm.match_type = 'negative_exact';
  negateDrawerOpen.value = true;
  negateFormRef.value?.clearValidate();
}

function updateLocalHarvestedStatus(
  targets: SearchTermItem[],
  nextStatus: 'harvested' | 'negated',
): void {
  const targetKeys = new Set(targets.map((item) => getRowKey(item)));
  searchTerms.value = searchTerms.value.map((row) =>
    targetKeys.has(getRowKey(row)) ? { ...row, harvested_status: nextStatus } : row,
  );
}

async function handleSubmitHarvest(): Promise<void> {
  if (harvesting.value || harvestTargets.value.length === 0) {
    return;
  }
  try {
    await harvestFormRef.value?.validate();
  } catch {
    return;
  }
  if (!harvestForm.target_ad_group_id || harvestForm.bid === null) {
    return;
  }

  harvesting.value = true;
  try {
    const res = await harvestSearchTerms({
      target_ad_group_id: harvestForm.target_ad_group_id,
      match_type: harvestForm.match_type,
      bid: harvestForm.bid,
      items: harvestTargets.value.map((item) => ({
        search_term: item.search_term,
        source_ad_group_id: item.ad_group_id,
        ad_group_id: item.ad_group_id,
        target_ad_group_id: harvestForm.target_ad_group_id,
        match_type: harvestForm.match_type,
        bid: harvestForm.bid ?? undefined,
      })),
    });

    updateLocalHarvestedStatus(harvestTargets.value, 'harvested');
    selectedRowKeys.value = [];
    selectedRowsCache.value = [];
    harvestDrawerOpen.value = false;
    message.success(
      t('ads.searchTerms.harvestSuccess', {
        count: res.processed || harvestTargets.value.length,
      }),
    );
    await loadSearchTerms();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    harvesting.value = false;
  }
}

async function handleSubmitNegate(): Promise<void> {
  if (negating.value || negateTargets.value.length === 0) {
    return;
  }
  negating.value = true;
  try {
    const first = negateTargets.value[0];
    const res = await negateSearchTerms({
      level: negateForm.level,
      campaign_id: first.campaign_id,
      ad_group_id: negateForm.level === 'ad_group' ? first.ad_group_id : null,
      match_type: negateForm.match_type,
      items: negateTargets.value.map((item) => ({
        search_term: item.search_term,
        campaign_id: item.campaign_id,
        ad_group_id: negateForm.level === 'ad_group' ? item.ad_group_id : null,
        match_type: negateForm.match_type,
      })),
    });

    updateLocalHarvestedStatus(negateTargets.value, 'negated');
    selectedRowKeys.value = [];
    selectedRowsCache.value = [];
    negateDrawerOpen.value = false;
    message.success(
      t('ads.searchTerms.negateSuccess', {
        count: res.processed || negateTargets.value.length,
      }),
    );
    await loadSearchTerms();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    negating.value = false;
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
      dataset: 'search_terms',
      format,
      filters: {
        keyword: query.keyword,
        ad_account_id: query.ad_account_id,
        campaign_id: query.campaign_id,
        ad_group_id: query.ad_group_id,
        source_type: query.source_type,
        harvested_status: query.harvested_status,
        min_clicks: query.min_clicks,
        min_spend: query.min_spend,
        min_orders: query.min_orders,
        date_from: query.date_from,
        date_to: query.date_to,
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

function harvestedStatusColor(status: string): string {
  switch (status) {
    case 'harvested':
      return 'success';
    case 'negated':
      return 'error';
    default:
      return 'default';
  }
}

onMounted(async () => {
  await loadReferenceData();
  await loadSearchTerms();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('ads.searchTerms.title') }}</h1>
        <p class="page-header-subtitle">{{ t('ads.searchTerms.subtitle') }}</p>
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
        table-key="ads-search-terms"
        :columns="columns"
        :data-source="searchTerms"
        :loading="loading"
        :row-key="getRowKey"
        :pagination="paginationConfig"
        :selectable="canManage"
        v-model:selected-row-keys="selectedRowKeys"
        :exporting="exporting"
        :scroll-x="1960"
        @refresh="loadSearchTerms"
        @page-change="handlePageChange"
        @change="handleTableChange"
        @selection-change="handleSelectionChange"
        @export="handleExport"
      >
        <template #filters>
          <a-input
            v-model:value="filters.keyword"
            :placeholder="t('ads.searchTerms.searchTerm')"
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
            v-model:value="filters.source_type"
            :options="sourceTypeOptions"
            :placeholder="t('ads.searchTerms.sourceType')"
            allow-clear
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.harvested_status"
            :options="harvestedStatusOptions"
            :placeholder="t('ads.searchTerms.harvestedStatus')"
            allow-clear
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-input-number
            v-model:value="filters.min_clicks"
            :min="0"
            size="small"
            :placeholder="`>= ${t('ads.metrics.clicks')}`"
            class="filter-num tabular-nums"
          />

          <a-input-number
            v-model:value="filters.min_spend"
            :min="0"
            :precision="2"
            size="small"
            :placeholder="`>= ${t('ads.metrics.spend')}`"
            class="filter-num tabular-nums"
          />

          <a-input-number
            v-model:value="filters.min_orders"
            :min="0"
            size="small"
            :placeholder="`>= ${t('ads.metrics.orders')}`"
            class="filter-num tabular-nums"
          />

          <a-range-picker
            v-model:value="dateRange"
            value-format="YYYY-MM-DD"
            size="small"
            allow-clear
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
          </div>
        </template>

        <template #batch-actions="{ selectedRows }">
          <a-button
            v-permission="'ads.search_terms.manage'"
            type="primary"
            size="small"
            :disabled="selectedRows.length === 0"
            @click="openHarvestDrawer(selectedRows)"
          >
            <template #icon><PlusCircleOutlined /></template>
            {{ t('ads.searchTerms.harvest') }}
          </a-button>

          <a-button
            v-permission="'ads.search_terms.manage'"
            danger
            size="small"
            :disabled="selectedRows.length === 0"
            @click="openNegateDrawer(selectedRows)"
          >
            <template #icon><StopOutlined /></template>
            {{ t('ads.searchTerms.negate') }}
          </a-button>
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'search_term'">
            <span class="term-text">{{ asSearchTerm(record).search_term }}</span>
          </template>

          <template v-else-if="column.key === 'source_type'">
            <div class="source-cell">
              <a-tag :color="asSearchTerm(record).source_type === 'auto' ? 'purple' : 'blue'">
                {{
                  asSearchTerm(record).source_type === 'auto'
                    ? t('ads.searchTerms.sourceAuto')
                    : t('ads.searchTerms.sourceKeyword')
                }}
              </a-tag>
              <span v-if="asSearchTerm(record).source_keyword_text" class="source-kw">
                {{ asSearchTerm(record).source_keyword_text }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'campaign_ad_group'">
            <div class="source-cell">
              <span class="parent-name">
                {{ asSearchTerm(record).campaign_name || `#${asSearchTerm(record).campaign_id}` }}
              </span>
              <span class="source-kw">
                {{ asSearchTerm(record).ad_group_name || `#${asSearchTerm(record).ad_group_id}` }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'harvested_status'">
            <a-tag :color="harvestedStatusColor(asSearchTerm(record).harvested_status)">
              {{ t(`ads.searchTerms.statuses.${asSearchTerm(record).harvested_status}`) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'impressions'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'impressions')"
              type="number"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'clicks'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'clicks')"
              type="number"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'ctr'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'ctr')"
              type="percent"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'cpc'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'cpc')"
              type="currency"
              :currency="asSearchTerm(record).metrics?.currency || displayCurrency"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'spend'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'spend')"
              type="currency"
              :currency="asSearchTerm(record).metrics?.currency || displayCurrency"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'sales'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'sales')"
              type="currency"
              :currency="asSearchTerm(record).metrics?.currency || displayCurrency"
              :advertised-sales="resolveMetric(asSearchTerm(record), 'advertised_sales')"
              :other-sales="resolveMetric(asSearchTerm(record), 'other_sales')"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'orders'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'orders')"
              type="number"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'roas'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'roas')"
              type="decimal"
              :decimals="2"
              suffix="x"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'acos'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'acos')"
              type="percent"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'cvr'">
            <MetricNumber
              :value="resolveMetric(asSearchTerm(record), 'cvr')"
              type="percent"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'actions'">
            <div v-permission="'ads.search_terms.manage'" class="row-actions">
              <a-button
                type="link"
                size="small"
                @click="openHarvestDrawer([asSearchTerm(record)])"
              >
                <template #icon><PlusCircleOutlined /></template>
                {{ t('ads.searchTerms.harvest') }}
              </a-button>
              <a-button
                type="link"
                size="small"
                danger
                @click="openNegateDrawer([asSearchTerm(record)])"
              >
                <template #icon><StopOutlined /></template>
                {{ t('ads.searchTerms.negate') }}
              </a-button>
            </div>
          </template>
        </template>
      </ProTable>
    </template>

    <a-drawer
      v-model:open="harvestDrawerOpen"
      :title="t('ads.searchTerms.harvestTitle')"
      :width="520"
      :destroy-on-close="true"
    >
      <div class="drawer-terms-preview">
        <a-tag v-for="item in harvestTargets" :key="getRowKey(item)" color="blue">
          {{ item.search_term }}
        </a-tag>
      </div>

      <a-form ref="harvestFormRef" layout="vertical" :model="harvestForm" :rules="harvestRules">
        <a-form-item :label="t('ads.searchTerms.targetAdGroup')" name="target_ad_group_id">
          <a-select
            v-model:value="harvestForm.target_ad_group_id"
            :options="manualAdGroupOptions"
            show-search
            option-filter-prop="label"
          />
        </a-form-item>

        <a-form-item :label="t('ads.searchTerms.targetMatchType')">
          <a-select v-model:value="harvestForm.match_type" :options="harvestMatchOptions" />
        </a-form-item>

        <a-form-item
          :label="t('ads.searchTerms.targetBid')"
          name="bid"
          :extra="harvestMinBidHint"
        >
          <a-input-number
            v-model:value="harvestForm.bid"
            :min="0.01"
            :max="1000"
            :step="0.05"
            :precision="4"
            class="full-width-num tabular-nums"
          />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="harvestDrawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'ads.search_terms.manage'"
            type="primary"
            :loading="harvesting"
            @click="handleSubmitHarvest"
          >
            {{ t('ads.searchTerms.harvest') }}
          </a-button>
        </div>
      </template>
    </a-drawer>

    <a-drawer
      v-model:open="negateDrawerOpen"
      :title="t('ads.searchTerms.negateTitle')"
      :width="480"
      :destroy-on-close="true"
    >
      <div class="drawer-terms-preview">
        <a-tag v-for="item in negateTargets" :key="getRowKey(item)" color="volcano">
          {{ item.search_term }}
        </a-tag>
      </div>

      <a-form ref="negateFormRef" layout="vertical" :model="negateForm">
        <a-form-item :label="t('ads.searchTerms.negateLevel')">
          <a-segmented v-model:value="negateForm.level" :options="negateLevelOptions" />
        </a-form-item>

        <a-form-item :label="t('ads.searchTerms.negateMatchType')">
          <a-select v-model:value="negateForm.match_type" :options="negateMatchOptions" />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="negateDrawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'ads.search_terms.manage'"
            type="primary"
            danger
            :loading="negating"
            @click="handleSubmitNegate"
          >
            {{ t('ads.searchTerms.negate') }}
          </a-button>
        </div>
      </template>
    </a-drawer>
  </section>
</template>

<style scoped>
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
  width: 160px;
}

.filter-select-sm {
  width: 125px;
}

.filter-num {
  width: 110px;
}

.filter-num :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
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

.term-text {
  font-weight: 600;
  color: var(--text-primary);
}

.source-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.parent-name {
  font-weight: 500;
  color: var(--text-primary);
}

.source-kw {
  font-size: 11px;
  color: var(--text-muted);
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}

.drawer-terms-preview {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  padding: 10px 12px;
  margin-bottom: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  max-height: 140px;
  overflow-y: auto;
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
