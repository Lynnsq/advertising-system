<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { InfoCircleOutlined } from '@ant-design/icons-vue';
import {
  formatCurrency,
  formatDecimal,
  formatNumber,
  formatPercent,
  parseDecimalToScaledInt,
} from '@/utils/decimal';

const props = withDefaults(
  defineProps<{
    value: string | number | null | undefined;
    type?: 'currency' | 'number' | 'percent' | 'decimal';
    currency?: string;
    decimals?: number;
    advertisedSales?: string | number | null;
    otherSales?: string | number | null;
    prefix?: string;
    suffix?: string;
    align?: 'right' | 'left' | 'center';
    inline?: boolean;
    mutedZero?: boolean;
    strong?: boolean;
  }>(),
  {
    type: 'number',
    currency: 'USD',
    decimals: undefined,
    advertisedSales: undefined,
    otherSales: undefined,
    prefix: '',
    suffix: '',
    align: 'right',
    inline: false,
    mutedZero: false,
    strong: false,
  },
);

const { t } = useI18n();

const resolvedDecimals = computed<number>(() => {
  if (typeof props.decimals === 'number') {
    return props.decimals;
  }
  switch (props.type) {
    case 'currency':
    case 'percent':
      return 2;
    case 'decimal':
      return 4;
    case 'number':
    default:
      return 0;
  }
});

const formattedValue = computed<string>(() => {
  if (props.value === null || props.value === undefined || props.value === '') {
    return '--';
  }
  switch (props.type) {
    case 'currency':
      return formatCurrency(props.value, props.currency, resolvedDecimals.value);
    case 'percent':
      return formatPercent(props.value, resolvedDecimals.value);
    case 'decimal':
      return formatDecimal(props.value, resolvedDecimals.value, true);
    case 'number':
    default:
      return formatNumber(props.value, resolvedDecimals.value);
  }
});

const isZeroOrEmpty = computed<boolean>(() => {
  if (formattedValue.value === '--') {
    return true;
  }
  const scaled = parseDecimalToScaledInt(props.value, resolvedDecimals.value);
  return scaled === 0n;
});

const hasSalesBreakdown = computed<boolean>(() => {
  const hasAdv = props.advertisedSales !== undefined && props.advertisedSales !== null;
  const hasOther = props.otherSales !== undefined && props.otherSales !== null;
  return (hasAdv || hasOther) && formattedValue.value !== '--';
});

const formattedAdvertisedSales = computed<string>(() =>
  formatCurrency(props.advertisedSales ?? 0, props.currency, resolvedDecimals.value),
);

const formattedOtherSales = computed<string>(() =>
  formatCurrency(props.otherSales ?? 0, props.currency, resolvedDecimals.value),
);

const rootClasses = computed(() => [
  'metric-number',
  'tabular-nums',
  `align-${props.align}`,
  {
    'is-inline': props.inline,
    'is-strong': props.strong,
    'is-muted': props.mutedZero && isZeroOrEmpty.value,
    'has-breakdown': hasSalesBreakdown.value,
  },
]);
</script>

<template>
  <a-tooltip v-if="hasSalesBreakdown" placement="topRight">
    <template #title>
      <div class="sales-breakdown-tooltip">
        <div class="breakdown-title">{{ t('ads.metrics.salesBreakdownTitle') }}</div>
        <div class="breakdown-row">
          <span>{{ t('ads.metrics.advertisedSales') }}</span>
          <span class="tabular-nums breakdown-val">{{ formattedAdvertisedSales }}</span>
        </div>
        <div class="breakdown-row">
          <span>{{ t('ads.metrics.otherSales') }}</span>
          <span class="tabular-nums breakdown-val">{{ formattedOtherSales }}</span>
        </div>
        <div class="breakdown-divider" />
        <div class="breakdown-row breakdown-total">
          <span>{{ t('ads.metrics.sales') }}</span>
          <span class="tabular-nums breakdown-val">{{ formattedValue }}</span>
        </div>
      </div>
    </template>
    <span :class="rootClasses">
      <span v-if="prefix" class="metric-affix">{{ prefix }}</span>
      <span class="metric-val">{{ formattedValue }}</span>
      <span v-if="suffix" class="metric-affix">{{ suffix }}</span>
      <InfoCircleOutlined class="breakdown-icon" />
    </span>
  </a-tooltip>

  <span v-else :class="rootClasses">
    <span v-if="prefix" class="metric-affix">{{ prefix }}</span>
    <span class="metric-val">{{ formattedValue }}</span>
    <span v-if="suffix" class="metric-affix">{{ suffix }}</span>
  </span>
</template>

<style scoped>
.metric-number {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  width: 100%;
  font-variant-numeric: tabular-nums;
  font-feature-settings: 'tnum';
  color: var(--text-primary);
  white-space: nowrap;
}

.metric-number.is-inline {
  width: auto;
}

.metric-number.align-left {
  justify-content: flex-start;
  text-align: left;
}

.metric-number.align-center {
  justify-content: center;
  text-align: center;
}

.metric-number.align-right {
  justify-content: flex-end;
  text-align: right;
}

.metric-number.is-strong {
  font-weight: 600;
}

.metric-number.is-muted {
  color: var(--text-muted);
}

.metric-number.has-breakdown {
  cursor: help;
}

.metric-number.has-breakdown .metric-val {
  border-bottom: 1px dashed var(--border-strong);
}

.metric-affix {
  color: var(--text-secondary);
  font-size: 0.92em;
}

.breakdown-icon {
  font-size: 11px;
  color: var(--accent-primary);
  opacity: 0.85;
}

.sales-breakdown-tooltip {
  min-width: 230px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 12px;
}

.breakdown-title {
  font-weight: 600;
  margin-bottom: 2px;
}

.breakdown-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.breakdown-val {
  font-weight: 600;
}

.breakdown-divider {
  height: 1px;
  background-color: rgba(255, 255, 255, 0.2);
  margin: 2px 0;
}

.breakdown-total {
  font-weight: 600;
}
</style>
