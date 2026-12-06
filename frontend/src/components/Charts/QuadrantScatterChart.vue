<script setup lang="ts">
import { computed } from 'vue';
import type { ECElementEvent, EChartsOption, SeriesOption } from 'echarts';
import { useI18n } from 'vue-i18n';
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
  QUADRANT_CLASSIFICATIONS,
  type QuadrantClassification,
  type QuadrantPointItem,
} from '@/types/phase3';

const props = withDefaults(
  defineProps<{
    points: QuadrantPointItem[];
    xMetric: string;
    yMetric: string;
    xBenchmark: string | number;
    yBenchmark: string | number;
    higherYIsBetter?: boolean;
    currency?: string;
    loading?: boolean;
    selectedEntityId?: number | null;
    height?: string | number;
  }>(),
  {
    higherYIsBetter: true,
    currency: 'USD',
    loading: false,
    selectedEntityId: null,
    height: '420px',
  },
);

const emit = defineEmits<{
  pointClick: [point: QuadrantPointItem];
}>();

const { t } = useI18n();
const appStore = useAppStore();

const themeTokens = computed(() => getChartThemeTokens(appStore.isDark));

function getMetricLabel(metricKey: string): string {
  const key = `analytics.metrics.${metricKey}`;
  const translated = t(key);
  return translated === key ? metricKey.toUpperCase() : translated;
}

function getQuadrantLabel(quadrant: QuadrantClassification): string {
  return t(`analytics.quadrant.quadrants.${quadrant}`);
}

const chartOption = computed<EChartsOption>(() => {
  const tokens = themeTokens.value;
  const xBench = toPlotNumber(props.xBenchmark);
  const yBench = toPlotNumber(props.yBenchmark);

  const sizes = props.points.map((pt) =>
    Math.max(0, toPlotNumber(pt.size ?? pt.metrics?.sales ?? pt.metrics?.spend ?? 0)),
  );
  const maxSize = sizes.length > 0 ? Math.max(...sizes) : 0;

  const computeBubbleSize = (rawSize: number): number => {
    if (maxSize <= 0 || rawSize <= 0) {
      return 12;
    }
    const ratio = Math.sqrt(rawSize / maxSize);
    return Math.round(12 + ratio * 24);
  };

  const xAll = [...props.points.map((p) => toPlotNumber(p.x)), xBench];
  const yAll = [...props.points.map((p) => toPlotNumber(p.y)), yBench];
  const xMaxRaw = xAll.length > 0 ? Math.max(...xAll) : 100;
  const yMaxRaw = yAll.length > 0 ? Math.max(...yAll) : 10;
  const xPaddingMax = xMaxRaw > 0 ? xMaxRaw * 1.12 : 10;
  const yPaddingMax = yMaxRaw > 0 ? yMaxRaw * 1.15 : 10;

  const grouped: Record<
    QuadrantClassification,
    Array<{
      value: [number, number, number];
      point: QuadrantPointItem;
      symbolSize: number;
      itemStyle: {
        color: string;
        opacity: number;
        borderColor: string;
        borderWidth: number;
      };
    }>
  > = {
    star: [],
    potential: [],
    waste: [],
    observe: [],
  };

  for (const pt of props.points) {
    const quadrant = QUADRANT_CLASSIFICATIONS.includes(pt.quadrant)
      ? pt.quadrant
      : 'observe';
    const xVal = toPlotNumber(pt.x);
    const yVal = toPlotNumber(pt.y);
    const sizeVal = Math.max(0, toPlotNumber(pt.size ?? pt.metrics?.sales ?? pt.metrics?.spend ?? 0));
    const isSelected = props.selectedEntityId !== null && props.selectedEntityId === pt.entity_id;
    const qColor = tokens.quadrantColors[quadrant].color;

    grouped[quadrant].push({
      value: [xVal, yVal, sizeVal],
      point: pt,
      symbolSize: isSelected ? Math.max(22, computeBubbleSize(sizeVal) + 6) : computeBubbleSize(sizeVal),
      itemStyle: {
        color: qColor,
        opacity: isSelected ? 1 : 0.82,
        borderColor: isSelected ? tokens.textPrimary : tokens.surfaceBg,
        borderWidth: isSelected ? 2.5 : 1.5,
      },
    });
  }

  const xFormattedBench = formatChartMetricValue(props.xBenchmark, props.xMetric, props.currency);
  const yFormattedBench = formatChartMetricValue(props.yBenchmark, props.yMetric, props.currency);

  const seriesList: SeriesOption[] = QUADRANT_CLASSIFICATIONS.map((q, idx) => {
    const qStyle = tokens.quadrantColors[q];
    const baseSeries: SeriesOption = {
      name: getQuadrantLabel(q),
      type: 'scatter',
      data: grouped[q],
      itemStyle: {
        color: qStyle.color,
      },
      emphasis: {
        scale: 1.25,
        focus: 'self',
      },
    };

    if (idx === 0) {
      baseSeries.markLine = {
        silent: true,
        symbol: ['none', 'none'],
        lineStyle: {
          color: tokens.axisLineColor,
          type: 'dashed',
          width: 1.5,
        },
        label: {
          color: tokens.textSecondary,
          backgroundColor: tokens.surfaceSubtleBg,
          borderColor: tokens.gridLineColor,
          borderWidth: 1,
          borderRadius: 4,
          padding: [2, 6],
          fontSize: 11,
        },
        data: [
          {
            xAxis: xBench,
            label: {
              position: 'insideEndTop',
              formatter: () => t('charts.xBenchmark', { value: xFormattedBench }),
            },
          },
          {
            yAxis: yBench,
            label: {
              position: 'insideEndTop',
              formatter: () => t('charts.yBenchmark', { value: yFormattedBench }),
            },
          },
        ],
      };
    }

    return baseSeries;
  });

  const topRightQ: QuadrantClassification = props.higherYIsBetter ? 'star' : 'waste';
  const topLeftQ: QuadrantClassification = props.higherYIsBetter ? 'potential' : 'observe';
  const bottomRightQ: QuadrantClassification = props.higherYIsBetter ? 'waste' : 'star';
  const bottomLeftQ: QuadrantClassification = props.higherYIsBetter ? 'observe' : 'potential';

  const makeCornerGraphic = (
    quadrant: QuadrantClassification,
    pos: { left?: number; right?: number; top?: number; bottom?: number },
  ) => {
    const styleCfg = tokens.quadrantColors[quadrant];
    return {
      type: 'text' as const,
      silent: true,
      z: 1,
      ...pos,
      style: {
        text: getQuadrantLabel(quadrant),
        fill: styleCfg.color,
        backgroundColor: styleCfg.softBg,
        borderColor: styleCfg.border,
        borderWidth: 1,
        borderRadius: 4,
        padding: [3, 8],
        fontSize: 11,
        fontWeight: 600,
      },
    };
  };

  return {
    backgroundColor: 'transparent',
    animationDuration: 320,
    tooltip: buildBaseTooltipConfig(tokens, {
      trigger: 'item',
      formatter: (rawParam: unknown) => {
        const param = rawParam as { data?: { point?: QuadrantPointItem } };
        const pt = param?.data?.point;
        if (!pt) {
          return '';
        }
        const qColor = tokens.quadrantColors[pt.quadrant]?.color ?? tokens.primaryColor;
        const header = pt.code ? `${pt.label} (${pt.code})` : pt.label;
        const quadrantBadge = `<div style="margin-bottom:6px;">
          <span style="display:inline-block;padding:1px 7px;border-radius:4px;font-size:10px;font-weight:700;color:#ffffff;background:${qColor};">${escapeHtml(
            getQuadrantLabel(pt.quadrant),
          )}</span>
        </div>`;

        const rows = [
          quadrantBadge,
          buildTooltipRowHtml(
            getMetricLabel(props.xMetric),
            formatChartMetricValue(pt.x, props.xMetric, props.currency),
          ),
          buildTooltipRowHtml(
            getMetricLabel(props.yMetric),
            formatChartMetricValue(pt.y, props.yMetric, props.currency),
          ),
          `<div style="height:1px;background:${tokens.gridLineColor};margin:5px 0;"></div>`,
          buildTooltipRowHtml(
            getMetricLabel('spend'),
            formatChartMetricValue(pt.metrics?.spend, 'spend', props.currency),
          ),
          buildTooltipRowHtml(
            getMetricLabel('sales'),
            formatChartMetricValue(pt.metrics?.sales, 'sales', props.currency),
          ),
          buildTooltipRowHtml(
            getMetricLabel('roas'),
            formatChartMetricValue(pt.metrics?.roas, 'roas', props.currency),
          ),
          buildTooltipRowHtml(
            getMetricLabel('acos'),
            formatChartMetricValue(pt.metrics?.acos, 'acos', props.currency),
          ),
          buildTooltipRowHtml(
            getMetricLabel('clicks'),
            formatChartMetricValue(pt.metrics?.clicks, 'clicks', props.currency),
          ),
          buildTooltipRowHtml(
            getMetricLabel('orders'),
            formatChartMetricValue(pt.metrics?.orders, 'orders', props.currency),
          ),
          buildTooltipRowHtml(
            getMetricLabel('cvr'),
            formatChartMetricValue(pt.metrics?.cvr, 'cvr', props.currency),
          ),
        ].join('');

        const footer = `<span style="font-size:11px;color:${tokens.textMuted};">${escapeHtml(
          t('charts.clickToInspect'),
        )}</span>`;

        return buildTooltipWrapperHtml(header, rows, tokens, footer);
      },
    }),
    legend: {
      top: 0,
      left: 0,
      itemWidth: 10,
      itemHeight: 10,
      textStyle: {
        color: tokens.textSecondary,
        fontSize: 12,
      },
    },
    graphic:
      props.points.length > 0
        ? [
            makeCornerGraphic(topLeftQ, { left: 78, top: 48 }),
            makeCornerGraphic(topRightQ, { right: 32, top: 48 }),
            makeCornerGraphic(bottomLeftQ, { left: 78, bottom: 54 }),
            makeCornerGraphic(bottomRightQ, { right: 32, bottom: 54 }),
          ]
        : [],
    grid: {
      top: 44,
      right: 28,
      bottom: 44,
      left: 20,
      containLabel: true,
    },
    xAxis: {
      type: 'value',
      name: getMetricLabel(props.xMetric),
      nameLocation: 'middle',
      nameGap: 26,
      min: 0,
      max: Number(xPaddingMax.toFixed(4)),
      nameTextStyle: {
        color: tokens.textSecondary,
        fontSize: 12,
        fontWeight: 600,
      },
      splitLine: {
        lineStyle: { color: tokens.gridLineColor, type: 'dashed' },
      },
      axisLine: { lineStyle: { color: tokens.gridLineColor } },
      axisLabel: {
        color: tokens.textSecondary,
        fontSize: 11,
        formatter: (value: number) => formatAxisTickValue(value, props.xMetric, props.currency),
      },
    },
    yAxis: {
      type: 'value',
      name: getMetricLabel(props.yMetric),
      min: 0,
      max: Number(yPaddingMax.toFixed(4)),
      nameTextStyle: {
        color: tokens.textSecondary,
        fontSize: 12,
        fontWeight: 600,
        padding: [0, 0, 4, 0],
      },
      splitLine: {
        lineStyle: { color: tokens.gridLineColor, type: 'dashed' },
      },
      axisLine: { lineStyle: { color: tokens.gridLineColor } },
      axisLabel: {
        color: tokens.textSecondary,
        fontSize: 11,
        formatter: (value: number) => formatAxisTickValue(value, props.yMetric, props.currency),
      },
    },
    series: seriesList,
  };
});

function handleChartClick(params: ECElementEvent): void {
  const dataRecord = params.data as { point?: QuadrantPointItem } | undefined;
  if (dataRecord?.point) {
    emit('pointClick', dataRecord.point);
  }
}
</script>

<template>
  <div class="quadrant-chart-wrap">
    <BaseChart
      :option="chartOption"
      :loading="loading"
      :empty="points.length === 0"
      :height="height"
      @chart-click="handleChartClick"
    />
  </div>
</template>

<style scoped>
.quadrant-chart-wrap {
  width: 100%;
}
</style>
