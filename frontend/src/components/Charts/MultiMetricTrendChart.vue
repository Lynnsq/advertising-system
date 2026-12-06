<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import * as echarts from 'echarts';
import type { ECElementEvent, EChartsOption, SeriesOption } from 'echarts';
import { useI18n } from 'vue-i18n';
import { PushpinOutlined } from '@ant-design/icons-vue';
import BaseChart from '@/components/Charts/BaseChart.vue';
import {
  buildBaseTooltipConfig,
  buildTooltipRowHtml,
  buildTooltipWrapperHtml,
  escapeHtml,
  formatAxisTickValue,
  formatChartMetricValue,
  getChartThemeTokens,
  toPlotNumber,
} from '@/components/Charts/echartsTheme';
import { useAppStore } from '@/stores/app';
import {
  ANNOTATION_EVENT_TYPES,
  TREND_METRIC_KEYS,
  type AnnotationEventType,
  type TrendAnnotationItem,
  type TrendGranularity,
  type TrendMetricKey,
  type TrendSeriesPoint,
} from '@/types/phase3';
import { formatDateTime } from '@/utils/dayjs';

const props = withDefaults(
  defineProps<{
    series: TrendSeriesPoint[];
    previousSeries?: TrendSeriesPoint[];
    annotations?: TrendAnnotationItem[];
    currency?: string;
    granularity?: TrendGranularity;
    compare?: boolean;
    primaryMetric?: TrendMetricKey;
    secondaryMetric?: TrendMetricKey | 'none';
    selectedEventTypes?: AnnotationEventType[];
    showControls?: boolean;
    loading?: boolean;
    height?: string | number;
    activeAnnotationId?: number | null;
  }>(),
  {
    previousSeries: () => [],
    annotations: () => [],
    currency: 'USD',
    granularity: 'day',
    compare: false,
    primaryMetric: 'spend',
    secondaryMetric: 'sales',
    selectedEventTypes: undefined,
    showControls: true,
    loading: false,
    height: '360px',
    activeAnnotationId: null,
  },
);

const emit = defineEmits<{
  'update:granularity': [value: TrendGranularity];
  'update:compare': [value: boolean];
  'update:primaryMetric': [value: TrendMetricKey];
  'update:secondaryMetric': [value: TrendMetricKey | 'none'];
  'update:selectedEventTypes': [value: AnnotationEventType[]];
  annotationClick: [annotation: TrendAnnotationItem];
  bucketClick: [bucketKey: string];
}>();

const { t } = useI18n();
const appStore = useAppStore();

const localGranularity = ref<TrendGranularity>(props.granularity);
const localCompare = ref<boolean>(props.compare);
const localPrimaryMetric = ref<TrendMetricKey>(props.primaryMetric);
const localSecondaryMetric = ref<TrendMetricKey | 'none'>(props.secondaryMetric);
const localEventTypes = ref<AnnotationEventType[]>(
  props.selectedEventTypes ? [...props.selectedEventTypes] : [...ANNOTATION_EVENT_TYPES],
);

watch(
  () => props.granularity,
  (val) => {
    localGranularity.value = val;
  },
);
watch(
  () => props.compare,
  (val) => {
    localCompare.value = val;
  },
);
watch(
  () => props.primaryMetric,
  (val) => {
    localPrimaryMetric.value = val;
  },
);
watch(
  () => props.secondaryMetric,
  (val) => {
    localSecondaryMetric.value = val;
  },
);
watch(
  () => props.selectedEventTypes,
  (val) => {
    if (val) {
      localEventTypes.value = [...val];
    }
  },
  { deep: true },
);

const hasSecondary = computed(
  () =>
    localSecondaryMetric.value !== 'none' &&
    localSecondaryMetric.value !== localPrimaryMetric.value,
);

const primaryMetricOptions = computed(() =>
  TREND_METRIC_KEYS.map((key) => ({
    value: key,
    label: t(`analytics.metrics.${key}`),
  })),
);

const secondaryMetricOptions = computed(() => [
  { value: 'none' as const, label: t('dashboard.trends.noneMetric') },
  ...TREND_METRIC_KEYS.map((key) => ({
    value: key,
    label: t(`analytics.metrics.${key}`),
  })),
]);

const activeEventTypeSet = computed(() => new Set<string>(localEventTypes.value));

const filteredAnnotations = computed<TrendAnnotationItem[]>(() =>
  props.annotations.filter((ann) => activeEventTypeSet.value.has(ann.event_type)),
);

const annotationsByBucket = computed<Map<string, TrendAnnotationItem[]>>(() => {
  const map = new Map<string, TrendAnnotationItem[]>();
  const bucketSet = new Set(props.series.map((item) => item.bucket_key));

  for (const ann of filteredAnnotations.value) {
    const candidateKey = bucketSet.has(ann.bucket_key)
      ? ann.bucket_key
      : bucketSet.has(ann.event_date)
        ? ann.event_date
        : ann.bucket_key;
    const list = map.get(candidateKey);
    if (list) {
      list.push(ann);
    } else {
      map.set(candidateKey, [ann]);
    }
  }
  return map;
});

const alignedPreviousByBucket = computed<Map<string, TrendSeriesPoint>>(() => {
  const map = new Map<string, TrendSeriesPoint>();
  props.previousSeries.forEach((prevPoint, idx) => {
    const alignedKey =
      prevPoint.aligned_bucket_key || props.series[idx]?.bucket_key || prevPoint.bucket_key;
    if (alignedKey) {
      map.set(alignedKey, prevPoint);
    }
  });
  return map;
});

function getMetricLabel(key: TrendMetricKey): string {
  return t(`analytics.metrics.${key}`);
}

function getEventTypeLabel(eventType: string): string {
  const key = `dashboard.annotationTypes.${eventType}`;
  const translated = t(key);
  return translated === key ? eventType : translated;
}

function formatAnnotationDetailSummary(detail: Record<string, unknown> | null): string {
  if (!detail || typeof detail !== 'object') {
    return '';
  }
  if ('before' in detail && 'after' in detail) {
    return `${String(detail.before ?? '--')} -> ${String(detail.after ?? '--')}`;
  }
  const entries = Object.entries(detail).slice(0, 3);
  return entries.map(([k, v]) => `${k}: ${String(v ?? '--')}`).join(' · ');
}

function readPointMetricValue(point: TrendSeriesPoint | undefined, metric: TrendMetricKey): string | number | null {
  if (!point) {
    return null;
  }
  return point[metric] ?? null;
}

function handleGranularityChange(value: unknown): void {
  if (value === 'day' || value === 'week' || value === 'month') {
    localGranularity.value = value;
    emit('update:granularity', value);
  }
}

function handleCompareChange(checked: boolean | string | number): void {
  const next = Boolean(checked);
  localCompare.value = next;
  emit('update:compare', next);
}

function handlePrimaryMetricChange(value: unknown): void {
  if (typeof value === 'string') {
    localPrimaryMetric.value = value as TrendMetricKey;
    emit('update:primaryMetric', value as TrendMetricKey);
  }
}

function handleSecondaryMetricChange(value: unknown): void {
  if (typeof value === 'string') {
    localSecondaryMetric.value = value as TrendMetricKey | 'none';
    emit('update:secondaryMetric', value as TrendMetricKey | 'none');
  }
}

function toggleEventType(eventType: AnnotationEventType): void {
  const next = new Set(localEventTypes.value);
  if (next.has(eventType)) {
    next.delete(eventType);
  } else {
    next.add(eventType);
  }
  const arr = ANNOTATION_EVENT_TYPES.filter((item) => next.has(item));
  localEventTypes.value = arr;
  emit('update:selectedEventTypes', arr);
}

function selectAllEventTypes(): void {
  localEventTypes.value = [...ANNOTATION_EVENT_TYPES];
  emit('update:selectedEventTypes', [...ANNOTATION_EVENT_TYPES]);
}

function clearEventTypes(): void {
  localEventTypes.value = [];
  emit('update:selectedEventTypes', []);
}

const themeTokens = computed(() => getChartThemeTokens(appStore.isDark));

const chartOption = computed<EChartsOption>(() => {
  const tokens = themeTokens.value;
  const primaryKey = localPrimaryMetric.value;
  const secondaryKey = localSecondaryMetric.value;
  const showSec = hasSecondary.value && secondaryKey !== 'none';
  const showComp = localCompare.value && props.previousSeries.length > 0;

  const xLabels = props.series.map((point) => point.bucket_key);
  const primaryValues = props.series.map((point) =>
    toPlotNumber(readPointMetricValue(point, primaryKey)),
  );
  const secondaryValues = showSec
    ? props.series.map((point) => toPlotNumber(readPointMetricValue(point, secondaryKey)))
    : [];

  const prevPrimaryValues = showComp
    ? xLabels.map((bucket) => {
        const prev = alignedPreviousByBucket.value.get(bucket);
        return prev ? toPlotNumber(readPointMetricValue(prev, primaryKey)) : null;
      })
    : [];

  const prevSecondaryValues =
    showComp && showSec
      ? xLabels.map((bucket) => {
          const prev = alignedPreviousByBucket.value.get(bucket);
          return prev ? toPlotNumber(readPointMetricValue(prev, secondaryKey)) : null;
        })
      : [];

  const primaryColor = tokens.primaryColor;
  const secondaryColor = tokens.successColor;
  const prevPrimaryColor = tokens.isDark ? 'rgba(96, 165, 250, 0.58)' : 'rgba(22, 119, 255, 0.48)';
  const prevSecondaryColor = tokens.isDark ? 'rgba(52, 211, 153, 0.58)' : 'rgba(16, 185, 129, 0.48)';

  const annotationScatterData: Array<{
    value: [string, number];
    annotations: TrendAnnotationItem[];
    symbolSize: number;
    itemStyle: { color: string; borderColor: string; borderWidth: number };
    label: {
      show: boolean;
      formatter: string;
      color: string;
      fontSize: number;
      fontWeight: 700;
    };
  }> = [];

  const markLineData: Array<{
    xAxis: string;
    lineStyle: { color: string; type: 'dashed'; width: number; opacity: number };
  }> = [];

  props.series.forEach((point, idx) => {
    const anns = annotationsByBucket.value.get(point.bucket_key);
    if (!anns || anns.length === 0) {
      return;
    }
    const isHighlighted =
      props.activeAnnotationId !== null &&
      anns.some((item) => item.id === props.activeAnnotationId);
    const lead = anns[0];
    const color = tokens.annotationColors[lead.event_type] ?? tokens.warningColor;

    markLineData.push({
      xAxis: point.bucket_key,
      lineStyle: {
        color,
        type: 'dashed',
        width: isHighlighted ? 2 : 1,
        opacity: isHighlighted ? 0.9 : 0.45,
      },
    });

    annotationScatterData.push({
      value: [point.bucket_key, primaryValues[idx] ?? 0],
      annotations: anns,
      symbolSize: isHighlighted ? 34 : 26,
      itemStyle: {
        color,
        borderColor: tokens.surfaceBg,
        borderWidth: isHighlighted ? 2.5 : 1.5,
      },
      label: {
        show: anns.length > 1,
        formatter: String(anns.length),
        color: '#ffffff',
        fontSize: 10,
        fontWeight: 700,
      },
    });
  });

  const primarySeriesName = getMetricLabel(primaryKey);
  const secondarySeriesName = showSec ? getMetricLabel(secondaryKey) : '';
  const comparePrimaryName = `${primarySeriesName} (${t('charts.previousPeriod')})`;
  const compareSecondaryName = `${secondarySeriesName} (${t('charts.previousPeriod')})`;
  const markerSeriesName = t('charts.annotationsMarker');

  const seriesList: SeriesOption[] = [
    {
      name: primarySeriesName,
      type: 'line',
      yAxisIndex: 0,
      smooth: 0.25,
      showSymbol: props.series.length <= 15,
      symbol: 'circle',
      symbolSize: 6,
      data: primaryValues,
      lineStyle: {
        width: 2.5,
        color: primaryColor,
      },
      itemStyle: {
        color: primaryColor,
      },
      areaStyle: {
        color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [
          { offset: 0, color: tokens.isDark ? 'rgba(59, 130, 246, 0.24)' : 'rgba(22, 119, 255, 0.16)' },
          { offset: 1, color: tokens.isDark ? 'rgba(59, 130, 246, 0.01)' : 'rgba(22, 119, 255, 0.01)' },
        ]),
      },
      markLine:
        markLineData.length > 0
          ? {
              silent: true,
              symbol: ['none', 'none'],
              label: { show: false },
              data: markLineData,
            }
          : undefined,
    },
  ];

  if (showSec) {
    seriesList.push({
      name: secondarySeriesName,
      type: 'line',
      yAxisIndex: 1,
      smooth: 0.25,
      showSymbol: props.series.length <= 15,
      symbol: 'diamond',
      symbolSize: 6,
      data: secondaryValues,
      lineStyle: {
        width: 2.2,
        color: secondaryColor,
      },
      itemStyle: {
        color: secondaryColor,
      },
    });
  }

  if (showComp) {
    seriesList.push({
      name: comparePrimaryName,
      type: 'line',
      yAxisIndex: 0,
      smooth: 0.25,
      showSymbol: false,
      symbol: 'circle',
      symbolSize: 5,
      data: prevPrimaryValues,
      lineStyle: {
        width: 1.8,
        type: 'dashed',
        color: prevPrimaryColor,
      },
      itemStyle: {
        color: prevPrimaryColor,
      },
    });

    if (showSec) {
      seriesList.push({
        name: compareSecondaryName,
        type: 'line',
        yAxisIndex: 1,
        smooth: 0.25,
        showSymbol: false,
        symbol: 'diamond',
        symbolSize: 5,
        data: prevSecondaryValues,
        lineStyle: {
          width: 1.8,
          type: 'dashed',
          color: prevSecondaryColor,
        },
        itemStyle: {
          color: prevSecondaryColor,
        },
      });
    }
  }

  if (annotationScatterData.length > 0) {
    seriesList.push({
      name: markerSeriesName,
      type: 'scatter',
      yAxisIndex: 0,
      symbol: 'pin',
      z: 12,
      data: annotationScatterData,
    });
  }

  const yAxes: EChartsOption['yAxis'] = [
    {
      type: 'value',
      name: primarySeriesName,
      nameTextStyle: {
        color: tokens.textMuted,
        fontSize: 11,
        padding: [0, 0, 4, 0],
      },
      splitLine: {
        lineStyle: {
          color: tokens.gridLineColor,
          type: 'dashed',
        },
      },
      axisLabel: {
        color: tokens.textSecondary,
        fontSize: 11,
        formatter: (value: number) => formatAxisTickValue(value, primaryKey, props.currency),
      },
    },
  ];

  if (showSec) {
    yAxes.push({
      type: 'value',
      name: secondarySeriesName,
      nameTextStyle: {
        color: tokens.textMuted,
        fontSize: 11,
        padding: [0, 0, 4, 0],
      },
      splitLine: { show: false },
      axisLabel: {
        color: tokens.textSecondary,
        fontSize: 11,
        formatter: (value: number) => formatAxisTickValue(value, secondaryKey, props.currency),
      },
    });
  }

  return {
    backgroundColor: 'transparent',
    animationDuration: 320,
    tooltip: buildBaseTooltipConfig(tokens, {
      trigger: 'axis',
      axisPointer: {
        type: 'cross',
        lineStyle: {
          color: tokens.axisLineColor,
          type: 'dashed',
        },
      },
      formatter: (rawParams: unknown) => {
        const items = Array.isArray(rawParams) ? rawParams : [rawParams];
        const first = items[0] as { dataIndex?: number; axisValueLabel?: string } | undefined;
        const idx = first?.dataIndex ?? 0;
        const point = props.series[idx];
        const bucketKey = point?.bucket_key ?? first?.axisValueLabel ?? '';
        const prevPoint = showComp ? alignedPreviousByBucket.value.get(bucketKey) : undefined;

        const header = prevPoint
          ? `${bucketKey}  (${t('charts.previousPeriod')}: ${prevPoint.bucket_key})`
          : bucketKey;

        const rows: string[] = [];
        rows.push(
          buildTooltipRowHtml(
            primarySeriesName,
            formatChartMetricValue(readPointMetricValue(point, primaryKey), primaryKey, props.currency),
            `<span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:${primaryColor};"></span>`,
          ),
        );

        if (showSec) {
          rows.push(
            buildTooltipRowHtml(
              secondarySeriesName,
              formatChartMetricValue(readPointMetricValue(point, secondaryKey), secondaryKey, props.currency),
              `<span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:${secondaryColor};"></span>`,
            ),
          );
        }

        if (prevPoint) {
          rows.push(
            buildTooltipRowHtml(
              comparePrimaryName,
              formatChartMetricValue(readPointMetricValue(prevPoint, primaryKey), primaryKey, props.currency),
              `<span style="display:inline-block;width:10px;border-top:2px dashed ${prevPrimaryColor};"></span>`,
              tokens.textSecondary,
            ),
          );
          if (showSec) {
            rows.push(
              buildTooltipRowHtml(
                compareSecondaryName,
                formatChartMetricValue(readPointMetricValue(prevPoint, secondaryKey), secondaryKey, props.currency),
                `<span style="display:inline-block;width:10px;border-top:2px dashed ${prevSecondaryColor};"></span>`,
                tokens.textSecondary,
              ),
            );
          }
        }

        const bucketAnns = annotationsByBucket.value.get(bucketKey) ?? [];
        let footerHtml = '';
        if (bucketAnns.length > 0) {
          const annItemsHtml = bucketAnns
            .slice(0, 4)
            .map((ann) => {
              const color = tokens.annotationColors[ann.event_type] ?? tokens.warningColor;
              const typeLabel = getEventTypeLabel(ann.event_type);
              const ts = formatDateTime(ann.event_at, appStore.timezone, 'YYYY-MM-DD HH:mm');
              const detailSummary = formatAnnotationDetailSummary(ann.detail);
              return `<div style="margin-top:6px;">
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                  <span style="display:inline-block;padding:1px 6px;border-radius:4px;font-size:10px;font-weight:700;color:#ffffff;background:${color};">${escapeHtml(typeLabel)}</span>
                  <span style="font-size:11px;color:${tokens.textMuted};font-variant-numeric:tabular-nums;">${escapeHtml(ts)}</span>
                </div>
                <div style="font-size:12px;font-weight:600;color:${tokens.textPrimary};margin-top:2px;white-space:normal;">${escapeHtml(ann.title)}</div>
                <div style="font-size:11px;color:${tokens.textSecondary};margin-top:1px;white-space:normal;">
                  ${escapeHtml(ann.actor_name)}${detailSummary ? ` · ${escapeHtml(detailSummary)}` : ''}
                </div>
              </div>`;
            })
            .join('');

          const extraCount =
            bucketAnns.length > 4
              ? `<div style="font-size:11px;color:${tokens.textMuted};margin-top:4px;">+${bucketAnns.length - 4}</div>`
              : '';

          footerHtml = `<div style="font-size:11px;font-weight:700;color:${tokens.textSecondary};">${escapeHtml(
            t('charts.annotationsCount', { count: bucketAnns.length }),
          )}</div>${annItemsHtml}${extraCount}`;
        }

        return buildTooltipWrapperHtml(header, rows.join(''), tokens, footerHtml);
      },
    }),
    legend: {
      top: 0,
      left: 0,
      itemWidth: 14,
      itemHeight: 8,
      textStyle: {
        color: tokens.textSecondary,
        fontSize: 12,
      },
    },
    grid: {
      top: 40,
      left: 14,
      right: showSec ? 16 : 18,
      bottom: 12,
      containLabel: true,
    },
    xAxis: {
      type: 'category',
      boundaryGap: props.series.length <= 1,
      data: xLabels,
      axisLine: { lineStyle: { color: tokens.gridLineColor } },
      axisTick: { alignWithLabel: true, lineStyle: { color: tokens.gridLineColor } },
      axisLabel: {
        color: tokens.textSecondary,
        fontSize: 11,
      },
    },
    yAxis: yAxes,
    series: seriesList,
  };
});

function handleChartClick(params: ECElementEvent): void {
  const dataRecord = params.data as { annotations?: TrendAnnotationItem[] } | undefined;
  if (dataRecord?.annotations && dataRecord.annotations.length > 0) {
    emit('annotationClick', dataRecord.annotations[0]);
    emit('bucketClick', dataRecord.annotations[0].bucket_key);
    return;
  }

  const idx = typeof params.dataIndex === 'number' ? params.dataIndex : -1;
  const point = idx >= 0 ? props.series[idx] : undefined;
  if (point) {
    emit('bucketClick', point.bucket_key);
    const anns = annotationsByBucket.value.get(point.bucket_key);
    if (anns && anns.length > 0) {
      emit('annotationClick', anns[0]);
    }
  }
}
</script>

<template>
  <div class="trend-chart-wrap">
    <div v-if="showControls" class="trend-controls-bar">
      <div class="trend-controls-left">
        <div class="control-inline">
          <span class="control-label">{{ t('dashboard.trends.granularity') }}</span>
          <a-radio-group
            :value="localGranularity"
            size="small"
            button-style="solid"
            @update:value="handleGranularityChange"
          >
            <a-radio-button value="day">{{ t('dashboard.trends.granularities.day') }}</a-radio-button>
            <a-radio-button value="week">{{ t('dashboard.trends.granularities.week') }}</a-radio-button>
            <a-radio-button value="month">{{ t('dashboard.trends.granularities.month') }}</a-radio-button>
          </a-radio-group>
        </div>

        <div class="control-inline">
          <span class="control-label">{{ t('dashboard.trends.primaryMetric') }}</span>
          <a-select
            :value="localPrimaryMetric"
            :options="primaryMetricOptions"
            size="small"
            class="metric-select"
            @change="handlePrimaryMetricChange"
          />
        </div>

        <div class="control-inline">
          <span class="control-label">{{ t('dashboard.trends.secondaryMetric') }}</span>
          <a-select
            :value="localSecondaryMetric"
            :options="secondaryMetricOptions"
            size="small"
            class="metric-select"
            @change="handleSecondaryMetricChange"
          />
        </div>
      </div>

      <div class="trend-controls-right">
        <div class="control-inline">
          <span class="control-label">{{ t('dashboard.trends.compareOverlay') }}</span>
          <a-switch
            :checked="localCompare"
            size="small"
            @change="handleCompareChange"
          />
        </div>

        <a-tag color="blue" class="tabular-nums annotation-count-tag">
          <template #icon><PushpinOutlined /></template>
          {{ t('dashboard.trends.annotationCount', { count: filteredAnnotations.length }) }}
        </a-tag>
      </div>
    </div>

    <div v-if="showControls && annotations.length > 0" class="event-filter-strip">
      <span class="event-filter-label">{{ t('dashboard.trends.eventFilterLabel') }}:</span>
      <div class="event-filter-pills">
        <button
          v-for="evType in ANNOTATION_EVENT_TYPES"
          :key="evType"
          type="button"
          class="event-pill-btn"
          :class="{ active: activeEventTypeSet.has(evType) }"
          @click="toggleEventType(evType)"
        >
          <span
            class="event-pill-dot"
            :style="{ backgroundColor: themeTokens.annotationColors[evType] ?? themeTokens.warningColor }"
          />
          <span>{{ getEventTypeLabel(evType) }}</span>
        </button>

        <a-button type="link" size="small" class="event-bulk-link" @click="selectAllEventTypes">
          {{ t('dashboard.trends.allEvents') }}
        </a-button>
        <a-button type="link" size="small" class="event-bulk-link" @click="clearEventTypes">
          {{ t('dashboard.trends.clearEvents') }}
        </a-button>
      </div>
    </div>

    <BaseChart
      :option="chartOption"
      :loading="loading"
      :empty="series.length === 0"
      :height="height"
      @chart-click="handleChartClick"
    />
  </div>
</template>

<style scoped>
.trend-chart-wrap {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.trend-controls-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.trend-controls-left,
.trend-controls-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
}

.control-inline {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.control-label {
  font-size: 12px;
  color: var(--text-secondary);
  white-space: nowrap;
}

.metric-select {
  width: 170px;
}

.annotation-count-tag {
  margin: 0;
}

.event-filter-strip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 6px 10px;
  border-radius: var(--radius-sm);
  background-color: var(--bg-surface-subtle);
  border: 1px solid var(--border-subtle);
}

.event-filter-label {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-muted);
  white-space: nowrap;
}

.event-filter-pills {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.event-pill-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 8px;
  border-radius: 999px;
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  color: var(--text-muted);
  font-size: 11px;
  cursor: pointer;
  opacity: 0.6;
  transition: all 0.15s ease;
}

.event-pill-btn.active {
  color: var(--text-primary);
  border-color: var(--border-strong);
  opacity: 1;
  font-weight: 500;
}

.event-pill-btn:hover {
  border-color: var(--accent-primary);
}

.event-pill-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  flex-shrink: 0;
}

.event-bulk-link {
  padding: 0 4px;
  height: auto;
  font-size: 11px;
}
</style>
