<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import {
  ArrowDownOutlined,
  ArrowUpOutlined,
  BankOutlined,
  MinusOutlined,
  ReloadOutlined,
} from '@ant-design/icons-vue';
import { fetchAnalyticsFunnel } from '@/api/analytics';
import { extractApiError } from '@/api/http';
import AnalyticsFilterBar from '@/components/Analytics/AnalyticsFilterBar.vue';
import ConversionFunnelChart from '@/components/Charts/ConversionFunnelChart.vue';
import { getChartThemeTokens } from '@/components/Charts/echartsTheme';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import ProTable from '@/components/ProTable/ProTable.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { DisplayCurrency, ProTableColumn } from '@/types/phase2';
import type {
  AnalyticsFilterParams,
  FunnelResponse,
  FunnelStageItem,
} from '@/types/phase3';
import { formatCurrency, formatNumber, formatPercent, parseDecimalToScaledInt } from '@/utils/decimal';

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

const loading = ref<boolean>(false);
const funnelData = ref<FunnelResponse | null>(null);
const selectedStageKey = ref<string | null>(null);

let abortController: AbortController | null = null;
let requestSeq = 0;

const themeTokens = computed(() => getChartThemeTokens(appStore.isDark));

const activeCurrency = computed<string>(
  () => funnelData.value?.currency || filters.value.display_currency || defaultCurrency.value,
);

const stagesList = computed<FunnelStageItem[]>(() => funnelData.value?.stages ?? []);

const efficiencyCards = computed(() => {
  const conv = funnelData.value?.conversions;
  if (!conv) {
    return [];
  }
  return [
    {
      key: 'ctr',
      label: t('analytics.funnel.conversions.ctr'),
      value: conv.ctr,
      type: 'percent' as const,
      decimals: 2,
    },
    {
      key: 'cvr',
      label: t('analytics.funnel.conversions.cvr'),
      value: conv.cvr,
      type: 'percent' as const,
      decimals: 2,
    },
    {
      key: 'impression_to_order_rate',
      label: t('analytics.funnel.conversions.impression_to_order_rate'),
      value: conv.impression_to_order_rate,
      type: 'percent' as const,
      decimals: 4,
    },
    {
      key: 'units_per_order',
      label: t('analytics.funnel.conversions.units_per_order'),
      value: conv.units_per_order,
      type: 'decimal' as const,
      decimals: 2,
    },
    {
      key: 'aov',
      label: t('analytics.funnel.conversions.aov'),
      value: conv.aov,
      type: 'currency' as const,
      decimals: 2,
    },
    {
      key: 'cost_per_order',
      label: t('analytics.funnel.conversions.cost_per_order'),
      value: conv.cost_per_order,
      type: 'currency' as const,
      decimals: 2,
    },
    {
      key: 'revenue_per_click',
      label: t('analytics.funnel.conversions.revenue_per_click'),
      value: conv.revenue_per_click,
      type: 'currency' as const,
      decimals: 4,
    },
  ];
});

const columns = computed<Array<ProTableColumn<FunnelStageItem>>>(() => [
  {
    key: 'stage',
    title: t('analytics.funnel.columns.stage'),
    dataIndex: 'key',
    width: 220,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'value',
    title: t('analytics.funnel.columns.currentValue'),
    width: 165,
    isNumeric: true,
    align: 'right',
  },
  {
    key: 'previous_value',
    title: t('analytics.funnel.columns.previousValue'),
    width: 165,
    isNumeric: true,
    align: 'right',
  },
  {
    key: 'change_pct',
    title: t('analytics.funnel.columns.changePct'),
    width: 155,
    isNumeric: true,
    align: 'right',
  },
  {
    key: 'step_conversion_rate',
    title: t('analytics.funnel.columns.stepConversionRate'),
    width: 155,
    isNumeric: true,
    align: 'right',
  },
  {
    key: 'cumulative_conversion_rate',
    title: t('analytics.funnel.columns.cumulativeRate'),
    width: 155,
    isNumeric: true,
    align: 'right',
  },
  {
    key: 'sales_breakdown',
    title: t('analytics.funnel.columns.salesBreakdown'),
    width: 290,
    isNumeric: true,
    align: 'right',
  },
]);

function asStage(record: unknown): FunnelStageItem {
  return record as FunnelStageItem;
}

function rowClassName(record: FunnelStageItem): string {
  return record.key === selectedStageKey.value ? 'selected-stage-row' : '';
}

function stageIndex(key: string): number {
  const idx = stagesList.value.findIndex((s) => s.key === key);
  return idx >= 0 ? idx : 0;
}

function stageColor(key: string): string {
  const idx = stageIndex(key);
  return themeTokens.value.palette[idx % themeTokens.value.palette.length];
}

function getStageLabel(key: string): string {
  const i18nKey = `analytics.funnel.stages.${key}`;
  return te(i18nKey) ? t(i18nKey) : key;
}

function isCurrencyStage(stage: FunnelStageItem): boolean {
  return stage.format === 'currency' || stage.key === 'sales';
}

function formatStageRaw(
  raw: string | number | null | undefined,
  stage: FunnelStageItem,
): string {
  if (raw === null || raw === undefined || raw === '') {
    return '--';
  }
  return isCurrencyStage(stage)
    ? formatCurrency(raw, stage.currency || activeCurrency.value, 2)
    : formatNumber(raw, 0);
}

function deltaToneClass(stage: FunnelStageItem): string {
  if (stage.change_pct === null || stage.change_pct === undefined || stage.direction === 'flat') {
    return 'delta-neutral';
  }
  return stage.direction === 'up' ? 'delta-good' : 'delta-bad';
}

function formatChangePctText(stage: FunnelStageItem): string {
  if (stage.change_pct === null || stage.change_pct === undefined) {
    return t('dashboard.delta.noPrevious');
  }
  if (stage.direction === 'flat') {
    return t('dashboard.delta.flat');
  }
  const scaled = parseDecimalToScaledInt(stage.change_pct, 2);
  if (scaled === null) {
    return t('dashboard.delta.noPrevious');
  }
  const prefix = scaled > 0n ? '+' : '';
  return `${prefix}${formatPercent(stage.change_pct, 2)}`;
}

function clampPct(val: string | number | null | undefined): number {
  const num = Number(val ?? 0);
  if (!Number.isFinite(num) || num <= 0) {
    return 0;
  }
  return Math.min(100, Math.max(0, num));
}

function isAbortedError(err: unknown): boolean {
  if (err && typeof err === 'object') {
    const rec = err as { name?: string; message?: string };
    return rec.name === 'AbortError' || rec.name === 'CanceledError' || rec.message === 'canceled';
  }
  return false;
}

async function loadFunnel(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  abortController?.abort();
  const controller = new AbortController();
  abortController = controller;
  const seq = ++requestSeq;
  loading.value = true;

  try {
    const res = await fetchAnalyticsFunnel(filters.value, {
      attributionWindow: filters.value.attribution_window,
      displayCurrency: filters.value.display_currency,
      signal: controller.signal,
    });
    if (seq === requestSeq) {
      funnelData.value = res;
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

function handleStageClick(stage: FunnelStageItem): void {
  selectedStageKey.value = selectedStageKey.value === stage.key ? null : stage.key;
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

onMounted(() => {
  if (!requiresTenantSelection.value) {
    void loadFunnel();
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
        <h1 class="page-header-title">{{ t('analytics.funnel.title') }}</h1>
        <p class="page-header-subtitle">{{ t('analytics.funnel.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-tag v-if="funnelData?.period" color="geekblue" class="meta-tag tabular-nums">
          {{ funnelData.period.date_from }} ~ {{ funnelData.period.date_to }}
        </a-tag>
        <a-tag v-if="funnelData?.period" color="default" class="meta-tag tabular-nums">
          {{ t('dashboard.previousPeriodLabel') }}: {{ funnelData.period.previous_date_from }} ~
          {{ funnelData.period.previous_date_to }}
        </a-tag>
        <a-button
          size="small"
          :loading="loading"
          :disabled="requiresTenantSelection"
          @click="loadFunnel"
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
        :anchor-date="funnelData?.period?.date_to || '2026-12-06'"
        :loading="loading"
        @change="loadFunnel"
        @reset="loadFunnel"
      />

      <!-- Conversion Efficiency Summary Strip -->
      <div class="b2b-card summary-strip-card">
        <div class="strip-header">
          <h2 class="section-title">{{ t('analytics.funnel.summaryTitle') }}</h2>
        </div>

        <div v-if="loading && efficiencyCards.length === 0" class="efficiency-grid">
          <div v-for="idx in 7" :key="idx" class="efficiency-kpi-box">
            <a-skeleton active :paragraph="{ rows: 1 }" />
          </div>
        </div>

        <div v-else class="efficiency-grid">
          <div v-for="item in efficiencyCards" :key="item.key" class="efficiency-kpi-box">
            <span class="efficiency-label">{{ item.label }}</span>
            <MetricNumber
              :value="item.value"
              :type="item.type"
              :currency="activeCurrency"
              :decimals="item.decimals"
              strong
              class="efficiency-value"
            />
          </div>
        </div>
      </div>

      <!-- Funnel Chart -->
      <div class="b2b-card chart-panel-card">
        <div class="chart-panel-header">
          <div>
            <h2 class="section-title">{{ t('analytics.funnel.chartTitle') }}</h2>
            <p class="section-subtitle">{{ t('analytics.funnel.chartSubtitle') }}</p>
          </div>
        </div>

        <ConversionFunnelChart
          :stages="stagesList"
          :currency="activeCurrency"
          :loading="loading"
          height="360px"
          @stage-click="handleStageClick"
        />
      </div>

      <!-- Stage-by-Stage Breakdown Table -->
      <ProTable
        table-key="analytics-funnel-stages"
        :columns="columns"
        :data-source="stagesList"
        :loading="loading"
        row-key="key"
        :pagination="false"
        :exportable="false"
        :scroll-x="1280"
        :row-class-name="rowClassName"
        @refresh="loadFunnel"
      >
        <template #filters>
          <span class="table-section-title">{{ t('analytics.funnel.tableTitle') }}</span>
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'stage'">
            <button
              type="button"
              class="stage-name-btn"
              @click="handleStageClick(asStage(record))"
            >
              <span
                class="stage-dot"
                :style="{ backgroundColor: stageColor(asStage(record).key) }"
              />
              <span>{{ getStageLabel(asStage(record).key) }}</span>
            </button>
          </template>

          <template v-else-if="column.key === 'value'">
            <MetricNumber
              :value="asStage(record).value"
              :type="isCurrencyStage(asStage(record)) ? 'currency' : 'number'"
              :currency="asStage(record).currency || activeCurrency"
              :decimals="isCurrencyStage(asStage(record)) ? 2 : 0"
              :advertised-sales="
                asStage(record).key === 'sales' ? asStage(record).advertised_sales : undefined
              "
              :other-sales="
                asStage(record).key === 'sales' ? asStage(record).other_sales : undefined
              "
              strong
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'previous_value'">
            <MetricNumber
              :value="asStage(record).previous_value"
              :type="isCurrencyStage(asStage(record)) ? 'currency' : 'number'"
              :currency="asStage(record).currency || activeCurrency"
              :decimals="isCurrencyStage(asStage(record)) ? 2 : 0"
              muted-zero
            />
          </template>

          <template v-else-if="column.key === 'change_pct'">
            <div class="right-align-wrap">
              <a-tooltip
                :title="`${t('dashboard.previousPeriodLabel')}: ${formatStageRaw(asStage(record).previous_value, asStage(record))}`"
              >
                <span class="delta-badge tabular-nums" :class="deltaToneClass(asStage(record))">
                  <ArrowUpOutlined v-if="asStage(record).direction === 'up'" />
                  <ArrowDownOutlined v-else-if="asStage(record).direction === 'down'" />
                  <MinusOutlined v-else />
                  <span>{{ formatChangePctText(asStage(record)) }}</span>
                </span>
              </a-tooltip>
            </div>
          </template>

          <template v-else-if="column.key === 'step_conversion_rate'">
            <MetricNumber
              v-if="
                asStage(record).step_conversion_rate !== null &&
                asStage(record).step_conversion_rate !== undefined
              "
              :value="asStage(record).step_conversion_rate"
              type="percent"
              :decimals="2"
              strong
            />
            <span v-else class="muted-dash tabular-nums">--</span>
          </template>

          <template v-else-if="column.key === 'cumulative_conversion_rate'">
            <MetricNumber
              v-if="
                asStage(record).cumulative_conversion_rate !== null &&
                asStage(record).cumulative_conversion_rate !== undefined
              "
              :value="asStage(record).cumulative_conversion_rate"
              type="percent"
              :decimals="asStage(record).key === 'orders' ? 4 : 2"
            />
            <span v-else class="muted-dash tabular-nums">--</span>
          </template>

          <template v-else-if="column.key === 'sales_breakdown'">
            <div v-if="asStage(record).key === 'sales'" class="breakdown-cell tabular-nums">
              <div class="mini-split-bar">
                <div
                  class="mini-seg is-direct"
                  :style="{ width: `${clampPct(asStage(record).advertised_sales_share)}%` }"
                />
                <div
                  class="mini-seg is-halo"
                  :style="{ width: `${clampPct(asStage(record).other_sales_share)}%` }"
                />
              </div>
              <div class="breakdown-line">
                <span>
                  {{
                    t('dashboard.salesBreakdown.directTag', {
                      pct: formatPercent(asStage(record).advertised_sales_share, 1),
                    })
                  }}:
                </span>
                <MetricNumber
                  :value="asStage(record).advertised_sales"
                  type="currency"
                  :currency="asStage(record).currency || activeCurrency"
                  inline
                />
                <span>·</span>
                <span>
                  {{
                    t('dashboard.salesBreakdown.haloTag', {
                      pct: formatPercent(asStage(record).other_sales_share, 1),
                    })
                  }}:
                </span>
                <MetricNumber
                  :value="asStage(record).other_sales"
                  type="currency"
                  :currency="asStage(record).currency || activeCurrency"
                  inline
                />
              </div>
              <div v-if="asStage(record).aov !== undefined" class="breakdown-subline">
                <span>{{ t('analytics.funnel.conversions.aov') }}:</span>
                <MetricNumber
                  :value="asStage(record).aov"
                  type="currency"
                  :currency="asStage(record).currency || activeCurrency"
                  inline
                />
              </div>
            </div>

            <div v-else-if="asStage(record).key === 'units'" class="breakdown-subline tabular-nums">
              <span>{{ t('analytics.funnel.conversions.units_per_order') }}:</span>
              <MetricNumber
                :value="asStage(record).units_per_order"
                type="decimal"
                :decimals="2"
                inline
              />
            </div>

            <span v-else class="muted-dash tabular-nums">--</span>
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

.summary-strip-card {
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.strip-header {
  display: flex;
  align-items: center;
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

.efficiency-grid {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  gap: 10px;
}

@media (max-width: 1280px) {
  .efficiency-grid {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}

@media (max-width: 720px) {
  .efficiency-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.efficiency-kpi-box {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
}

.efficiency-label {
  width: 100%;
  text-align: left;
  font-size: 11px;
  color: var(--text-muted);
}

.efficiency-value {
  font-size: 17px;
  font-weight: 700;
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

.table-section-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.stage-name-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 0;
  border: none;
  background: transparent;
  font-weight: 600;
  color: var(--text-primary);
  cursor: pointer;
}

.stage-name-btn:hover {
  color: var(--accent-primary);
}

.stage-dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  flex-shrink: 0;
}

.right-align-wrap {
  display: flex;
  justify-content: flex-end;
  width: 100%;
}

.delta-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 7px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
}

.delta-badge.delta-good {
  color: var(--status-success);
  background-color: var(--status-success-soft);
}

.delta-badge.delta-bad {
  color: var(--status-danger);
  background-color: var(--status-danger-soft);
}

.delta-badge.delta-neutral {
  color: var(--text-secondary);
  background-color: var(--bg-surface-subtle);
  border: 1px solid var(--border-subtle);
}

.muted-dash {
  display: inline-block;
  width: 100%;
  text-align: right;
  color: var(--text-muted);
}

.breakdown-cell {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
}

.mini-split-bar {
  display: flex;
  width: 140px;
  height: 5px;
  border-radius: 999px;
  overflow: hidden;
  background-color: var(--bg-surface-subtle);
}

.mini-seg {
  height: 100%;
}

.mini-seg.is-direct {
  background-color: var(--accent-primary);
}

.mini-seg.is-halo {
  background-color: var(--status-success);
}

.breakdown-line {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  font-size: 11px;
  color: var(--text-secondary);
}

.breakdown-subline {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  font-size: 11px;
  color: var(--text-muted);
}

:deep(.selected-stage-row > td) {
  background-color: var(--accent-primary-soft) !important;
}
</style>
