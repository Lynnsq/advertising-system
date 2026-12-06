<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { EChartsOption } from 'echarts';
import * as echarts from 'echarts';
import {
  BankOutlined,
  DesktopOutlined,
  MobileOutlined,
  ReloadOutlined,
  TabletOutlined,
} from '@ant-design/icons-vue';
import { fetchAnalyticsPlacements } from '@/api/analytics';
import { extractApiError } from '@/api/http';
import AnalyticsFilterBar from '@/components/Analytics/AnalyticsFilterBar.vue';
import BaseChart from '@/components/Charts/BaseChart.vue';
import {
  buildBaseTooltipConfig,
  buildTooltipRowHtml,
  buildTooltipWrapperHtml,
  formatAxisTickValue,
  formatChartMetricValue,
  getChartThemeTokens,
  toPlotNumber,
} from '@/components/Charts/echartsTheme';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import {
  WALMART_DEVICES,
  WALMART_PLACEMENTS,
  type DeviceType,
  type DisplayCurrency,
  type MetricSummary,
  type PlacementType,
} from '@/types/phase2';
import {
  PLACEMENT_METRIC_KEYS,
  type AnalyticsFilterParams,
  type PlacementCellItem,
  type PlacementMatrixResponse,
  type PlacementMetricKey,
  type PlacementSummaryItem,
} from '@/types/phase3';
import { formatPercent } from '@/utils/decimal';

const { t, te } = useI18n();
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

const selectedMetric = ref<PlacementMetricKey>('roas');
const loading = ref<boolean>(false);
const placementData = ref<PlacementMatrixResponse | null>(null);

let abortController: AbortController | null = null;
let requestSeq = 0;

const activeCurrency = computed<string>(
  () => placementData.value?.currency || filters.value.display_currency || defaultCurrency.value,
);

const placementsList = computed<PlacementType[]>(() =>
  placementData.value?.placements?.length ? placementData.value.placements : [...WALMART_PLACEMENTS],
);

const devicesList = computed<DeviceType[]>(() =>
  placementData.value?.devices?.length ? placementData.value.devices : [...WALMART_DEVICES],
);

const metricOptions = computed(() =>
  PLACEMENT_METRIC_KEYS.map((key) => ({
    value: key,
    label: t(`analytics.metrics.${key}`),
  })),
);

function isAbortedError(err: unknown): boolean {
  if (err && typeof err === 'object') {
    const rec = err as { name?: string; message?: string };
    return rec.name === 'AbortError' || rec.name === 'CanceledError' || rec.message === 'canceled';
  }
  return false;
}

async function loadPlacements(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  abortController?.abort();
  const controller = new AbortController();
  abortController = controller;
  const seq = ++requestSeq;
  loading.value = true;

  try {
    const res = await fetchAnalyticsPlacements(filters.value, {
      attributionWindow: filters.value.attribution_window,
      displayCurrency: filters.value.display_currency,
      signal: controller.signal,
    });
    if (seq === requestSeq) {
      placementData.value = res;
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

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

function getPlacementLabel(placement: string): string {
  const key = `analytics.placements.placementNames.${placement}`;
  return te(key) ? t(key) : placement;
}

function getDeviceLabel(device: string): string {
  const key = `analytics.placements.deviceNames.${device}`;
  return te(key) ? t(key) : device;
}

function getCell(placement: PlacementType, device: DeviceType): PlacementCellItem | null {
  const fromMatrix = placementData.value?.matrix?.[placement]?.[device];
  if (fromMatrix) {
    return fromMatrix;
  }
  return (
    placementData.value?.cells?.find(
      (cell) => cell.placement_type === placement && cell.device_type === device,
    ) ?? null
  );
}

function getPlacementRowTotal(placement: PlacementType): PlacementSummaryItem | null {
  return (
    placementData.value?.by_placement?.find((row) => row.placement_type === placement) ?? null
  );
}

function getDeviceColTotal(device: DeviceType): PlacementSummaryItem | null {
  return placementData.value?.by_device?.find((col) => col.device_type === device) ?? null;
}

function metricTypeFor(metricKey: PlacementMetricKey): 'currency' | 'percent' | 'decimal' | 'number' {
  switch (metricKey) {
    case 'spend':
    case 'sales':
    case 'advertised_sales':
    case 'other_sales':
    case 'cpc':
      return 'currency';
    case 'acos':
    case 'ctr':
    case 'cvr':
      return 'percent';
    case 'roas':
      return 'decimal';
    case 'impressions':
    case 'clicks':
    case 'orders':
    default:
      return 'number';
  }
}

function metricDecimalsFor(metricKey: PlacementMetricKey): number {
  switch (metricKey) {
    case 'cpc':
      return 4;
    case 'spend':
    case 'sales':
    case 'advertised_sales':
    case 'other_sales':
    case 'roas':
    case 'acos':
    case 'ctr':
    case 'cvr':
      return 2;
    default:
      return 0;
  }
}

function readMetricFromRow(
  row: MetricSummary | PlacementCellItem | PlacementSummaryItem | null | undefined,
  metricKey: PlacementMetricKey,
): string | number | null {
  if (!row) {
    return null;
  }
  const direct = (row as unknown as Record<string, unknown>)[metricKey];
  if (typeof direct === 'string' || typeof direct === 'number') {
    return direct;
  }
  const nested = (row as PlacementCellItem).metrics?.[metricKey as keyof MetricSummary];
  if (typeof nested === 'string' || typeof nested === 'number') {
    return nested;
  }
  return null;
}

const heatmapExtents = computed<{ min: number; max: number }>(() => {
  const values: number[] = [];
  for (const p of placementsList.value) {
    for (const d of devicesList.value) {
      const cell = getCell(p, d);
      const val = toPlotNumber(readMetricFromRow(cell, selectedMetric.value));
      if (val > 0) {
        values.push(val);
      }
    }
  }
  if (values.length === 0) {
    return { min: 0, max: 0 };
  }
  return {
    min: Math.min(...values),
    max: Math.max(...values),
  };
});

function getCellHeatmapStyle(cell: PlacementCellItem | null): Record<string, string> {
  if (!cell) {
    return {};
  }
  const rawVal = toPlotNumber(readMetricFromRow(cell, selectedMetric.value));
  const { min, max } = heatmapExtents.value;
  if (max <= 0 || rawVal <= 0) {
    return {};
  }
  const ratio = max === min ? 0.5 : (rawVal - min) / (max - min);
  const alpha = (0.05 + ratio * 0.2).toFixed(3);

  const goodMetrics: PlacementMetricKey[] = ['roas', 'sales', 'advertised_sales', 'other_sales', 'ctr', 'cvr'];
  const warnMetrics: PlacementMetricKey[] = ['acos', 'cpc'];

  let rgbVar = '--hm-accent-rgb';
  if (goodMetrics.includes(selectedMetric.value)) {
    rgbVar = '--hm-good-rgb';
  } else if (warnMetrics.includes(selectedMetric.value)) {
    rgbVar = '--hm-warn-rgb';
  }

  return {
    backgroundColor: `rgba(var(${rgbVar}), ${alpha})`,
  };
}

const themeTokens = computed(() => getChartThemeTokens(appStore.isDark));

const matrixChartEmpty = computed(() => {
  const cells = placementData.value?.cells ?? [];
  return (
    cells.length === 0 ||
    cells.every(
      (c) =>
        toPlotNumber(c.spend) <= 0 &&
        toPlotNumber(c.sales) <= 0 &&
        toPlotNumber(c.roas) <= 0,
    )
  );
});

const matrixComparisonOption = computed<EChartsOption>(() => {
  const tokens = themeTokens.value;
  const cells: Array<{ label: string; placement: string; device: string; cell: PlacementCellItem }> = [];

  for (const p of placementsList.value) {
    for (const d of devicesList.value) {
      const cell = getCell(p, d);
      if (cell) {
        cells.push({
          label: `${getPlacementLabel(p)}\n${getDeviceLabel(d)}`,
          placement: getPlacementLabel(p),
          device: getDeviceLabel(d),
          cell,
        });
      }
    }
  }

  const xLabels = cells.map((item) => item.label);
  const spendVals = cells.map((item) => toPlotNumber(item.cell.spend));
  const salesVals = cells.map((item) => toPlotNumber(item.cell.sales));
  const roasVals = cells.map((item) => toPlotNumber(item.cell.roas));

  return {
    backgroundColor: 'transparent',
    animationDuration: 320,
    tooltip: buildBaseTooltipConfig(tokens, {
      trigger: 'axis',
      axisPointer: { type: 'shadow' },
      formatter: (rawParams: unknown) => {
        const list = Array.isArray(rawParams) ? rawParams : [rawParams];
        const first = list[0] as { dataIndex?: number } | undefined;
        const idx = first?.dataIndex ?? 0;
        const entry = cells[idx];
        if (!entry) {
          return '';
        }
        const c = entry.cell;
        const header = `${entry.placement} · ${entry.device}`;
        const rows = [
          buildTooltipRowHtml(
            t('analytics.metrics.spend'),
            formatChartMetricValue(c.spend, 'spend', activeCurrency.value),
            `<span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:${tokens.primaryColor};"></span>`,
          ),
          buildTooltipRowHtml(
            t('analytics.metrics.sales'),
            formatChartMetricValue(c.sales, 'sales', activeCurrency.value),
            `<span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:${tokens.successColor};"></span>`,
          ),
          buildTooltipRowHtml(
            t('analytics.metrics.roas'),
            `${formatChartMetricValue(c.roas, 'roas', activeCurrency.value)}x`,
            `<span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:${tokens.warningColor};"></span>`,
          ),
          buildTooltipRowHtml(
            t('analytics.metrics.acos'),
            formatChartMetricValue(c.acos, 'acos', activeCurrency.value),
          ),
          buildTooltipRowHtml(
            t('analytics.metrics.ctr'),
            formatChartMetricValue(c.ctr, 'ctr', activeCurrency.value),
          ),
          buildTooltipRowHtml(
            t('analytics.metrics.cvr'),
            formatChartMetricValue(c.cvr, 'cvr', activeCurrency.value),
          ),
        ].join('');
        return buildTooltipWrapperHtml(header, rows, tokens);
      },
    }),
    legend: {
      top: 0,
      left: 0,
      textStyle: { color: tokens.textSecondary, fontSize: 12 },
    },
    grid: {
      top: 40,
      left: 14,
      right: 14,
      bottom: 18,
      containLabel: true,
    },
    xAxis: {
      type: 'category',
      data: xLabels,
      axisLine: { lineStyle: { color: tokens.gridLineColor } },
      axisTick: { alignWithLabel: true, lineStyle: { color: tokens.gridLineColor } },
      axisLabel: {
        color: tokens.textSecondary,
        fontSize: 10,
        interval: 0,
        rotate: 28,
        lineHeight: 13,
      },
    },
    yAxis: [
      {
        type: 'value',
        name: `${t('analytics.metrics.spend')} / ${t('analytics.metrics.sales')}`,
        nameTextStyle: { color: tokens.textMuted, fontSize: 11 },
        splitLine: { lineStyle: { color: tokens.gridLineColor, type: 'dashed' } },
        axisLabel: {
          color: tokens.textSecondary,
          fontSize: 11,
          formatter: (val: number) => formatAxisTickValue(val, 'sales', activeCurrency.value),
        },
      },
      {
        type: 'value',
        name: t('analytics.metrics.roas'),
        nameTextStyle: { color: tokens.textMuted, fontSize: 11 },
        splitLine: { show: false },
        axisLabel: {
          color: tokens.textSecondary,
          fontSize: 11,
          formatter: (val: number) => `${formatAxisTickValue(val, 'roas', activeCurrency.value)}x`,
        },
      },
    ],
    series: [
      {
        name: t('analytics.metrics.spend'),
        type: 'bar',
        yAxisIndex: 0,
        barMaxWidth: 18,
        itemStyle: {
          color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [
            { offset: 0, color: tokens.primaryColor },
            { offset: 1, color: tokens.isDark ? 'rgba(59, 130, 246, 0.55)' : 'rgba(22, 119, 255, 0.6)' },
          ]),
          borderRadius: [3, 3, 0, 0],
        },
        data: spendVals,
      },
      {
        name: t('analytics.metrics.sales'),
        type: 'bar',
        yAxisIndex: 0,
        barMaxWidth: 18,
        itemStyle: {
          color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [
            { offset: 0, color: tokens.successColor },
            { offset: 1, color: tokens.isDark ? 'rgba(52, 211, 153, 0.55)' : 'rgba(16, 185, 129, 0.6)' },
          ]),
          borderRadius: [3, 3, 0, 0],
        },
        data: salesVals,
      },
      {
        name: t('analytics.metrics.roas'),
        type: 'line',
        yAxisIndex: 1,
        smooth: 0.25,
        symbol: 'circle',
        symbolSize: 7,
        lineStyle: { width: 2.4, color: tokens.warningColor },
        itemStyle: {
          color: tokens.warningColor,
          borderColor: tokens.surfaceBg,
          borderWidth: 1.5,
        },
        data: roasVals,
      },
    ],
  };
});

const deviceComparisonOption = computed<EChartsOption>(() => {
  const tokens = themeTokens.value;
  const rows = devicesList.value.map((d) => ({
    device: d,
    label: getDeviceLabel(d),
    item: getDeviceColTotal(d),
  }));

  return {
    backgroundColor: 'transparent',
    animationDuration: 320,
    tooltip: buildBaseTooltipConfig(tokens, {
      trigger: 'axis',
      axisPointer: { type: 'shadow' },
      formatter: (rawParams: unknown) => {
        const list = Array.isArray(rawParams) ? rawParams : [rawParams];
        const first = list[0] as { dataIndex?: number } | undefined;
        const entry = rows[first?.dataIndex ?? 0];
        if (!entry?.item) {
          return '';
        }
        const it = entry.item;
        const body = [
          buildTooltipRowHtml(
            t('analytics.metrics.spend'),
            formatChartMetricValue(it.spend, 'spend', activeCurrency.value),
          ),
          buildTooltipRowHtml(
            t('analytics.metrics.sales'),
            formatChartMetricValue(it.sales, 'sales', activeCurrency.value),
          ),
          buildTooltipRowHtml(
            t('analytics.metrics.roas'),
            `${formatChartMetricValue(it.roas, 'roas', activeCurrency.value)}x`,
          ),
          buildTooltipRowHtml(
            t('analytics.placements.spendShare'),
            formatPercent(it.spend_share, 2),
          ),
          buildTooltipRowHtml(
            t('analytics.placements.salesShare'),
            formatPercent(it.sales_share, 2),
          ),
        ].join('');
        return buildTooltipWrapperHtml(entry.label, body, tokens);
      },
    }),
    legend: {
      top: 0,
      left: 0,
      textStyle: { color: tokens.textSecondary, fontSize: 12 },
    },
    grid: {
      top: 40,
      left: 12,
      right: 12,
      bottom: 12,
      containLabel: true,
    },
    xAxis: {
      type: 'category',
      data: rows.map((r) => r.label),
      axisLine: { lineStyle: { color: tokens.gridLineColor } },
      axisTick: { alignWithLabel: true, lineStyle: { color: tokens.gridLineColor } },
      axisLabel: { color: tokens.textSecondary, fontSize: 11 },
    },
    yAxis: [
      {
        type: 'value',
        splitLine: { lineStyle: { color: tokens.gridLineColor, type: 'dashed' } },
        axisLabel: {
          color: tokens.textSecondary,
          fontSize: 11,
          formatter: (val: number) => formatAxisTickValue(val, 'sales', activeCurrency.value),
        },
      },
      {
        type: 'value',
        splitLine: { show: false },
        axisLabel: {
          color: tokens.textSecondary,
          fontSize: 11,
          formatter: (val: number) => `${formatAxisTickValue(val, 'roas', activeCurrency.value)}x`,
        },
      },
    ],
    series: [
      {
        name: t('analytics.metrics.spend'),
        type: 'bar',
        yAxisIndex: 0,
        barMaxWidth: 26,
        itemStyle: { color: tokens.primaryColor, borderRadius: [4, 4, 0, 0] },
        data: rows.map((r) => toPlotNumber(r.item?.spend)),
      },
      {
        name: t('analytics.metrics.sales'),
        type: 'bar',
        yAxisIndex: 0,
        barMaxWidth: 26,
        itemStyle: { color: tokens.successColor, borderRadius: [4, 4, 0, 0] },
        data: rows.map((r) => toPlotNumber(r.item?.sales)),
      },
      {
        name: t('analytics.metrics.roas'),
        type: 'line',
        yAxisIndex: 1,
        symbol: 'diamond',
        symbolSize: 8,
        lineStyle: { width: 2.5, color: tokens.warningColor },
        itemStyle: { color: tokens.warningColor },
        data: rows.map((r) => toPlotNumber(r.item?.roas)),
      },
    ],
  };
});

onMounted(() => {
  if (!requiresTenantSelection.value) {
    void loadPlacements();
  }
});

onBeforeUnmount(() => {
  abortController?.abort();
});
</script>

<template>
  <section class="workbench-page placements-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('analytics.placements.title') }}</h1>
        <p class="page-header-subtitle">{{ t('analytics.placements.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-tag v-if="placementData?.period" color="geekblue" class="meta-tag tabular-nums">
          {{ placementData.period.date_from }} ~ {{ placementData.period.date_to }}
        </a-tag>
        <a-button
          size="small"
          :loading="loading"
          :disabled="requiresTenantSelection"
          @click="loadPlacements"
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
        :anchor-date="placementData?.period?.date_to || '2026-12-06'"
        :loading="loading"
        @change="loadPlacements"
        @reset="loadPlacements"
      >
        <template #extra>
          <div class="metric-selector-inline">
            <span class="control-label">{{ t('analytics.placements.metricLabel') }}</span>
            <a-select
              v-model:value="selectedMetric"
              :options="metricOptions"
              size="small"
              class="metric-select"
            />
          </div>
        </template>
      </AnalyticsFilterBar>

      <!-- Grand Summary Strip -->
      <div v-if="placementData?.summary" class="b2b-card grand-summary-card">
        <div class="summary-header">
          <span class="summary-title">{{ t('analytics.placements.grandTotal') }}</span>
        </div>
        <div class="summary-grid">
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.spend') }}</span>
            <MetricNumber
              :value="placementData.summary.spend"
              type="currency"
              :currency="activeCurrency"
              strong
            />
          </div>
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.sales') }}</span>
            <MetricNumber
              :value="placementData.summary.sales"
              type="currency"
              :currency="activeCurrency"
              :advertised-sales="placementData.summary.advertised_sales"
              :other-sales="placementData.summary.other_sales"
              strong
            />
          </div>
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.roas') }}</span>
            <MetricNumber
              :value="placementData.summary.roas"
              type="decimal"
              :decimals="2"
              suffix="x"
              strong
            />
          </div>
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.acos') }}</span>
            <MetricNumber :value="placementData.summary.acos" type="percent" strong />
          </div>
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.impressions') }}</span>
            <MetricNumber :value="placementData.summary.impressions" type="number" strong />
          </div>
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.clicks') }}</span>
            <MetricNumber :value="placementData.summary.clicks" type="number" strong />
          </div>
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.ctr') }}</span>
            <MetricNumber :value="placementData.summary.ctr" type="percent" strong />
          </div>
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.cpc') }}</span>
            <MetricNumber
              :value="placementData.summary.cpc"
              type="currency"
              :currency="activeCurrency"
              :decimals="4"
              strong
            />
          </div>
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.orders') }}</span>
            <MetricNumber :value="placementData.summary.orders" type="number" strong />
          </div>
          <div class="summary-kpi">
            <span class="summary-kpi-label">{{ t('analytics.metrics.cvr') }}</span>
            <MetricNumber :value="placementData.summary.cvr" type="percent" strong />
          </div>
        </div>
      </div>

      <!-- 5 x 3 Placement x Device Heatmap Matrix -->
      <div class="b2b-card matrix-card">
        <div class="matrix-header">
          <div>
            <h2 class="section-title">{{ t('analytics.placements.matrixTitle') }}</h2>
            <p class="section-subtitle">{{ t('analytics.placements.matrixSubtitle') }}</p>
          </div>
          <span class="heatmap-legend-text">{{ t('analytics.placements.heatmapLegend') }}</span>
        </div>

        <a-spin :spinning="loading">
          <div class="matrix-table-wrap">
            <table class="matrix-table" role="grid">
              <thead>
                <tr>
                  <th class="col-placement">{{ t('analytics.placements.placementColumn') }}</th>
                  <th v-for="device in devicesList" :key="device" class="col-device num-col">
                    <div class="th-device-wrap">
                      <DesktopOutlined v-if="device === 'desktop'" />
                      <MobileOutlined v-else-if="device === 'mobile'" />
                      <TabletOutlined v-else />
                      <span>{{ getDeviceLabel(device) }}</span>
                    </div>
                  </th>
                  <th class="col-row-total num-col">{{ t('analytics.placements.rowTotal') }}</th>
                </tr>
              </thead>

              <tbody>
                <tr v-for="placement in placementsList" :key="placement">
                  <td class="cell-placement">
                    <div class="placement-title">{{ getPlacementLabel(placement) }}</div>
                    <div class="placement-code mono-text">{{ placement }}</div>
                  </td>

                  <td
                    v-for="device in devicesList"
                    :key="`${placement}-${device}`"
                    class="cell-metric num-col"
                    :style="getCellHeatmapStyle(getCell(placement, device))"
                  >
                    <a-tooltip v-if="getCell(placement, device)" placement="top">
                      <template #title>
                        <div class="cell-tooltip">
                          <div class="cell-tooltip-title">
                            {{ getPlacementLabel(placement) }} · {{ getDeviceLabel(device) }}
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.impressions') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.impressions, 'impressions', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.clicks') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.clicks, 'clicks', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.ctr') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.ctr, 'ctr', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.cpc') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.cpc, 'cpc', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.spend') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.spend, 'spend', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.advertised_sales') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.advertised_sales, 'advertised_sales', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.other_sales') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.other_sales, 'other_sales', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.sales') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.sales, 'sales', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.orders') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.orders, 'orders', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.cvr') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.cvr, 'cvr', activeCurrency)
                            }}</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.roas') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.roas, 'roas', activeCurrency)
                            }}x</span>
                          </div>
                          <div class="tt-row">
                            <span>{{ t('analytics.metrics.acos') }}</span>
                            <span class="tabular-nums">{{
                              formatChartMetricValue(getCell(placement, device)?.acos, 'acos', activeCurrency)
                            }}</span>
                          </div>
                        </div>
                      </template>

                      <div class="matrix-cell-inner">
                        <div class="cell-primary-val">
                          <MetricNumber
                            :value="readMetricFromRow(getCell(placement, device), selectedMetric)"
                            :type="metricTypeFor(selectedMetric)"
                            :currency="activeCurrency"
                            :decimals="metricDecimalsFor(selectedMetric)"
                            :suffix="selectedMetric === 'roas' ? 'x' : ''"
                            :advertised-sales="
                              selectedMetric === 'sales'
                                ? getCell(placement, device)?.advertised_sales
                                : undefined
                            "
                            :other-sales="
                              selectedMetric === 'sales'
                                ? getCell(placement, device)?.other_sales
                                : undefined
                            "
                            strong
                            muted-zero
                          />
                        </div>

                        <div class="cell-sub-row tabular-nums">
                          <span>{{ t('analytics.metrics.spend') }}:</span>
                          <MetricNumber
                            :value="getCell(placement, device)?.spend"
                            type="currency"
                            :currency="activeCurrency"
                            inline
                          />
                          <span>·</span>
                          <span>{{ t('analytics.metrics.sales') }}:</span>
                          <MetricNumber
                            :value="getCell(placement, device)?.sales"
                            type="currency"
                            :currency="activeCurrency"
                            :advertised-sales="getCell(placement, device)?.advertised_sales"
                            :other-sales="getCell(placement, device)?.other_sales"
                            inline
                          />
                        </div>

                        <div class="cell-share-row tabular-nums">
                          <span class="share-chip">
                            {{ t('analytics.metrics.roas') }}:
                            <MetricNumber
                              :value="getCell(placement, device)?.roas"
                              type="decimal"
                              :decimals="2"
                              suffix="x"
                              inline
                            />
                          </span>
                          <span class="share-chip">
                            {{ t('analytics.placements.spendShare') }}:
                            <MetricNumber
                              :value="getCell(placement, device)?.spend_share"
                              type="percent"
                              :decimals="1"
                              inline
                            />
                          </span>
                          <span class="share-chip">
                            {{ t('analytics.placements.salesShare') }}:
                            <MetricNumber
                              :value="getCell(placement, device)?.sales_share"
                              type="percent"
                              :decimals="1"
                              inline
                            />
                          </span>
                        </div>
                      </div>
                    </a-tooltip>
                  </td>

                  <!-- Row Total (by_placement) -->
                  <td class="cell-total num-col">
                    <div v-if="getPlacementRowTotal(placement)" class="matrix-cell-inner">
                      <MetricNumber
                        :value="readMetricFromRow(getPlacementRowTotal(placement), selectedMetric)"
                        :type="metricTypeFor(selectedMetric)"
                        :currency="activeCurrency"
                        :decimals="metricDecimalsFor(selectedMetric)"
                        :suffix="selectedMetric === 'roas' ? 'x' : ''"
                        :advertised-sales="
                          selectedMetric === 'sales'
                            ? getPlacementRowTotal(placement)?.advertised_sales
                            : undefined
                        "
                        :other-sales="
                          selectedMetric === 'sales'
                            ? getPlacementRowTotal(placement)?.other_sales
                            : undefined
                        "
                        strong
                      />
                      <div class="cell-sub-row tabular-nums">
                        <span>{{ t('analytics.metrics.spend') }}:</span>
                        <MetricNumber
                          :value="getPlacementRowTotal(placement)?.spend"
                          type="currency"
                          :currency="activeCurrency"
                          inline
                        />
                      </div>
                      <div class="cell-share-row tabular-nums">
                        <span class="share-chip">
                          {{ t('analytics.placements.spendShare') }}:
                          <MetricNumber
                            :value="getPlacementRowTotal(placement)?.spend_share"
                            type="percent"
                            :decimals="1"
                            inline
                          />
                        </span>
                        <span class="share-chip">
                          {{ t('analytics.placements.salesShare') }}:
                          <MetricNumber
                            :value="getPlacementRowTotal(placement)?.sales_share"
                            type="percent"
                            :decimals="1"
                            inline
                          />
                        </span>
                      </div>
                    </div>
                  </td>
                </tr>
              </tbody>

              <!-- Column Totals (by_device) + Grand Total -->
              <tfoot v-if="placementData">
                <tr class="totals-footer-row">
                  <td class="cell-placement footer-label">
                    {{ t('analytics.placements.colTotal') }}
                  </td>
                  <td
                    v-for="device in devicesList"
                    :key="`total-${device}`"
                    class="cell-total num-col"
                  >
                    <div v-if="getDeviceColTotal(device)" class="matrix-cell-inner">
                      <MetricNumber
                        :value="readMetricFromRow(getDeviceColTotal(device), selectedMetric)"
                        :type="metricTypeFor(selectedMetric)"
                        :currency="activeCurrency"
                        :decimals="metricDecimalsFor(selectedMetric)"
                        :suffix="selectedMetric === 'roas' ? 'x' : ''"
                        :advertised-sales="
                          selectedMetric === 'sales'
                            ? getDeviceColTotal(device)?.advertised_sales
                            : undefined
                        "
                        :other-sales="
                          selectedMetric === 'sales'
                            ? getDeviceColTotal(device)?.other_sales
                            : undefined
                        "
                        strong
                      />
                      <div class="cell-share-row tabular-nums">
                        <span class="share-chip">
                          {{ t('analytics.placements.spendShare') }}:
                          <MetricNumber
                            :value="getDeviceColTotal(device)?.spend_share"
                            type="percent"
                            :decimals="1"
                            inline
                          />
                        </span>
                        <span class="share-chip">
                          {{ t('analytics.placements.salesShare') }}:
                          <MetricNumber
                            :value="getDeviceColTotal(device)?.sales_share"
                            type="percent"
                            :decimals="1"
                            inline
                          />
                        </span>
                      </div>
                    </div>
                  </td>
                  <td class="cell-grand-total num-col">
                    <div class="matrix-cell-inner">
                      <MetricNumber
                        :value="readMetricFromRow(placementData.summary, selectedMetric)"
                        :type="metricTypeFor(selectedMetric)"
                        :currency="activeCurrency"
                        :decimals="metricDecimalsFor(selectedMetric)"
                        :suffix="selectedMetric === 'roas' ? 'x' : ''"
                        :advertised-sales="
                          selectedMetric === 'sales'
                            ? placementData.summary.advertised_sales
                            : undefined
                        "
                        :other-sales="
                          selectedMetric === 'sales'
                            ? placementData.summary.other_sales
                            : undefined
                        "
                        strong
                      />
                      <div class="cell-sub-row tabular-nums">
                        <span>{{ t('analytics.placements.grandTotal') }}</span>
                      </div>
                    </div>
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        </a-spin>
      </div>

      <!-- Comparison Charts -->
      <div class="charts-grid">
        <div class="b2b-card chart-card">
          <div class="chart-card-header">
            <h2 class="section-title">{{ t('analytics.placements.chartTitle') }}</h2>
            <p class="section-subtitle">{{ t('analytics.placements.chartSubtitle') }}</p>
          </div>
          <BaseChart
            :option="matrixComparisonOption"
            :loading="loading"
            :empty="matrixChartEmpty"
            height="360px"
          />
        </div>

        <div class="b2b-card chart-card">
          <div class="chart-card-header">
            <h2 class="section-title">{{ t('analytics.placements.colTotal') }}</h2>
            <p class="section-subtitle">
              {{ t('analytics.metrics.spend') }} · {{ t('analytics.metrics.sales') }} ·
              {{ t('analytics.metrics.roas') }}
            </p>
          </div>
          <BaseChart
            :option="deviceComparisonOption"
            :loading="loading"
            :empty="matrixChartEmpty"
            height="360px"
          />
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.placements-page {
  --hm-accent-rgb: 22, 119, 255;
  --hm-good-rgb: 16, 185, 129;
  --hm-warn-rgb: 239, 68, 68;
}

:global([data-theme='dark']) .placements-page {
  --hm-accent-rgb: 59, 130, 246;
  --hm-good-rgb: 52, 211, 153;
  --hm-warn-rgb: 248, 113, 113;
}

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

.metric-selector-inline {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.control-label {
  font-size: 12px;
  color: var(--text-secondary);
  white-space: nowrap;
}

.metric-select {
  width: 210px;
}

.grand-summary-card {
  padding: 12px 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.summary-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.summary-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.summary-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(115px, 1fr));
  gap: 8px;
}

.summary-kpi {
  padding: 7px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
}

.summary-kpi-label {
  width: 100%;
  text-align: left;
  font-size: 11px;
  color: var(--text-muted);
}

.matrix-card {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.matrix-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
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

.heatmap-legend-text {
  font-size: 11px;
  color: var(--text-muted);
}

.matrix-table-wrap {
  overflow-x: auto;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
}

.matrix-table {
  width: 100%;
  min-width: 980px;
  border-collapse: collapse;
  background-color: var(--bg-surface);
  font-size: 12px;
}

.matrix-table th,
.matrix-table td {
  padding: 10px 12px;
  border-bottom: 1px solid var(--border-subtle);
  border-right: 1px solid var(--border-subtle);
  vertical-align: top;
}

.matrix-table th:last-child,
.matrix-table td:last-child {
  border-right: none;
}

.matrix-table thead th {
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
  font-weight: 600;
}

.col-placement {
  text-align: left;
  min-width: 210px;
}

.col-device {
  min-width: 210px;
}

.col-row-total {
  min-width: 170px;
  background-color: var(--bg-surface-subtle);
}

.th-device-wrap {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
}

.cell-placement {
  text-align: left;
  background-color: var(--bg-surface);
}

.placement-title {
  font-weight: 600;
  color: var(--text-primary);
}

.placement-code {
  font-size: 11px;
  color: var(--text-muted);
  margin-top: 2px;
}

.cell-metric {
  transition: background-color 0.2s ease;
  cursor: help;
}

.cell-total {
  background-color: var(--bg-surface-subtle);
}

.cell-grand-total {
  background-color: var(--accent-primary-soft);
}

.totals-footer-row td {
  border-top: 2px solid var(--border-strong);
  border-bottom: none;
}

.footer-label {
  font-weight: 700;
  color: var(--text-primary);
  background-color: var(--bg-surface-subtle);
}

.matrix-cell-inner {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
}

.cell-primary-val {
  width: 100%;
  font-size: 15px;
}

.cell-sub-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  font-size: 11px;
  color: var(--text-secondary);
}

.cell-share-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
}

.share-chip {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 1px 5px;
  border-radius: 4px;
  font-size: 10px;
  color: var(--text-secondary);
  background-color: var(--bg-surface);
  border: 1px solid var(--border-subtle);
}

.cell-tooltip {
  min-width: 240px;
  display: flex;
  flex-direction: column;
  gap: 3px;
  font-size: 11px;
}

.cell-tooltip-title {
  font-weight: 700;
  margin-bottom: 3px;
}

.tt-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
}

.charts-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr);
  gap: 14px;
}

@media (max-width: 1200px) {
  .charts-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

.chart-card {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-width: 0;
}

.chart-card-header {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
</style>
