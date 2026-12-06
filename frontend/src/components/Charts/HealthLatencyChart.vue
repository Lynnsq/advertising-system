<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import * as echarts from 'echarts';
import type { ECharts, EChartsOption } from 'echarts';
import { useI18n } from 'vue-i18n';
import { useAppStore } from '@/stores/app';
import { formatDateTime } from '@/utils/dayjs';

export interface HealthLatencySample {
  id: number;
  checkedAt: string;
  mysqlMs: number | null;
  redisMs: number | null;
  status: 'healthy' | 'degraded' | 'unreachable';
  traceId?: string;
}

const props = defineProps<{
  samples: HealthLatencySample[];
  loading?: boolean;
}>();

const { t } = useI18n();
const appStore = useAppStore();

const chartContainerRef = ref<HTMLDivElement | null>(null);
let chartInstance: ECharts | null = null;
let resizeObserver: ResizeObserver | null = null;

const hasSamples = computed(() => props.samples.length > 0);

const latestSample = computed(() =>
  props.samples.length > 0 ? props.samples[props.samples.length - 1] : null,
);

function formatLatency(value: number | null | undefined): string {
  if (typeof value !== 'number' || Number.isNaN(value)) {
    return '--';
  }
  return `${value.toFixed(2)} ms`;
}

function buildChartOption(): EChartsOption {
  const dark = appStore.isDark;
  const textColor = dark ? '#94a3b8' : '#475569';
  const mutedColor = dark ? '#64748b' : '#94a3b8';
  const gridLineColor = dark ? '#1e293b' : '#e2e8f0';
  const tooltipBg = dark ? 'rgba(17, 25, 39, 0.96)' : 'rgba(255, 255, 255, 0.98)';
  const tooltipBorder = dark ? '#334155' : '#cbd5e1';
  const tooltipText = dark ? '#f1f5f9' : '#0f172a';
  const mysqlColor = dark ? '#60a5fa' : '#1677ff';
  const redisColor = dark ? '#34d399' : '#10b981';

  const xLabels = props.samples.map(
    (item) => `#${item.id} · ${formatDateTime(item.checkedAt, appStore.timezone, 'HH:mm:ss')}`,
  );
  const mysqlData = props.samples.map((item) => item.mysqlMs);
  const redisData = props.samples.map((item) => item.redisMs);

  return {
    backgroundColor: 'transparent',
    animationDuration: 320,
    color: [mysqlColor, redisColor],
    tooltip: {
      trigger: 'axis',
      backgroundColor: tooltipBg,
      borderColor: tooltipBorder,
      borderWidth: 1,
      padding: [8, 12],
      textStyle: {
        color: tooltipText,
        fontSize: 12,
      },
      axisPointer: {
        type: 'line',
        lineStyle: {
          color: dark ? '#475569' : '#94a3b8',
          type: 'dashed',
        },
      },
      formatter: (rawParams: unknown) => {
        const items = Array.isArray(rawParams) ? rawParams : [rawParams];
        const first = items[0] as { dataIndex?: number; axisValueLabel?: string } | undefined;
        const idx = first?.dataIndex ?? 0;
        const sample = props.samples[idx];
        const header = sample
          ? `#${sample.id} · ${formatDateTime(sample.checkedAt, appStore.timezone, 'YYYY-MM-DD HH:mm:ss')}`
          : (first?.axisValueLabel ?? '');

        const rows = items
          .map((entry) => {
            const item = entry as {
              marker?: string;
              seriesName?: string;
              value?: number | null;
            };
            const val =
              typeof item.value === 'number' && !Number.isNaN(item.value)
                ? `${item.value.toFixed(2)} ms`
                : '--';
            return `<div style="display:flex;align-items:center;justify-content:space-between;gap:16px;margin-top:4px;">
              <span>${item.marker ?? ''}${item.seriesName ?? ''}</span>
              <span style="font-variant-numeric:tabular-nums;font-weight:600;">${val}</span>
            </div>`;
          })
          .join('');

        return `<div style="min-width:180px;">
          <div style="font-weight:600;margin-bottom:6px;color:${mutedColor};font-variant-numeric:tabular-nums;">${header}</div>
          ${rows}
        </div>`;
      },
    },
    legend: {
      top: 0,
      right: 4,
      itemWidth: 12,
      itemHeight: 8,
      textStyle: {
        color: textColor,
        fontSize: 12,
      },
      data: [t('health.chart.mysqlSeries'), t('health.chart.redisSeries')],
    },
    grid: {
      top: 38,
      left: 12,
      right: 16,
      bottom: 8,
      containLabel: true,
    },
    xAxis: {
      type: 'category',
      boundaryGap: props.samples.length <= 1,
      data: xLabels,
      axisLine: {
        lineStyle: { color: gridLineColor },
      },
      axisTick: {
        alignWithLabel: true,
        lineStyle: { color: gridLineColor },
      },
      axisLabel: {
        color: textColor,
        fontSize: 11,
      },
    },
    yAxis: {
      type: 'value',
      name: t('health.chart.yAxisName'),
      min: 0,
      minInterval: 1,
      nameTextStyle: {
        color: mutedColor,
        fontSize: 11,
        padding: [0, 0, 4, 0],
      },
      splitLine: {
        lineStyle: {
          color: gridLineColor,
          type: 'dashed',
        },
      },
      axisLabel: {
        color: textColor,
        fontSize: 11,
        formatter: '{value} ms',
      },
    },
    series: [
      {
        name: t('health.chart.mysqlSeries'),
        type: 'line',
        smooth: 0.25,
        showSymbol: true,
        symbol: 'circle',
        symbolSize: props.samples.length <= 1 ? 9 : 7,
        lineStyle: {
          width: 2.5,
          color: mysqlColor,
        },
        itemStyle: {
          color: mysqlColor,
          borderColor: dark ? '#111927' : '#ffffff',
          borderWidth: 2,
        },
        areaStyle: {
          color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [
            { offset: 0, color: dark ? 'rgba(96, 165, 250, 0.24)' : 'rgba(22, 119, 255, 0.16)' },
            { offset: 1, color: dark ? 'rgba(96, 165, 250, 0.01)' : 'rgba(22, 119, 255, 0.01)' },
          ]),
        },
        data: mysqlData,
      },
      {
        name: t('health.chart.redisSeries'),
        type: 'line',
        smooth: 0.25,
        showSymbol: true,
        symbol: 'diamond',
        symbolSize: props.samples.length <= 1 ? 9 : 7,
        lineStyle: {
          width: 2.5,
          color: redisColor,
        },
        itemStyle: {
          color: redisColor,
          borderColor: dark ? '#111927' : '#ffffff',
          borderWidth: 2,
        },
        areaStyle: {
          color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [
            { offset: 0, color: dark ? 'rgba(52, 211, 153, 0.22)' : 'rgba(16, 185, 129, 0.16)' },
            { offset: 1, color: dark ? 'rgba(52, 211, 153, 0.01)' : 'rgba(16, 185, 129, 0.01)' },
          ]),
        },
        data: redisData,
      },
    ],
  };
}

function renderChart(): void {
  if (!chartInstance) {
    return;
  }
  chartInstance.setOption(buildChartOption(), { notMerge: true });
}

onMounted(() => {
  if (!chartContainerRef.value) {
    return;
  }
  chartInstance = echarts.init(chartContainerRef.value);
  renderChart();

  if (typeof ResizeObserver !== 'undefined') {
    resizeObserver = new ResizeObserver(() => {
      chartInstance?.resize();
    });
    resizeObserver.observe(chartContainerRef.value);
  }
});

watch(
  [() => props.samples, () => appStore.theme, () => appStore.locale, () => appStore.timezone],
  () => {
    renderChart();
  },
  { deep: true },
);

onBeforeUnmount(() => {
  if (resizeObserver) {
    resizeObserver.disconnect();
    resizeObserver = null;
  }
  if (chartInstance) {
    chartInstance.dispose();
    chartInstance = null;
  }
});
</script>

<template>
  <div class="latency-chart-card b2b-card">
    <div class="chart-card-header">
      <div>
        <div class="chart-title-row">
          <h3 class="chart-title">{{ t('health.chart.title') }}</h3>
          <a-tag color="processing" class="tabular-nums">
            {{ t('health.chart.samplesBadge', { count: samples.length }) }}
          </a-tag>
        </div>
        <p class="chart-subtitle">{{ t('health.chart.subtitle') }}</p>
      </div>

      <div class="chart-summary-pills">
        <div class="summary-pill">
          <span class="pill-dot mysql-dot" />
          <span class="pill-label">{{ t('health.chart.latestMysql') }}</span>
          <span class="pill-value tabular-nums">{{ formatLatency(latestSample?.mysqlMs) }}</span>
        </div>
        <div class="summary-pill">
          <span class="pill-dot redis-dot" />
          <span class="pill-label">{{ t('health.chart.latestRedis') }}</span>
          <span class="pill-value tabular-nums">{{ formatLatency(latestSample?.redisMs) }}</span>
        </div>
      </div>
    </div>

    <div class="chart-body">
      <div ref="chartContainerRef" class="chart-canvas" :class="{ 'is-dimmed': loading }" />
      <div v-if="!hasSamples" class="chart-empty-overlay">
        <span>{{ t('health.chart.emptyText') }}</span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.latency-chart-card {
  padding: 16px 18px;
  display: flex;
  flex-direction: column;
  height: 100%;
}

.chart-card-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
  margin-bottom: 12px;
}

.chart-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.chart-title {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary);
}

.chart-subtitle {
  margin: 4px 0 0;
  font-size: 12px;
  color: var(--text-muted);
}

.chart-summary-pills {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.summary-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border-radius: var(--radius-sm);
  background-color: var(--bg-surface-subtle);
  border: 1px solid var(--border-subtle);
  font-size: 12px;
}

.pill-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
}

.mysql-dot {
  background-color: var(--chart-mysql);
}

.redis-dot {
  background-color: var(--chart-redis);
}

.pill-label {
  color: var(--text-secondary);
}

.pill-value {
  font-weight: 600;
  color: var(--text-primary);
}

.chart-body {
  position: relative;
  width: 100%;
  flex: 1;
  min-height: 268px;
}

.chart-canvas {
  width: 100%;
  height: 268px;
  transition: opacity 0.2s ease;
}

.chart-canvas.is-dimmed {
  opacity: 0.65;
}

.chart-empty-overlay {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--text-muted);
  font-size: 12px;
  pointer-events: none;
}
</style>
