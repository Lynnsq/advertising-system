<script setup lang="ts">
import { computed } from 'vue';
import type { ECElementEvent, EChartsOption } from 'echarts';
import { useI18n } from 'vue-i18n';
import BaseChart from '@/components/Charts/BaseChart.vue';
import {
  buildBaseTooltipConfig,
  buildTooltipRowHtml,
  buildTooltipWrapperHtml,
  getChartThemeTokens,
  toPlotNumber,
} from '@/components/Charts/echartsTheme';
import { useAppStore } from '@/stores/app';
import type { FunnelStageItem } from '@/types/phase3';
import { formatCurrency, formatNumber, formatPercent } from '@/utils/decimal';

const props = withDefaults(
  defineProps<{
    stages: FunnelStageItem[];
    currency?: string;
    loading?: boolean;
    height?: string | number;
  }>(),
  {
    currency: 'USD',
    loading: false,
    height: '360px',
  },
);

const emit = defineEmits<{
  stageClick: [stage: FunnelStageItem];
}>();

const { t } = useI18n();
const appStore = useAppStore();

const themeTokens = computed(() => getChartThemeTokens(appStore.isDark));

const isEmpty = computed(
  () =>
    props.stages.length === 0 ||
    props.stages.every((stage) => toPlotNumber(stage.value) <= 0),
);

function getStageLabel(key: string): string {
  const i18nKey = `analytics.funnel.stages.${key}`;
  const translated = t(i18nKey);
  return translated === i18nKey ? key : translated;
}

function formatStageValue(stage: FunnelStageItem, usePrevious = false): string {
  const raw = usePrevious ? stage.previous_value : stage.value;
  if (raw === null || raw === undefined || raw === '') {
    return '--';
  }
  const isCurrency = stage.format === 'currency' || stage.key === 'sales';
  return isCurrency
    ? formatCurrency(raw, stage.currency || props.currency, 2)
    : formatNumber(raw, 0);
}

const chartOption = computed<EChartsOption>(() => {
  const tokens = themeTokens.value;
  const count = props.stages.length;
  const maxWidth = 100;
  const minWidth = 34;

  const funnelData = props.stages.map((stage, index) => {
    const ratio = count > 1 ? index / (count - 1) : 0;
    const visualValue = Math.round(maxWidth - ratio * (maxWidth - minWidth));
    const color = tokens.palette[index % tokens.palette.length];
    return {
      value: visualValue,
      name: getStageLabel(stage.key),
      stage,
      itemStyle: {
        color,
        borderColor: tokens.surfaceBg,
        borderWidth: 2,
      },
    };
  });

  return {
    backgroundColor: 'transparent',
    animationDuration: 360,
    tooltip: buildBaseTooltipConfig(tokens, {
      trigger: 'item',
      formatter: (rawParam: unknown) => {
        const param = rawParam as { data?: { stage?: FunnelStageItem } };
        const stage = param?.data?.stage;
        if (!stage) {
          return '';
        }

        const rows: string[] = [
          buildTooltipRowHtml(t('analytics.funnel.columns.currentValue'), formatStageValue(stage, false)),
        ];

        if (stage.previous_value !== undefined && stage.previous_value !== null) {
          rows.push(
            buildTooltipRowHtml(
              t('analytics.funnel.columns.previousValue'),
              formatStageValue(stage, true),
              '',
              tokens.textSecondary,
            ),
          );
        }

        if (stage.change_pct !== undefined && stage.change_pct !== null) {
          const pctNum = toPlotNumber(stage.change_pct);
          const sign = pctNum > 0 ? '+' : '';
          rows.push(
            buildTooltipRowHtml(
              t('analytics.funnel.columns.changePct'),
              `${sign}${formatPercent(stage.change_pct, 2)}`,
            ),
          );
        }

        if (stage.step_conversion_rate !== undefined && stage.step_conversion_rate !== null) {
          rows.push(
            buildTooltipRowHtml(
              t('charts.stageConversion'),
              formatPercent(stage.step_conversion_rate, 2),
            ),
          );
        }

        if (stage.cumulative_conversion_rate !== undefined && stage.cumulative_conversion_rate !== null) {
          rows.push(
            buildTooltipRowHtml(
              t('charts.cumulativeConversion'),
              formatPercent(stage.cumulative_conversion_rate, 2),
            ),
          );
        }

        if (stage.key === 'sales' && (stage.advertised_sales !== undefined || stage.other_sales !== undefined)) {
          rows.push(`<div style="height:1px;background:${tokens.gridLineColor};margin:5px 0;"></div>`);
          rows.push(
            buildTooltipRowHtml(
              t('dashboard.salesBreakdown.advertisedSales'),
              formatCurrency(stage.advertised_sales ?? 0, stage.currency || props.currency, 2),
            ),
          );
          rows.push(
            buildTooltipRowHtml(
              t('dashboard.salesBreakdown.otherSales'),
              formatCurrency(stage.other_sales ?? 0, stage.currency || props.currency, 2),
            ),
          );
        }

        return buildTooltipWrapperHtml(getStageLabel(stage.key), rows.join(''), tokens);
      },
    }),
    series: [
      {
        name: t('analytics.funnel.chartTitle'),
        type: 'funnel',
        left: '12%',
        right: '12%',
        top: 16,
        bottom: 16,
        width: '76%',
        minSize: '30%',
        maxSize: '100%',
        sort: 'none',
        gap: 4,
        label: {
          show: true,
          position: 'inside',
          color: '#ffffff',
          fontWeight: 600,
          fontSize: 12,
          formatter: (rawParam: unknown) => {
            const param = rawParam as { data?: { stage?: FunnelStageItem } };
            const stage = param?.data?.stage;
            if (!stage) {
              return '';
            }
            const name = getStageLabel(stage.key);
            const val = formatStageValue(stage, false);
            const conv =
              stage.step_conversion_rate !== undefined && stage.step_conversion_rate !== null
                ? ` · ${formatPercent(stage.step_conversion_rate, 2)}`
                : '';
            return `${name}: ${val}${conv}`;
          },
        },
        labelLine: {
          show: false,
        },
        emphasis: {
          label: {
            fontSize: 13,
            fontWeight: 700,
          },
        },
        data: funnelData,
      },
    ],
  };
});

function handleChartClick(params: ECElementEvent): void {
  const dataRecord = params.data as { stage?: FunnelStageItem } | undefined;
  if (dataRecord?.stage) {
    emit('stageClick', dataRecord.stage);
  }
}
</script>

<template>
  <div class="funnel-chart-wrap">
    <BaseChart
      :option="chartOption"
      :loading="loading"
      :empty="isEmpty"
      :height="height"
      @chart-click="handleChartClick"
    />
  </div>
</template>

<style scoped>
.funnel-chart-wrap {
  width: 100%;
}
</style>
