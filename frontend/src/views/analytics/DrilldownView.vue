<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { TablePaginationConfig } from 'ant-design-vue';
import type { SorterResult } from 'ant-design-vue/es/table/interface';
import {
  ApartmentOutlined,
  BankOutlined,
  HomeOutlined,
  NodeIndexOutlined,
  ReloadOutlined,
  RightOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import { fetchAnalyticsDrilldown } from '@/api/analytics';
import { extractApiError } from '@/api/http';
import AnalyticsFilterBar from '@/components/Analytics/AnalyticsFilterBar.vue';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import ProTable from '@/components/ProTable/ProTable.vue';
import { useAuthStore } from '@/stores/auth';
import type { DisplayCurrency, ProTableColumn, ProTablePaginationConfig } from '@/types/phase2';
import {
  DRILLDOWN_LEVELS,
  type AnalyticsFilterParams,
  type DrilldownLevel,
  type DrilldownResponse,
  type DrilldownRowItem,
} from '@/types/phase3';
import { formatCurrency } from '@/utils/decimal';

interface DrilldownBreadcrumb {
  level: DrilldownLevel;
  nextLevel: DrilldownLevel | null;
  label: string;
  filterParam: string | null;
  filterValue: string | number | null;
}

const LEVEL_TO_FILTER_PARAM: Record<DrilldownLevel, keyof AnalyticsFilterParams | null> = {
  platform: 'platform_id',
  marketplace: 'marketplace',
  store: 'store_id',
  account_type: 'account_type',
  account: 'ad_account_id',
  brand: 'brand',
  product_line: 'product_line',
  owner: 'owner_user_id',
  campaign: 'campaign_id',
  ad_group: 'ad_group_id',
  keyword: null,
  dss_line_item: null,
};

const { t, te } = useI18n();
const router = useRouter();
const authStore = useAuthStore();

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);

const defaultCurrency = computed<DisplayCurrency>(() => {
  const cur = authStore.activeTenant?.default_currency?.toUpperCase();
  return cur === 'CAD' || cur === 'MXN' ? cur : 'USD';
});

const filters = ref<AnalyticsFilterParams>({
  attribution_window: '14d',
  display_currency: defaultCurrency.value,
});

const level = ref<DrilldownLevel>('platform');
const breadcrumbs = ref<DrilldownBreadcrumb[]>([]);
const keyword = ref<string>('');
const sortBy = ref<string>('spend');
const sortDir = ref<'asc' | 'desc'>('desc');
const page = ref<number>(1);
const perPage = ref<number>(20);

const loading = ref<boolean>(false);
const drilldownData = ref<DrilldownResponse | null>(null);

let abortController: AbortController | null = null;
let requestSeq = 0;

const activeCurrency = computed<string>(
  () => drilldownData.value?.currency || filters.value.display_currency || defaultCurrency.value,
);

const levelOptions = computed(() =>
  (drilldownData.value?.available_levels ?? DRILLDOWN_LEVELS).map((lvl) => ({
    value: lvl,
    label: t(`analytics.drilldown.levels.${lvl}`),
  })),
);

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: drilldownData.value?.pagination?.current_page ?? page.value,
  pageSize: drilldownData.value?.pagination?.per_page ?? perPage.value,
  total: drilldownData.value?.pagination?.total ?? 0,
  pageSizeOptions: ['10', '20', '50', '100'],
}));

function sortOrderFor(columnKey: string): 'ascend' | 'descend' | null {
  if (sortBy.value !== columnKey) {
    return null;
  }
  return sortDir.value === 'asc' ? 'ascend' : 'descend';
}

const columns = computed<Array<ProTableColumn<DrilldownRowItem>>>(() => [
  {
    key: 'label',
    title: t('analytics.drilldown.columns.dimension'),
    dataIndex: 'label',
    width: 250,
    fixed: 'left',
    hideable: false,
    sorter: true,
    sortOrder: sortOrderFor('label'),
  },
  {
    key: 'code',
    title: t('analytics.drilldown.columns.code'),
    dataIndex: 'code',
    width: 150,
    sorter: true,
    sortOrder: sortOrderFor('code'),
  },
  {
    key: 'meta',
    title: t('analytics.drilldown.columns.meta'),
    width: 240,
  },
  {
    key: 'spend',
    title: t('analytics.metrics.spend'),
    width: 130,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('spend'),
  },
  {
    key: 'spend_share',
    title: t('analytics.drilldown.columns.spendShare'),
    width: 155,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('spend_share'),
  },
  {
    key: 'sales',
    title: t('analytics.metrics.sales'),
    width: 145,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('sales'),
  },
  {
    key: 'sales_share',
    title: t('analytics.drilldown.columns.salesShare'),
    width: 155,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('sales_share'),
  },
  {
    key: 'roas',
    title: t('analytics.metrics.roas'),
    width: 100,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('roas'),
  },
  {
    key: 'acos',
    title: t('analytics.metrics.acos'),
    width: 100,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('acos'),
  },
  {
    key: 'tacos',
    title: t('analytics.metrics.tacos'),
    width: 100,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('tacos'),
    defaultVisible: false,
  },
  {
    key: 'impressions',
    title: t('analytics.metrics.impressions'),
    width: 115,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('impressions'),
  },
  {
    key: 'clicks',
    title: t('analytics.metrics.clicks'),
    width: 100,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('clicks'),
  },
  {
    key: 'ctr',
    title: t('analytics.metrics.ctr'),
    width: 95,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('ctr'),
  },
  {
    key: 'cpc',
    title: t('analytics.metrics.cpc'),
    width: 110,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('cpc'),
  },
  {
    key: 'cpm',
    title: t('analytics.metrics.cpm'),
    width: 115,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('cpm'),
  },
  {
    key: 'orders',
    title: t('analytics.metrics.orders'),
    width: 95,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('orders'),
  },
  {
    key: 'units',
    title: t('analytics.metrics.units'),
    width: 95,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('units'),
    defaultVisible: false,
  },
  {
    key: 'cvr',
    title: t('analytics.metrics.cvr'),
    width: 95,
    isNumeric: true,
    align: 'right',
    sorter: true,
    sortOrder: sortOrderFor('cvr'),
  },
  {
    key: 'actions',
    title: t('analytics.drilldown.columns.actions'),
    width: 145,
    fixed: 'right',
    hideable: false,
  },
]);

function asRow(record: unknown): DrilldownRowItem {
  return record as DrilldownRowItem;
}

function getRowKey(record: DrilldownRowItem): string {
  return `${record.level}:${record.dimension_key}`;
}

function isAbortedError(err: unknown): boolean {
  if (err && typeof err === 'object') {
    const rec = err as { name?: string; message?: string };
    return rec.name === 'AbortError' || rec.name === 'CanceledError' || rec.message === 'canceled';
  }
  return false;
}

async function loadDrilldown(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  abortController?.abort();
  const controller = new AbortController();
  abortController = controller;
  const seq = ++requestSeq;
  loading.value = true;

  try {
    const res = await fetchAnalyticsDrilldown(
      {
        ...filters.value,
        level: level.value,
        sort_by: sortBy.value,
        sort_dir: sortDir.value,
        keyword: keyword.value.trim() || undefined,
        page: page.value,
        per_page: perPage.value,
      },
      {
        attributionWindow: filters.value.attribution_window,
        displayCurrency: filters.value.display_currency,
        signal: controller.signal,
      },
    );
    if (seq === requestSeq) {
      drilldownData.value = res;
    }
  } catch (err: unknown) {
    if (!isAbortedError(err) && seq === requestSeq) {
      message.error(extractApiError(err).message || t('common.requestFailed'));
    }
  } finally {
    if (seq === requestSeq) {
      loading.value = false;
    }
  }
}

function clearDownstreamFilterParams(fromLevelIndex: number): void {
  const next = { ...filters.value };
  for (let i = fromLevelIndex; i < DRILLDOWN_LEVELS.length; i++) {
    const param = LEVEL_TO_FILTER_PARAM[DRILLDOWN_LEVELS[i]];
    if (param) {
      next[param] = undefined;
    }
  }
  filters.value = next;
}

function handleDrillIntoRow(row: DrilldownRowItem): void {
  if (!row.next_level) {
    return;
  }

  const currentIdx = DRILLDOWN_LEVELS.indexOf(row.level);
  const nextFilters: AnalyticsFilterParams = { ...filters.value };

  if (currentIdx >= 0) {
    for (let i = currentIdx + 1; i < DRILLDOWN_LEVELS.length; i++) {
      const param = LEVEL_TO_FILTER_PARAM[DRILLDOWN_LEVELS[i]];
      if (param) {
        nextFilters[param] = undefined;
      }
    }
  }

  if (row.filter_param && row.filter_value !== null && row.filter_value !== undefined) {
    nextFilters[row.filter_param] = row.filter_value;
  }

  filters.value = nextFilters;

  const trimmedCrumbs = breadcrumbs.value.filter((c) => {
    const idx = DRILLDOWN_LEVELS.indexOf(c.level);
    return currentIdx < 0 || idx < currentIdx;
  });

  trimmedCrumbs.push({
    level: row.level,
    nextLevel: row.next_level,
    label: row.label,
    filterParam: row.filter_param,
    filterValue: row.filter_value,
  });

  breadcrumbs.value = trimmedCrumbs;
  level.value = row.next_level;
  keyword.value = '';
  page.value = 1;
  void loadDrilldown();
}

function handleJumpToRoot(): void {
  clearDownstreamFilterParams(0);
  breadcrumbs.value = [];
  level.value = 'platform';
  keyword.value = '';
  page.value = 1;
  void loadDrilldown();
}

function handleJumpToCrumb(index: number): void {
  const crumb = breadcrumbs.value[index];
  if (!crumb) {
    return;
  }
  const crumbLevelIdx = DRILLDOWN_LEVELS.indexOf(crumb.level);
  const nextFilters: AnalyticsFilterParams = { ...filters.value };

  if (crumbLevelIdx >= 0) {
    for (let i = crumbLevelIdx + 1; i < DRILLDOWN_LEVELS.length; i++) {
      const param = LEVEL_TO_FILTER_PARAM[DRILLDOWN_LEVELS[i]];
      if (param) {
        nextFilters[param] = undefined;
      }
    }
  }

  const kept = breadcrumbs.value.slice(0, index + 1);
  for (const item of kept) {
    if (item.filterParam && item.filterValue !== null && item.filterValue !== undefined) {
      nextFilters[item.filterParam] = item.filterValue;
    }
  }

  filters.value = nextFilters;
  breadcrumbs.value = kept;
  level.value = crumb.nextLevel ?? crumb.level;
  keyword.value = '';
  page.value = 1;
  void loadDrilldown();
}

function handleLevelSelectChange(nextLvl: unknown): void {
  if (typeof nextLvl !== 'string') {
    return;
  }
  const target = nextLvl as DrilldownLevel;
  const targetIdx = DRILLDOWN_LEVELS.indexOf(target);
  const curIdx = DRILLDOWN_LEVELS.indexOf(level.value);
  if (targetIdx < 0) {
    return;
  }

  if (targetIdx <= curIdx) {
    clearDownstreamFilterParams(targetIdx);
    breadcrumbs.value = breadcrumbs.value.filter(
      (c) => DRILLDOWN_LEVELS.indexOf(c.level) < targetIdx,
    );
  }

  level.value = target;
  keyword.value = '';
  page.value = 1;
  void loadDrilldown();
}

function handleFilterBarChange(): void {
  page.value = 1;
  void loadDrilldown();
}

function handleFilterBarReset(): void {
  breadcrumbs.value = [];
  level.value = 'platform';
  keyword.value = '';
  sortBy.value = 'spend';
  sortDir.value = 'desc';
  page.value = 1;
}

function handleKeywordSearch(): void {
  page.value = 1;
  void loadDrilldown();
}

function handleTableChange(
  pag: TablePaginationConfig,
  _tableFilters: Record<string, unknown>,
  sorter: SorterResult<DrilldownRowItem> | SorterResult<DrilldownRowItem>[],
): void {
  const single = Array.isArray(sorter) ? sorter[0] : sorter;
  let nextSortBy = sortBy.value;
  let nextSortDir = sortDir.value;

  if (single && single.order) {
    const colKey = single.columnKey ?? single.field;
    if (typeof colKey === 'string' && colKey.trim() !== '') {
      nextSortBy = colKey;
      nextSortDir = single.order === 'ascend' ? 'asc' : 'desc';
    }
  } else if (single && single.columnKey && !single.order) {
    nextSortBy = 'spend';
    nextSortDir = 'desc';
  }

  const sortChanged = nextSortBy !== sortBy.value || nextSortDir !== sortDir.value;
  sortBy.value = nextSortBy;
  sortDir.value = nextSortDir;
  perPage.value = pag.pageSize ?? perPage.value;
  page.value = sortChanged ? 1 : (pag.current ?? page.value);

  void loadDrilldown();
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

function formatMetaValue(key: string, value: unknown): string {
  const str = String(value);
  if (key === 'account_type' || key === 'seller_type') {
    const i18nKey = `ads.common.accountTypes.${str}`;
    return te(i18nKey) ? t(i18nKey) : str;
  }
  if (key === 'campaign_type') {
    const i18nKey = `ads.campaigns.types.${str}`;
    return te(i18nKey) ? t(i18nKey) : str;
  }
  if (key === 'targeting_type') {
    const i18nKey = `ads.campaigns.targetingTypes.${str}`;
    return te(i18nKey) ? t(i18nKey) : str;
  }
  if (key === 'status') {
    const i18nKey = `ads.common.statuses.${str}`;
    return te(i18nKey) ? t(i18nKey) : str;
  }
  if (key === 'match_type') {
    const i18nKey = `ads.keywords.matchTypes.${str}`;
    return te(i18nKey) ? t(i18nKey) : str;
  }
  if (key === 'bid' || key === 'default_bid' || key === 'cpm_bid' || key === 'daily_budget' || key === 'budget') {
    const decimals = key === 'daily_budget' || key === 'budget' ? 2 : 4;
    return formatCurrency(str, activeCurrency.value, decimals);
  }
  if (key === 'billing_model') {
    return str.toUpperCase();
  }
  return str;
}

function getMetaTags(meta: Record<string, unknown> | null): string[] {
  if (!meta) {
    return [];
  }
  const hiddenKeys = new Set([
    'store_id',
    'ad_account_id',
    'campaign_id',
    'ad_group_id',
    'creative_id',
    'owner_user_id',
  ]);
  const tags: string[] = [];

  for (const [k, v] of Object.entries(meta)) {
    if (v === null || v === undefined || v === '' || hiddenKeys.has(k)) {
      continue;
    }
    if (k === 'accounts_count') {
      tags.push(t('dashboard.accountsCount', { count: Number(v) || 0 }));
      continue;
    }
    const metaKeyPath = `analytics.drilldown.metaKeys.${k}`;
    let label = te(metaKeyPath) ? t(metaKeyPath) : '';
    if (!label) {
      if (k === 'ad_account_name') label = t('ads.common.adAccount');
      else if (k === 'campaign_name') label = t('ads.common.campaign');
      else if (k === 'ad_group_name') label = t('ads.common.adGroup');
      else if (k === 'creative_name') label = t('dss.fields.creative');
      else if (k === 'store_name') label = t('ads.common.store');
      else if (k === 'seller_type') label = t('ads.common.accountType');
      else if (k === 'platform_code') label = t('analytics.filters.platform');
      else label = k;
    }
    tags.push(`${label}: ${formatMetaValue(k, v)}`);
  }
  return tags;
}

function clampShare(val: string | number | null | undefined): number {
  const num = Number(val ?? 0);
  if (!Number.isFinite(num) || num <= 0) {
    return 0;
  }
  return Math.min(100, Math.max(0, num));
}

onMounted(() => {
  if (!requiresTenantSelection.value) {
    void loadDrilldown();
  }
});

onBeforeUnmount(() => {
  abortController?.abort();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('analytics.drilldown.title') }}</h1>
        <p class="page-header-subtitle">{{ t('analytics.drilldown.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-tag v-if="drilldownData?.period" color="geekblue" class="meta-tag tabular-nums">
          {{ drilldownData.period.date_from }} ~ {{ drilldownData.period.date_to }}
        </a-tag>
        <a-button
          size="small"
          :loading="loading"
          :disabled="requiresTenantSelection"
          @click="loadDrilldown"
        >
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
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
      <AnalyticsFilterBar
        v-model="filters"
        :show-campaign-filters="true"
        :anchor-date="drilldownData?.period?.date_to || '2026-12-06'"
        :loading="loading"
        @change="handleFilterBarChange"
        @reset="handleFilterBarReset"
      >
        <template #extra>
          <div class="level-selector-inline">
            <span class="control-label">{{ t('analytics.drilldown.levelLabel') }}</span>
            <a-select
              :value="level"
              :options="levelOptions"
              size="small"
              class="level-select"
              :disabled="loading"
              @change="handleLevelSelectChange"
            />
          </div>
        </template>
      </AnalyticsFilterBar>

      <!-- Breadcrumb Trail + Scope Summary -->
      <div class="b2b-card breadcrumb-summary-card">
        <div class="breadcrumb-bar">
          <button
            type="button"
            class="crumb-btn"
            :class="{ 'is-root-active': breadcrumbs.length === 0 && level === 'platform' }"
            @click="handleJumpToRoot"
          >
            <HomeOutlined />
            <span>{{ t('analytics.drilldown.breadcrumbRoot') }}</span>
          </button>

          <template v-for="(crumb, idx) in breadcrumbs" :key="`${crumb.level}-${idx}`">
            <RightOutlined class="crumb-sep" />
            <button
              type="button"
              class="crumb-btn"
              @click="handleJumpToCrumb(idx)"
            >
              <span class="crumb-level-prefix">{{ t(`analytics.drilldown.levels.${crumb.level}`) }}:</span>
              <span class="crumb-label">{{ crumb.label }}</span>
            </button>
          </template>

          <RightOutlined class="crumb-sep" />
          <span class="crumb-current">
            <ApartmentOutlined />
            <span>{{ t(`analytics.drilldown.levels.${level}`) }}</span>
          </span>
        </div>

        <div v-if="drilldownData?.summary" class="summary-strip">
          <div class="summary-title-cell">
            <span class="summary-heading">{{ t('analytics.drilldown.summaryTitle') }}</span>
            <span class="summary-sub-tag">
              {{ t(`analytics.drilldown.levels.${level}`) }}
            </span>
          </div>

          <div class="summary-metrics-row">
            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.spend') }}</span>
              <MetricNumber
                :value="drilldownData.summary.spend"
                type="currency"
                :currency="activeCurrency"
                strong
              />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.sales') }}</span>
              <MetricNumber
                :value="drilldownData.summary.sales"
                type="currency"
                :currency="activeCurrency"
                :advertised-sales="drilldownData.summary.advertised_sales"
                :other-sales="drilldownData.summary.other_sales"
                strong
              />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.roas') }}</span>
              <MetricNumber
                :value="drilldownData.summary.roas"
                type="decimal"
                :decimals="2"
                suffix="x"
                strong
              />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.acos') }}</span>
              <MetricNumber :value="drilldownData.summary.acos" type="percent" strong />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.tacos') }}</span>
              <MetricNumber :value="drilldownData.summary.tacos" type="percent" strong />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.impressions') }}</span>
              <MetricNumber :value="drilldownData.summary.impressions" type="number" strong />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.clicks') }}</span>
              <MetricNumber :value="drilldownData.summary.clicks" type="number" strong />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.ctr') }}</span>
              <MetricNumber :value="drilldownData.summary.ctr" type="percent" strong />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.cpc') }}</span>
              <MetricNumber
                :value="drilldownData.summary.cpc"
                type="currency"
                :currency="activeCurrency"
                :decimals="4"
                strong
              />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.cpm') }}</span>
              <MetricNumber
                :value="drilldownData.summary.cpm"
                type="currency"
                :currency="activeCurrency"
                :decimals="4"
                strong
              />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.orders') }}</span>
              <MetricNumber :value="drilldownData.summary.orders" type="number" strong />
            </div>

            <div class="summary-metric-item">
              <span class="summary-metric-label">{{ t('analytics.metrics.cvr') }}</span>
              <MetricNumber :value="drilldownData.summary.cvr" type="percent" strong />
            </div>
          </div>
        </div>
      </div>

      <!-- Drilldown Table -->
      <ProTable
        table-key="analytics-drilldown"
        :columns="columns"
        :data-source="drilldownData?.items ?? []"
        :loading="loading"
        :row-key="getRowKey"
        :pagination="paginationConfig"
        :exportable="false"
        :scroll-x="2260"
        @refresh="loadDrilldown"
        @change="handleTableChange"
      >
        <template #filters>
          <a-input
            v-model:value="keyword"
            :placeholder="t('analytics.drilldown.searchPlaceholder')"
            allow-clear
            size="small"
            class="keyword-search-input"
            @press-enter="handleKeywordSearch"
          />
          <a-button type="primary" size="small" @click="handleKeywordSearch">
            <template #icon><SearchOutlined /></template>
            {{ t('common.search') }}
          </a-button>
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'label'">
            <div class="dim-cell">
              <button
                v-if="asRow(record).next_level"
                type="button"
                class="dim-link-btn"
                @click="handleDrillIntoRow(asRow(record))"
              >
                <span>{{ asRow(record).label }}</span>
              </button>
              <span v-else class="dim-plain-label">{{ asRow(record).label }}</span>
            </div>
          </template>

          <template v-else-if="column.key === 'code'">
            <span class="mono-text code-subtext">
              {{ asRow(record).code || '--' }}
            </span>
          </template>

          <template v-else-if="column.key === 'meta'">
            <div class="meta-tags-wrap">
              <a-tag
                v-for="(tagText, idx) in getMetaTags(asRow(record).meta)"
                :key="idx"
                class="mini-meta-tag"
              >
                {{ tagText }}
              </a-tag>
              <span v-if="getMetaTags(asRow(record).meta).length === 0" class="muted-dash">--</span>
            </div>
          </template>

          <template v-else-if="column.key === 'spend'">
            <MetricNumber
              :value="asRow(record).metrics.spend"
              type="currency"
              :currency="activeCurrency"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'spend_share'">
            <div class="share-cell tabular-nums">
              <div class="share-bar-track">
                <div
                  class="share-bar-fill is-spend"
                  :style="{ width: `${clampShare(asRow(record).spend_share)}%` }"
                />
              </div>
              <MetricNumber
                :value="asRow(record).spend_share"
                type="percent"
                :decimals="2"
                inline
              />
            </div>
          </template>

          <template v-else-if="column.key === 'sales'">
            <MetricNumber
              :value="asRow(record).metrics.sales"
              type="currency"
              :currency="activeCurrency"
              :advertised-sales="asRow(record).metrics.advertised_sales"
              :other-sales="asRow(record).metrics.other_sales"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'sales_share'">
            <div class="share-cell tabular-nums">
              <div class="share-bar-track">
                <div
                  class="share-bar-fill is-sales"
                  :style="{ width: `${clampShare(asRow(record).sales_share)}%` }"
                />
              </div>
              <MetricNumber
                :value="asRow(record).sales_share"
                type="percent"
                :decimals="2"
                inline
              />
            </div>
          </template>

          <template v-else-if="column.key === 'roas'">
            <MetricNumber
              :value="asRow(record).metrics.roas"
              type="decimal"
              :decimals="2"
              suffix="x"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'acos'">
            <MetricNumber :value="asRow(record).metrics.acos" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'tacos'">
            <MetricNumber :value="asRow(record).metrics.tacos" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'impressions'">
            <MetricNumber :value="asRow(record).metrics.impressions" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'clicks'">
            <MetricNumber :value="asRow(record).metrics.clicks" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'ctr'">
            <MetricNumber :value="asRow(record).metrics.ctr" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'cpc'">
            <MetricNumber
              :value="asRow(record).metrics.cpc"
              type="currency"
              :currency="activeCurrency"
              :decimals="4"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'cpm'">
            <MetricNumber
              :value="asRow(record).metrics.cpm"
              type="currency"
              :currency="activeCurrency"
              :decimals="4"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'orders'">
            <MetricNumber :value="asRow(record).metrics.orders" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'units'">
            <MetricNumber :value="asRow(record).metrics.units" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'cvr'">
            <MetricNumber :value="asRow(record).metrics.cvr" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'actions'">
            <a-button
              v-if="asRow(record).next_level"
              type="link"
              size="small"
              class="drill-btn"
              @click="handleDrillIntoRow(asRow(record))"
            >
              <template #icon><NodeIndexOutlined /></template>
              {{ t('analytics.drilldown.drillAction') }}
            </a-button>
            <span v-else class="deepest-hint">
              {{
                asRow(record).level === 'dss_line_item'
                  ? t('analytics.drilldown.levels.dss_line_item')
                  : t('analytics.drilldown.deepestHint')
              }}
            </span>
          </template>
        </template>
      </ProTable>
    </template>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.meta-tag {
  margin: 0;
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

.level-selector-inline {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.control-label {
  font-size: 12px;
  color: var(--text-secondary);
  white-space: nowrap;
}

.level-select {
  width: 185px;
}

.breadcrumb-summary-card {
  padding: 12px 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.breadcrumb-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.crumb-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 3px 9px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
  font-size: 12px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.crumb-btn:hover {
  border-color: var(--accent-primary);
  color: var(--accent-primary);
}

.crumb-btn.is-root-active {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
  color: var(--accent-primary);
  font-weight: 600;
}

.crumb-level-prefix {
  color: var(--text-muted);
}

.crumb-label {
  font-weight: 600;
  color: var(--text-primary);
}

.crumb-sep {
  font-size: 10px;
  color: var(--text-muted);
}

.crumb-current {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 3px 10px;
  border-radius: var(--radius-sm);
  background-color: var(--accent-primary-soft);
  border: 1px solid var(--accent-primary);
  color: var(--accent-primary);
  font-size: 12px;
  font-weight: 600;
}

.summary-strip {
  padding-top: 10px;
  border-top: 1px solid var(--border-subtle);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.summary-title-cell {
  display: flex;
  align-items: center;
  gap: 8px;
}

.summary-heading {
  font-size: 12px;
  font-weight: 700;
  color: var(--text-primary);
}

.summary-sub-tag {
  font-size: 11px;
  padding: 1px 7px;
  border-radius: 4px;
  background-color: var(--bg-surface-subtle);
  border: 1px solid var(--border-subtle);
  color: var(--text-secondary);
}

.summary-metrics-row {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(112px, 1fr));
  gap: 8px;
}

.summary-metric-item {
  padding: 7px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
}

.summary-metric-label {
  width: 100%;
  text-align: left;
  font-size: 11px;
  color: var(--text-muted);
}

.keyword-search-input {
  width: 230px;
}

.dim-cell {
  display: flex;
  align-items: center;
}

.dim-link-btn {
  padding: 0;
  border: none;
  background: transparent;
  text-align: left;
  font-weight: 600;
  color: var(--accent-primary);
  cursor: pointer;
}

.dim-link-btn:hover {
  text-decoration: underline;
}

.dim-plain-label {
  font-weight: 600;
  color: var(--text-primary);
}

.code-subtext {
  font-size: 12px;
  color: var(--text-secondary);
}

.meta-tags-wrap {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.mini-meta-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
}

.muted-dash {
  color: var(--text-muted);
}

.share-cell {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
  width: 100%;
}

.share-bar-track {
  width: 56px;
  height: 6px;
  border-radius: 999px;
  background-color: var(--bg-surface-subtle);
  border: 1px solid var(--border-subtle);
  overflow: hidden;
  flex-shrink: 0;
}

.share-bar-fill {
  height: 100%;
  border-radius: 999px;
}

.share-bar-fill.is-spend {
  background-color: var(--accent-primary);
}

.share-bar-fill.is-sales {
  background-color: var(--status-success);
}

.drill-btn {
  padding-inline: 4px;
}

.deepest-hint {
  font-size: 11px;
  color: var(--text-muted);
}
</style>
