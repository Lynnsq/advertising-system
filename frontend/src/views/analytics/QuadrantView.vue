<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { TablePaginationConfig } from 'ant-design-vue';
import {
  BankOutlined,
  CheckOutlined,
  ReloadOutlined,
  UndoOutlined,
} from '@ant-design/icons-vue';
import { fetchAnalyticsQuadrant } from '@/api/analytics';
import { extractApiError } from '@/api/http';
import AnalyticsFilterBar from '@/components/Analytics/AnalyticsFilterBar.vue';
import QuadrantScatterChart from '@/components/Charts/QuadrantScatterChart.vue';
import { getChartThemeTokens } from '@/components/Charts/echartsTheme';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import ProTable from '@/components/ProTable/ProTable.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { DisplayCurrency, ProTableColumn, ProTablePaginationConfig } from '@/types/phase2';
import {
  QUADRANT_CLASSIFICATIONS,
  QUADRANT_ENTITY_TYPES,
  QUADRANT_MODES,
  type AnalyticsFilterParams,
  type QuadrantClassification,
  type QuadrantCounts,
  type QuadrantEntityType,
  type QuadrantMode,
  type QuadrantPointItem,
  type QuadrantResponse,
} from '@/types/phase3';
import { parseDecimalToScaledInt } from '@/utils/decimal';

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();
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

const entityType = ref<QuadrantEntityType>('campaign');
const mode = ref<QuadrantMode>('spend_roas');
const xBenchmarkInput = ref<number | null>(null);
const yBenchmarkInput = ref<number | null>(null);
const appliedXBenchmark = ref<number | undefined>(undefined);
const appliedYBenchmark = ref<number | undefined>(undefined);

const activeQuadrantFilter = ref<'all' | QuadrantClassification>('all');
const selectedEntityId = ref<number | null>(null);
const tablePage = ref<number>(1);
const tablePageSize = ref<number>(20);

const loading = ref<boolean>(false);
const quadrantData = ref<QuadrantResponse | null>(null);

let abortController: AbortController | null = null;
let requestSeq = 0;

const themeTokens = computed(() => getChartThemeTokens(appStore.isDark));

const activeCurrency = computed<string>(
  () => quadrantData.value?.currency || filters.value.display_currency || defaultCurrency.value,
);

const xMetric = computed<string>(() => {
  if (quadrantData.value?.x_metric) {
    return quadrantData.value.x_metric;
  }
  return mode.value === 'clicks_cvr' ? 'clicks' : 'spend';
});

const yMetric = computed<string>(() => {
  if (quadrantData.value?.y_metric) {
    return quadrantData.value.y_metric;
  }
  if (mode.value === 'spend_acos') return 'acos';
  if (mode.value === 'clicks_cvr') return 'cvr';
  return 'roas';
});

const allPoints = computed<QuadrantPointItem[]>(
  () => quadrantData.value?.items ?? quadrantData.value?.points ?? [],
);

const quadrantCounts = computed<QuadrantCounts>(() => {
  if (quadrantData.value?.quadrant_counts) {
    return quadrantData.value.quadrant_counts;
  }
  const counts: QuadrantCounts = {
    star: 0,
    potential: 0,
    waste: 0,
    observe: 0,
    total: 0,
  };
  for (const pt of allPoints.value) {
    if (pt.quadrant in counts) {
      counts[pt.quadrant] += 1;
    }
    counts.total += 1;
  }
  return counts;
});

const filteredPoints = computed<QuadrantPointItem[]>(() => {
  if (activeQuadrantFilter.value === 'all') {
    return allPoints.value;
  }
  return allPoints.value.filter((pt) => pt.quadrant === activeQuadrantFilter.value);
});

const isCustomBenchmark = computed<boolean>(
  () =>
    quadrantData.value?.benchmark_source?.x === 'custom' ||
    quadrantData.value?.benchmark_source?.y === 'custom' ||
    appliedXBenchmark.value !== undefined ||
    appliedYBenchmark.value !== undefined,
);

const entityTypeOptions = computed(() =>
  QUADRANT_ENTITY_TYPES.map((et) => ({
    value: et,
    label: t(`analytics.quadrant.entityTypes.${et}`),
  })),
);

const modeOptions = computed(() =>
  QUADRANT_MODES.map((m) => ({
    value: m,
    label: t(`analytics.quadrant.modes.${m}`),
  })),
);

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: tablePage.value,
  pageSize: tablePageSize.value,
  total: filteredPoints.value.length,
  pageSizeOptions: ['10', '20', '50', '100'],
}));

function compareNumericStrings(a: string | number | null | undefined, b: string | number | null | undefined): number {
  const sa = parseDecimalToScaledInt(a ?? 0, 6) ?? 0n;
  const sb = parseDecimalToScaledInt(b ?? 0, 6) ?? 0n;
  if (sa === sb) return 0;
  return sa > sb ? 1 : -1;
}

const columns = computed<Array<ProTableColumn<QuadrantPointItem>>>(() => [
  {
    key: 'label',
    title: t('analytics.quadrant.columns.entity'),
    dataIndex: 'label',
    width: 240,
    fixed: 'left',
    hideable: false,
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) => a.label.localeCompare(b.label),
  },
  {
    key: 'quadrant',
    title: t('analytics.quadrant.columns.quadrant'),
    dataIndex: 'quadrant',
    width: 155,
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) => a.quadrant.localeCompare(b.quadrant),
  },
  {
    key: 'x',
    title: `${t('analytics.quadrant.columns.xValue')} (${t(`analytics.metrics.${xMetric.value}`)})`,
    width: 165,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) => compareNumericStrings(a.x, b.x),
  },
  {
    key: 'y',
    title: `${t('analytics.quadrant.columns.yValue')} (${t(`analytics.metrics.${yMetric.value}`)})`,
    width: 165,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) => compareNumericStrings(a.y, b.y),
  },
  {
    key: 'spend',
    title: t('analytics.metrics.spend'),
    width: 125,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.spend, b.metrics?.spend),
  },
  {
    key: 'sales',
    title: t('analytics.metrics.sales'),
    width: 140,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.sales, b.metrics?.sales),
  },
  {
    key: 'roas',
    title: t('analytics.metrics.roas'),
    width: 100,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.roas, b.metrics?.roas),
  },
  {
    key: 'acos',
    title: t('analytics.metrics.acos'),
    width: 100,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.acos, b.metrics?.acos),
  },
  {
    key: 'impressions',
    title: t('analytics.metrics.impressions'),
    width: 115,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.impressions, b.metrics?.impressions),
  },
  {
    key: 'clicks',
    title: t('analytics.metrics.clicks'),
    width: 100,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.clicks, b.metrics?.clicks),
  },
  {
    key: 'ctr',
    title: t('analytics.metrics.ctr'),
    width: 95,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.ctr, b.metrics?.ctr),
  },
  {
    key: 'cpc',
    title: t('analytics.metrics.cpc'),
    width: 105,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.cpc, b.metrics?.cpc),
  },
  {
    key: 'orders',
    title: t('analytics.metrics.orders'),
    width: 95,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.orders, b.metrics?.orders),
  },
  {
    key: 'cvr',
    title: t('analytics.metrics.cvr'),
    width: 95,
    isNumeric: true,
    align: 'right',
    sorter: (a: QuadrantPointItem, b: QuadrantPointItem) =>
      compareNumericStrings(a.metrics?.cvr, b.metrics?.cvr),
  },
]);

function asPoint(record: unknown): QuadrantPointItem {
  return record as QuadrantPointItem;
}

function getRowKey(record: QuadrantPointItem): string {
  return `${record.entity_id}:${record.dimension_key ?? record.label}`;
}

function rowClassName(record: QuadrantPointItem): string {
  return record.entity_id === selectedEntityId.value ? 'selected-entity-row' : '';
}

function metricTypeFor(metricKey: string): 'currency' | 'percent' | 'decimal' | 'number' {
  switch (metricKey) {
    case 'spend':
    case 'sales':
    case 'advertised_sales':
    case 'other_sales':
    case 'cpc':
      return 'currency';
    case 'acos':
    case 'tacos':
    case 'ctr':
    case 'cvr':
      return 'percent';
    case 'roas':
      return 'decimal';
    default:
      return 'number';
  }
}

function metricDecimalsFor(metricKey: string): number {
  switch (metricKey) {
    case 'cpc':
      return 4;
    case 'spend':
    case 'sales':
    case 'advertised_sales':
    case 'other_sales':
    case 'roas':
    case 'acos':
    case 'tacos':
    case 'ctr':
    case 'cvr':
      return 2;
    default:
      return 0;
  }
}

function isAbortedError(err: unknown): boolean {
  if (err && typeof err === 'object') {
    const rec = err as { name?: string; message?: string };
    return rec.name === 'AbortError' || rec.name === 'CanceledError' || rec.message === 'canceled';
  }
  return false;
}

async function loadQuadrant(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  abortController?.abort();
  const controller = new AbortController();
  abortController = controller;
  const seq = ++requestSeq;
  loading.value = true;

  try {
    const res = await fetchAnalyticsQuadrant(
      {
        ...filters.value,
        entity_type: entityType.value,
        mode: mode.value,
        x_benchmark: appliedXBenchmark.value,
        y_benchmark: appliedYBenchmark.value,
        limit: 100,
      },
      {
        attributionWindow: filters.value.attribution_window,
        displayCurrency: filters.value.display_currency,
        signal: controller.signal,
      },
    );
    if (seq === requestSeq) {
      quadrantData.value = res;
      if (appliedXBenchmark.value === undefined) {
        const parsedX = Number(res.x_benchmark);
        xBenchmarkInput.value = Number.isFinite(parsedX) ? parsedX : null;
      }
      if (appliedYBenchmark.value === undefined) {
        const parsedY = Number(res.y_benchmark);
        yBenchmarkInput.value = Number.isFinite(parsedY) ? parsedY : null;
      }
      tablePage.value = 1;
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

function handleEntityOrModeChange(): void {
  appliedXBenchmark.value = undefined;
  appliedYBenchmark.value = undefined;
  xBenchmarkInput.value = null;
  yBenchmarkInput.value = null;
  activeQuadrantFilter.value = 'all';
  selectedEntityId.value = null;
  void loadQuadrant();
}

function handleFilterReset(): void {
  appliedXBenchmark.value = undefined;
  appliedYBenchmark.value = undefined;
  xBenchmarkInput.value = null;
  yBenchmarkInput.value = null;
  activeQuadrantFilter.value = 'all';
  selectedEntityId.value = null;
}

function handleApplyBenchmarks(): void {
  appliedXBenchmark.value =
    xBenchmarkInput.value !== null && Number.isFinite(xBenchmarkInput.value)
      ? Math.max(0, xBenchmarkInput.value)
      : undefined;
  appliedYBenchmark.value =
    yBenchmarkInput.value !== null && Number.isFinite(yBenchmarkInput.value)
      ? Math.max(0, yBenchmarkInput.value)
      : undefined;
  selectedEntityId.value = null;
  void loadQuadrant();
}

function handleResetBenchmarks(): void {
  appliedXBenchmark.value = undefined;
  appliedYBenchmark.value = undefined;
  xBenchmarkInput.value = null;
  yBenchmarkInput.value = null;
  selectedEntityId.value = null;
  void loadQuadrant();
}

function selectQuadrantFilter(next: 'all' | QuadrantClassification): void {
  activeQuadrantFilter.value =
    next !== 'all' && activeQuadrantFilter.value === next ? 'all' : next;
  tablePage.value = 1;
}

function handlePointClick(pt: QuadrantPointItem): void {
  selectedEntityId.value = pt.entity_id;
  if (activeQuadrantFilter.value !== 'all' && activeQuadrantFilter.value !== pt.quadrant) {
    activeQuadrantFilter.value = pt.quadrant;
  }
  const idx = filteredPoints.value.findIndex((item) => item.entity_id === pt.entity_id);
  if (idx >= 0) {
    tablePage.value = Math.floor(idx / tablePageSize.value) + 1;
  }
}

function selectTableRowEntity(pt: QuadrantPointItem): void {
  selectedEntityId.value = selectedEntityId.value === pt.entity_id ? null : pt.entity_id;
}

function handleTableChange(pag: TablePaginationConfig): void {
  if (pag.current !== undefined) {
    tablePage.value = pag.current;
  }
  if (pag.pageSize !== undefined) {
    tablePageSize.value = pag.pageSize;
  }
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

function quadrantTagColor(q: QuadrantClassification): string {
  switch (q) {
    case 'star':
      return 'success';
    case 'potential':
      return 'processing';
    case 'waste':
      return 'error';
    case 'observe':
    default:
      return 'warning';
  }
}

onMounted(() => {
  if (!requiresTenantSelection.value) {
    void loadQuadrant();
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
        <h1 class="page-header-title">{{ t('analytics.quadrant.title') }}</h1>
        <p class="page-header-subtitle">{{ t('analytics.quadrant.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-tag v-if="quadrantData?.period" color="geekblue" class="meta-tag tabular-nums">
          {{ quadrantData.period.date_from }} ~ {{ quadrantData.period.date_to }}
        </a-tag>
        <a-button
          size="small"
          :loading="loading"
          :disabled="requiresTenantSelection"
          @click="loadQuadrant"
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
        :anchor-date="quadrantData?.period?.date_to || '2026-12-06'"
        :loading="loading"
        @change="loadQuadrant"
        @reset="handleFilterReset"
      />

      <!-- Entity, Mode, and Benchmark Controls -->
      <div class="b2b-card quadrant-controls-card">
        <div class="controls-left">
          <div class="control-group">
            <span class="control-label">{{ t('analytics.quadrant.entityTypeLabel') }}</span>
            <a-select
              v-model:value="entityType"
              :options="entityTypeOptions"
              size="small"
              class="entity-select"
              :disabled="loading"
              @change="handleEntityOrModeChange"
            />
          </div>

          <div class="control-group">
            <span class="control-label">{{ t('analytics.quadrant.modeLabel') }}</span>
            <a-select
              v-model:value="mode"
              :options="modeOptions"
              size="small"
              class="mode-select"
              :disabled="loading"
              @change="handleEntityOrModeChange"
            />
          </div>
        </div>

        <div class="controls-right">
          <a-tag :color="isCustomBenchmark ? 'purple' : 'blue'" class="meta-tag">
            {{
              isCustomBenchmark
                ? t('analytics.quadrant.customBenchmark')
                : t('analytics.quadrant.autoBenchmark')
            }}
          </a-tag>

          <div class="control-group">
            <span class="control-label">
              {{ t('analytics.quadrant.xBenchmark') }} ({{ t(`analytics.metrics.${xMetric}`) }})
            </span>
            <a-input-number
              v-model:value="xBenchmarkInput"
              :min="0"
              :precision="2"
              size="small"
              class="bench-input tabular-nums"
              :disabled="loading"
            />
          </div>

          <div class="control-group">
            <span class="control-label">
              {{ t('analytics.quadrant.yBenchmark') }} ({{ t(`analytics.metrics.${yMetric}`) }})
            </span>
            <a-input-number
              v-model:value="yBenchmarkInput"
              :min="0"
              :precision="2"
              size="small"
              class="bench-input tabular-nums"
              :disabled="loading"
            />
          </div>

          <a-button type="primary" size="small" :disabled="loading" @click="handleApplyBenchmarks">
            <template #icon><CheckOutlined /></template>
            {{ t('analytics.quadrant.applyBenchmark') }}
          </a-button>

          <a-button size="small" :disabled="loading" @click="handleResetBenchmarks">
            <template #icon><UndoOutlined /></template>
            {{ t('analytics.quadrant.resetBenchmark') }}
          </a-button>
        </div>
      </div>

      <!-- 4 Quadrant Summary Pills (+ All Toggle) -->
      <div class="quadrant-pills-grid">
        <button
          type="button"
          class="b2b-card quadrant-pill-card is-all-pill"
          :class="{ active: activeQuadrantFilter === 'all' }"
          @click="selectQuadrantFilter('all')"
        >
          <div class="pill-top-row">
            <span class="pill-title">{{ t('analytics.quadrant.allQuadrants') }}</span>
            <span class="pill-count tabular-nums">
              {{ t('analytics.quadrant.entitiesCount', { count: quadrantCounts.total }) }}
            </span>
          </div>
          <div class="pill-desc">
            {{ t('analytics.quadrant.tableTitle') }}
          </div>
        </button>

        <button
          v-for="q in QUADRANT_CLASSIFICATIONS"
          :key="q"
          type="button"
          class="b2b-card quadrant-pill-card"
          :class="{ active: activeQuadrantFilter === q }"
          :style="{
            borderLeft: `3px solid ${themeTokens.quadrantColors[q].color}`,
          }"
          @click="selectQuadrantFilter(q)"
        >
          <div class="pill-top-row">
            <span class="pill-title-with-dot">
              <span
                class="pill-dot"
                :style="{ backgroundColor: themeTokens.quadrantColors[q].color }"
              />
              <span>{{ t(`analytics.quadrant.quadrants.${q}`) }}</span>
            </span>
            <span class="pill-count tabular-nums">
              {{ t('analytics.quadrant.entitiesCount', { count: quadrantCounts[q] }) }}
            </span>
          </div>
          <div class="pill-desc">{{ t(`analytics.quadrant.quadrantDesc.${q}`) }}</div>
        </button>
      </div>

      <!-- Scatter Chart Card -->
      <div class="b2b-card chart-panel-card">
        <div class="chart-panel-header">
          <div>
            <h2 class="section-title">{{ t('analytics.quadrant.chartTitle') }}</h2>
            <p class="section-subtitle">{{ t('analytics.quadrant.chartSubtitle') }}</p>
          </div>
        </div>

        <QuadrantScatterChart
          :points="allPoints"
          :x-metric="xMetric"
          :y-metric="yMetric"
          :x-benchmark="quadrantData?.x_benchmark ?? 0"
          :y-benchmark="quadrantData?.y_benchmark ?? 0"
          :higher-y-is-better="quadrantData?.higher_y_is_better ?? true"
          :currency="activeCurrency"
          :loading="loading"
          :selected-entity-id="selectedEntityId"
          height="430px"
          @point-click="handlePointClick"
        />
      </div>

      <!-- Synchronized Entity Table -->
      <ProTable
        table-key="analytics-quadrant"
        :columns="columns"
        :data-source="filteredPoints"
        :loading="loading"
        :row-key="getRowKey"
        :pagination="paginationConfig"
        :exportable="false"
        :scroll-x="1850"
        :row-class-name="rowClassName"
        @refresh="loadQuadrant"
        @change="handleTableChange"
      >
        <template #filters>
          <div class="table-filter-summary">
            <span class="table-section-title">{{ t('analytics.quadrant.tableTitle') }}</span>
            <a-tag
              v-if="activeQuadrantFilter !== 'all'"
              closable
              :color="quadrantTagColor(activeQuadrantFilter)"
              class="meta-tag"
              @close="selectQuadrantFilter('all')"
            >
              {{ t(`analytics.quadrant.quadrants.${activeQuadrantFilter}`) }}
            </a-tag>
          </div>
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'label'">
            <div class="entity-cell">
              <button
                type="button"
                class="entity-select-btn"
                :class="{ 'is-selected': asPoint(record).entity_id === selectedEntityId }"
                @click="selectTableRowEntity(asPoint(record))"
              >
                {{ asPoint(record).label }}
              </button>
              <span v-if="asPoint(record).code" class="entity-code mono-text">
                {{ asPoint(record).code }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'quadrant'">
            <a-tag :color="quadrantTagColor(asPoint(record).quadrant)" class="meta-tag">
              {{ t(`analytics.quadrant.quadrants.${asPoint(record).quadrant}`) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'x'">
            <MetricNumber
              :value="asPoint(record).x"
              :type="metricTypeFor(xMetric)"
              :currency="activeCurrency"
              :decimals="metricDecimalsFor(xMetric)"
              :suffix="xMetric === 'roas' ? 'x' : ''"
              strong
            />
          </template>

          <template v-else-if="column.key === 'y'">
            <MetricNumber
              :value="asPoint(record).y"
              :type="metricTypeFor(yMetric)"
              :currency="activeCurrency"
              :decimals="metricDecimalsFor(yMetric)"
              :suffix="yMetric === 'roas' ? 'x' : ''"
              strong
            />
          </template>

          <template v-else-if="column.key === 'spend'">
            <MetricNumber
              :value="asPoint(record).metrics?.spend"
              type="currency"
              :currency="activeCurrency"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'sales'">
            <MetricNumber
              :value="asPoint(record).metrics?.sales"
              type="currency"
              :currency="activeCurrency"
              :advertised-sales="asPoint(record).metrics?.advertised_sales"
              :other-sales="asPoint(record).metrics?.other_sales"
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'roas'">
            <MetricNumber
              :value="asPoint(record).metrics?.roas"
              type="decimal"
              :decimals="2"
              suffix="x"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'acos'">
            <MetricNumber :value="asPoint(record).metrics?.acos" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'impressions'">
            <MetricNumber :value="asPoint(record).metrics?.impressions" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'clicks'">
            <MetricNumber :value="asPoint(record).metrics?.clicks" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'ctr'">
            <MetricNumber :value="asPoint(record).metrics?.ctr" type="percent" muted-zero />
          </template>

          <template v-else-if="column.key === 'cpc'">
            <MetricNumber
              :value="asPoint(record).metrics?.cpc"
              type="currency"
              :currency="activeCurrency"
              :decimals="4"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'orders'">
            <MetricNumber :value="asPoint(record).metrics?.orders" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'cvr'">
            <MetricNumber :value="asPoint(record).metrics?.cvr" type="percent" muted-zero />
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

.quadrant-controls-card {
  padding: 12px 14px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.controls-left,
.controls-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.control-group {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.control-label {
  font-size: 12px;
  color: var(--text-secondary);
  white-space: nowrap;
}

.entity-select {
  width: 175px;
}

.mode-select {
  width: 245px;
}

.bench-input {
  width: 112px;
}

.bench-input :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.quadrant-pills-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 10px;
}

@media (max-width: 1280px) {
  .quadrant-pills-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 640px) {
  .quadrant-pills-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

.quadrant-pill-card {
  padding: 10px 12px;
  text-align: left;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  gap: 6px;
  transition: border-color 0.15s ease, background-color 0.15s ease;
}

.quadrant-pill-card:hover {
  border-color: var(--border-strong);
}

.quadrant-pill-card.active {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
}

.pill-top-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.pill-title,
.pill-title-with-dot {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 700;
  color: var(--text-primary);
}

.pill-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
}

.pill-count {
  font-size: 12px;
  font-weight: 700;
  color: var(--accent-primary);
  white-space: nowrap;
}

.pill-desc {
  font-size: 11px;
  color: var(--text-muted);
  line-height: 1.4;
}

.chart-panel-card {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.chart-panel-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
}

.section-title {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: var(--text-primary);
}

.section-subtitle {
  margin: 2px 0 0;
  font-size: 12px;
  color: var(--text-muted);
}

.table-filter-summary {
  display: flex;
  align-items: center;
  gap: 8px;
}

.table-section-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.entity-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.entity-select-btn {
  padding: 0;
  border: none;
  background: transparent;
  text-align: left;
  font-weight: 600;
  color: var(--accent-primary);
  cursor: pointer;
}

.entity-select-btn:hover,
.entity-select-btn.is-selected {
  text-decoration: underline;
}

.entity-code {
  font-size: 11px;
  color: var(--text-muted);
}

:deep(.selected-entity-row > td) {
  background-color: var(--accent-primary-soft) !important;
}
</style>
