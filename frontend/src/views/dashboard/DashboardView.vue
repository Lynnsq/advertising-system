<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import {
  ArrowDownOutlined,
  ArrowUpOutlined,
  BankOutlined,
  InfoCircleOutlined,
  MinusOutlined,
  PushpinOutlined,
  ReloadOutlined,
  ShopOutlined,
  UserOutlined,
} from '@ant-design/icons-vue';
import { fetchDashboardKpi, fetchDashboardTrends } from '@/api/analytics';
import { extractApiError } from '@/api/http';
import AnalyticsFilterBar from '@/components/Analytics/AnalyticsFilterBar.vue';
import MultiMetricTrendChart from '@/components/Charts/MultiMetricTrendChart.vue';
import { getChartThemeTokens } from '@/components/Charts/echartsTheme';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { DisplayCurrency } from '@/types/phase2';
import {
  ANNOTATION_EVENT_TYPES,
  type AnalyticsFilterParams,
  type AnnotationEventType,
  type DashboardKpiCardItem,
  type DashboardKpiResponse,
  type DashboardTrendsResponse,
  type TrendAnnotationItem,
  type TrendGranularity,
  type TrendMetricKey,
} from '@/types/phase3';
import { formatDateTime } from '@/utils/dayjs';
import { formatCurrency, formatDecimal, formatPercent, parseDecimalToScaledInt } from '@/utils/decimal';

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

const compare = ref<boolean>(false);
const granularity = ref<TrendGranularity>('day');
const primaryMetric = ref<TrendMetricKey>('spend');
const secondaryMetric = ref<TrendMetricKey | 'none'>('sales');
const selectedEventTypes = ref<AnnotationEventType[]>([...ANNOTATION_EVENT_TYPES]);
const activeAnnotationId = ref<number | null>(null);
const selectedBucketKey = ref<string | null>(null);

const loadingKpi = ref<boolean>(false);
const loadingTrends = ref<boolean>(false);
const kpiData = ref<DashboardKpiResponse | null>(null);
const trendsData = ref<DashboardTrendsResponse | null>(null);

const annotationItemRefs = reactive<Record<number, HTMLElement | null>>({});

let kpiAbortController: AbortController | null = null;
let trendsAbortController: AbortController | null = null;
let kpiRequestSeq = 0;
let trendsRequestSeq = 0;

const themeTokens = computed(() => getChartThemeTokens(appStore.isDark));

const activeCurrency = computed<string>(
  () => kpiData.value?.currency || trendsData.value?.currency || filters.value.display_currency || defaultCurrency.value,
);

const activeAttributionWindow = computed<string>(
  () => kpiData.value?.attribution_window || filters.value.attribution_window || '14d',
);

const activePeriod = computed(() => kpiData.value?.period ?? trendsData.value?.period ?? null);

const kpiCards = computed<DashboardKpiCardItem[]>(() => kpiData.value?.kpis ?? []);

const activeEventTypeSet = computed(() => new Set<string>(selectedEventTypes.value));

const timelineAnnotations = computed<TrendAnnotationItem[]>(() => {
  const list = trendsData.value?.annotations ?? [];
  return list
    .filter((ann) => activeEventTypeSet.value.has(ann.event_type))
    .filter((ann) => !selectedBucketKey.value || ann.bucket_key === selectedBucketKey.value)
    .slice()
    .reverse();
});

function isAbortedError(err: unknown): boolean {
  if (err && typeof err === 'object') {
    const rec = err as { name?: string; message?: string };
    return rec.name === 'AbortError' || rec.name === 'CanceledError' || rec.message === 'canceled';
  }
  return false;
}

async function loadKpi(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  kpiAbortController?.abort();
  const controller = new AbortController();
  kpiAbortController = controller;
  const seq = ++kpiRequestSeq;
  loadingKpi.value = true;

  try {
    const res = await fetchDashboardKpi(filters.value, {
      attributionWindow: filters.value.attribution_window,
      displayCurrency: filters.value.display_currency,
      signal: controller.signal,
    });
    if (seq === kpiRequestSeq) {
      kpiData.value = res;
    }
  } catch (err: unknown) {
    if (!isAbortedError(err) && seq === kpiRequestSeq) {
      message.error(extractApiError(err).message || t('common.requestFailed'));
    }
  } finally {
    if (seq === kpiRequestSeq) {
      loadingKpi.value = false;
    }
  }
}

async function loadTrends(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  trendsAbortController?.abort();
  const controller = new AbortController();
  trendsAbortController = controller;
  const seq = ++trendsRequestSeq;
  loadingTrends.value = true;

  try {
    const res = await fetchDashboardTrends(
      {
        ...filters.value,
        granularity: granularity.value,
        compare: compare.value,
      },
      {
        attributionWindow: filters.value.attribution_window,
        displayCurrency: filters.value.display_currency,
        signal: controller.signal,
      },
    );
    if (seq === trendsRequestSeq) {
      trendsData.value = res;
      if (
        activeAnnotationId.value !== null &&
        !res.annotations.some((ann) => ann.id === activeAnnotationId.value)
      ) {
        activeAnnotationId.value = null;
      }
      if (
        selectedBucketKey.value !== null &&
        !res.series.some((pt) => pt.bucket_key === selectedBucketKey.value)
      ) {
        selectedBucketKey.value = null;
      }
    }
  } catch (err: unknown) {
    if (!isAbortedError(err) && seq === trendsRequestSeq) {
      message.error(extractApiError(err).message || t('common.requestFailed'));
    }
  } finally {
    if (seq === trendsRequestSeq) {
      loadingTrends.value = false;
    }
  }
}

function reloadAll(): void {
  void Promise.all([loadKpi(), loadTrends()]);
}

function handleFiltersChange(): void {
  selectedBucketKey.value = null;
  activeAnnotationId.value = null;
  reloadAll();
}

function handleFiltersReset(): void {
  compare.value = false;
  selectedBucketKey.value = null;
  activeAnnotationId.value = null;
  selectedEventTypes.value = [...ANNOTATION_EVENT_TYPES];
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

function resolveMetricType(format?: string): 'currency' | 'percent' | 'decimal' | 'number' {
  switch (format) {
    case 'currency':
    case 'currency4':
      return 'currency';
    case 'percent':
      return 'percent';
    case 'ratio':
    case 'decimal':
      return 'decimal';
    default:
      return 'number';
  }
}

function resolveMetricDecimals(card: DashboardKpiCardItem): number {
  if (card.format === 'currency4' || card.key === 'cpc') {
    return 4;
  }
  if (card.format === 'currency' || card.format === 'percent' || card.format === 'ratio') {
    return 2;
  }
  return 0;
}

function formatRawCardValue(
  value: string | number | null | undefined,
  card: DashboardKpiCardItem,
): string {
  if (value === null || value === undefined || value === '') {
    return '--';
  }
  const currency = card.currency || activeCurrency.value;
  switch (card.format) {
    case 'currency4':
      return formatCurrency(value, currency, 4);
    case 'currency':
      return formatCurrency(value, currency, 2);
    case 'percent':
      return formatPercent(value, 2);
    case 'ratio':
    case 'decimal':
      return `${formatDecimal(value, 2, true)}x`;
    default:
      return formatDecimal(value, 0, true);
  }
}

interface SimpleChangeInfo {
  current?: string | number | null;
  previous?: string | number | null;
  delta?: string | number | null;
  change_pct?: string | null;
  direction?: 'up' | 'down' | 'flat';
}

const consolidatedCpmChange = computed<SimpleChangeInfo | null>(() => {
  const rec = kpiData.value?.changes?.cpm as SimpleChangeInfo | undefined;
  return rec ?? null;
});

const consolidatedCpmToneClass = computed<string>(() => {
  const ch = consolidatedCpmChange.value;
  if (!ch || ch.change_pct === null || ch.change_pct === undefined || ch.direction === 'flat') {
    return 'delta-neutral';
  }
  return ch.direction === 'down' ? 'delta-good' : 'delta-bad';
});

const consolidatedCpmChangeText = computed<string>(() => {
  const ch = consolidatedCpmChange.value;
  if (!ch || ch.change_pct === null || ch.change_pct === undefined) {
    return t('dashboard.delta.noPrevious');
  }
  if (ch.direction === 'flat') {
    return t('dashboard.delta.flat');
  }
  const scaled = parseDecimalToScaledInt(ch.change_pct, 2);
  if (scaled === null) {
    return t('dashboard.delta.noPrevious');
  }
  const prefix = scaled > 0n ? '+' : '';
  return `${prefix}${formatPercent(ch.change_pct, 2)}`;
});

function deltaToneClass(card: DashboardKpiCardItem): string {
  if (card.change_pct === null || card.change_pct === undefined) {
    return 'delta-neutral';
  }
  if (card.direction === 'flat') {
    return 'delta-neutral';
  }
  const isUp = card.direction === 'up';
  const higherIsBetter = card.higher_is_better !== false;
  const isGood = higherIsBetter ? isUp : !isUp;
  return isGood ? 'delta-good' : 'delta-bad';
}

function formatChangePctText(card: DashboardKpiCardItem): string {
  if (card.change_pct === null || card.change_pct === undefined) {
    return t('dashboard.delta.noPrevious');
  }
  if (card.direction === 'flat') {
    return t('dashboard.delta.flat');
  }
  const scaled = parseDecimalToScaledInt(card.change_pct, 2);
  if (scaled === null) {
    return t('dashboard.delta.noPrevious');
  }
  const prefix = scaled > 0n ? '+' : '';
  return `${prefix}${formatPercent(card.change_pct, 2)}`;
}

function clampPct(val: string | number | null | undefined): number {
  const num = Number(val ?? 0);
  if (!Number.isFinite(num) || num <= 0) {
    return 0;
  }
  return Math.min(100, Math.max(0, num));
}

function adShareOfStorePct(card: DashboardKpiCardItem): string | null {
  const storeScaled = parseDecimalToScaledInt(card.store_total_sales, 2);
  const adScaled = parseDecimalToScaledInt(kpiData.value?.current?.sales, 2);
  if (storeScaled === null || storeScaled <= 0n || adScaled === null) {
    return null;
  }
  const pct = (Number(adScaled) / Number(storeScaled)) * 100;
  return Number.isFinite(pct) ? formatPercent(pct.toFixed(2), 2) : null;
}

function getEventTypeLabel(eventType: string): string {
  const key = `dashboard.annotationTypes.${eventType}`;
  return te(key) ? t(key) : eventType;
}

function getEntityTypeLabel(entityType: string): string {
  const key = `dashboard.trends.entityTypes.${entityType}`;
  return te(key) ? t(key) : entityType;
}

function toggleCheckboxEventType(evType: AnnotationEventType, checked: boolean): void {
  const next = new Set(selectedEventTypes.value);
  if (checked) {
    next.add(evType);
  } else {
    next.delete(evType);
  }
  selectedEventTypes.value = ANNOTATION_EVENT_TYPES.filter((item) => next.has(item));
}

function handleCheckboxEventChange(
  evType: AnnotationEventType,
  event: { target?: { checked?: boolean } },
): void {
  toggleCheckboxEventType(evType, Boolean(event.target?.checked));
}

function selectAllEvents(): void {
  selectedEventTypes.value = [...ANNOTATION_EVENT_TYPES];
}

function clearAllEvents(): void {
  selectedEventTypes.value = [];
}

function formatDetailScalar(val: unknown): string {
  if (val === null || val === undefined || val === '') {
    return '--';
  }
  if (typeof val === 'object') {
    return Object.entries(val as Record<string, unknown>)
      .map(([k, v]) => `${k}: ${String(v ?? '--')}`)
      .join(', ');
  }
  return String(val);
}

function formatDetailEntries(detail: Record<string, unknown> | null): string[] {
  if (!detail || typeof detail !== 'object') {
    return [];
  }
  const tags: string[] = [];
  if ('before' in detail && 'after' in detail) {
    const beforeVal = detail.before;
    const afterVal = detail.after;
    if (
      typeof beforeVal === 'object' &&
      beforeVal !== null &&
      typeof afterVal === 'object' &&
      afterVal !== null &&
      !Array.isArray(beforeVal) &&
      !Array.isArray(afterVal)
    ) {
      const bRec = beforeVal as Record<string, unknown>;
      const aRec = afterVal as Record<string, unknown>;
      const fieldKeys = Array.from(new Set([...Object.keys(bRec), ...Object.keys(aRec)]));
      for (const field of fieldKeys) {
        const labelKey = `reconciliation.fieldsMap.${field}`;
        const label = te(labelKey) ? t(labelKey) : field;
        tags.push(`${label}: ${String(bRec[field] ?? '--')} -> ${String(aRec[field] ?? '--')}`);
      }
    } else {
      tags.push(`${formatDetailScalar(beforeVal)} -> ${formatDetailScalar(afterVal)}`);
    }
  }
  for (const [k, v] of Object.entries(detail)) {
    if (k === 'before' || k === 'after') {
      continue;
    }
    tags.push(`${k}: ${formatDetailScalar(v)}`);
  }
  return tags;
}

function handleAnnotationClick(ann: TrendAnnotationItem): void {
  activeAnnotationId.value = ann.id;
  void nextTick(() => {
    const el = annotationItemRefs[ann.id];
    if (el) {
      el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
  });
}

function handleBucketClick(bucketKey: string): void {
  selectedBucketKey.value = selectedBucketKey.value === bucketKey ? null : bucketKey;
}

function selectTimelineAnnotation(ann: TrendAnnotationItem): void {
  activeAnnotationId.value = activeAnnotationId.value === ann.id ? null : ann.id;
}

function setAnnotationRef(id: number, el: unknown): void {
  if (el instanceof HTMLElement) {
    annotationItemRefs[id] = el;
  } else {
    delete annotationItemRefs[id];
  }
}

watch(compare, () => {
  void loadTrends();
});

watch(granularity, () => {
  selectedBucketKey.value = null;
  void loadTrends();
});

onMounted(() => {
  if (!requiresTenantSelection.value) {
    reloadAll();
  }
});

onBeforeUnmount(() => {
  kpiAbortController?.abort();
  trendsAbortController?.abort();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('dashboard.title') }}</h1>
        <p class="page-header-subtitle">{{ t('dashboard.subtitle') }}</p>
      </div>

      <div class="header-meta-actions">
        <a-tag v-if="kpiData?.scope_summary" color="blue" class="meta-tag tabular-nums">
          {{ t('dashboard.scopeSummary') }}:
          {{ t('dashboard.accountsCount', { count: kpiData.scope_summary.accounts_count }) }} ·
          {{ t('dashboard.storesCount', { count: kpiData.scope_summary.stores_count }) }}
        </a-tag>

        <a-tag v-if="activePeriod" color="geekblue" class="meta-tag tabular-nums">
          {{ t('dashboard.periodLabel') }}: {{ activePeriod.date_from }} ~ {{ activePeriod.date_to }}
        </a-tag>

        <a-tag v-if="activePeriod && compare" color="default" class="meta-tag tabular-nums">
          {{ t('dashboard.previousPeriodLabel') }}: {{ activePeriod.previous_date_from }} ~
          {{ activePeriod.previous_date_to }}
        </a-tag>

        <a-tag color="purple" class="meta-tag mono-text">
          {{ t('dashboard.attributionBadge', { window: activeAttributionWindow.toUpperCase() }) }}
        </a-tag>

        <a-tag color="cyan" class="meta-tag mono-text">
          {{ t('dashboard.currencyBadge', { currency: activeCurrency }) }}
        </a-tag>

        <a-button
          size="small"
          :loading="loadingKpi || loadingTrends"
          :disabled="requiresTenantSelection"
          @click="reloadAll"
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
        v-model:compare="compare"
        :show-compare="true"
        :show-campaign-filters="true"
        :anchor-date="activePeriod?.date_to || '2026-12-06'"
        :loading="loadingKpi || loadingTrends"
        @change="handleFiltersChange"
        @reset="handleFiltersReset"
      />

      <!-- 8 Core KPI Cards -->
      <div class="kpi-grid">
        <template v-if="loadingKpi && kpiCards.length === 0">
          <div v-for="idx in 8" :key="idx" class="b2b-card kpi-card">
            <a-skeleton active :paragraph="{ rows: 2 }" />
          </div>
        </template>

        <div
          v-for="card in kpiCards"
          :key="card.key"
          class="b2b-card kpi-card"
          :class="{
            'is-sales-card': card.key === 'sales',
            'is-tacos-card': card.key === 'tacos',
            'is-loading': loadingKpi,
          }"
        >
          <div class="kpi-card-top">
            <span class="kpi-title-wrap">
              <span class="kpi-title">{{ t(`dashboard.kpis.${card.key}.title`) }}</span>
              <a-tooltip :title="t(`dashboard.kpis.${card.key}.hint`)">
                <InfoCircleOutlined class="kpi-hint-icon" />
              </a-tooltip>
            </span>

            <a-tooltip
              :title="`${t('dashboard.previousPeriodLabel')}: ${formatRawCardValue(card.previous_value, card)}`"
            >
              <span class="delta-badge tabular-nums" :class="deltaToneClass(card)">
                <ArrowUpOutlined v-if="card.direction === 'up'" />
                <ArrowDownOutlined v-else-if="card.direction === 'down'" />
                <MinusOutlined v-else />
                <span>{{ formatChangePctText(card) }}</span>
              </span>
            </a-tooltip>
          </div>

          <div class="kpi-primary-value">
            <MetricNumber
              :value="card.value"
              :type="resolveMetricType(card.format)"
              :currency="card.currency || activeCurrency"
              :decimals="resolveMetricDecimals(card)"
              :suffix="card.format === 'ratio' ? 'x' : ''"
              :advertised-sales="card.key === 'sales' ? card.breakdown?.advertised_sales : undefined"
              :other-sales="card.key === 'sales' ? card.breakdown?.other_sales : undefined"
              strong
              class="kpi-metric-number"
            />
          </div>

          <!-- Sales Direct vs Halo Split -->
          <div v-if="card.key === 'sales' && card.breakdown" class="kpi-sub-panel">
            <div class="sales-split-bar" :aria-label="t('dashboard.salesBreakdown.title')">
              <div
                class="split-seg is-direct"
                :style="{ width: `${clampPct(card.breakdown.advertised_share)}%` }"
              />
              <div
                class="split-seg is-halo"
                :style="{ width: `${clampPct(card.breakdown.other_share)}%` }"
              />
            </div>

            <div class="sub-kv-row">
              <span class="sub-label-with-dot">
                <span class="dot is-direct" />
                <span>{{ t('dashboard.salesBreakdown.advertisedSales') }}</span>
              </span>
              <span class="sub-val-group tabular-nums">
                <span class="share-pill">
                  {{
                    t('dashboard.salesBreakdown.directTag', {
                      pct: formatPercent(card.breakdown.advertised_share, 1),
                    })
                  }}
                </span>
                <MetricNumber
                  :value="card.breakdown.advertised_sales"
                  type="currency"
                  :currency="card.currency || activeCurrency"
                  :decimals="2"
                  inline
                />
              </span>
            </div>

            <div class="sub-kv-row">
              <span class="sub-label-with-dot">
                <span class="dot is-halo" />
                <span>{{ t('dashboard.salesBreakdown.otherSales') }}</span>
              </span>
              <span class="sub-val-group tabular-nums">
                <span class="share-pill">
                  {{
                    t('dashboard.salesBreakdown.haloTag', {
                      pct: formatPercent(card.breakdown.other_share, 1),
                    })
                  }}
                </span>
                <MetricNumber
                  :value="card.breakdown.other_sales"
                  type="currency"
                  :currency="card.currency || activeCurrency"
                  :decimals="2"
                  inline
                />
              </span>
            </div>
          </div>

          <!-- TACoS Store Total & Organic Subtext -->
          <div v-else-if="card.key === 'tacos'" class="kpi-sub-panel">
            <template
              v-if="
                card.store_total_sales !== undefined &&
                card.store_total_sales !== null &&
                Number(card.store_total_sales) > 0
              "
            >
              <div class="sub-kv-row">
                <span class="sub-label">{{ t('dashboard.tacosBreakdown.storeTotalSales') }}</span>
                <MetricNumber
                  :value="card.store_total_sales"
                  type="currency"
                  :currency="card.currency || activeCurrency"
                  :decimals="2"
                  inline
                />
              </div>
              <div class="sub-kv-row">
                <span class="sub-label">{{ t('dashboard.tacosBreakdown.organicSales') }}</span>
                <span class="sub-val-group tabular-nums">
                  <span v-if="adShareOfStorePct(card)" class="share-pill">
                    {{ t('dashboard.tacosBreakdown.adShareOfStore') }}: {{ adShareOfStorePct(card) }}
                  </span>
                  <MetricNumber
                    :value="card.organic_sales"
                    type="currency"
                    :currency="card.currency || activeCurrency"
                    :decimals="2"
                    inline
                  />
                </span>
              </div>
            </template>
            <div v-else class="sub-muted-row">
              {{ t('dashboard.tacosBreakdown.noStoreSales') }}
            </div>
          </div>

          <!-- Standard Prev Period Footer -->
          <div v-else class="kpi-sub-panel">
            <div class="sub-kv-row">
              <span class="sub-label">{{ t('dashboard.delta.vsPrevious') }}</span>
              <span class="sub-val-group tabular-nums">
                {{ formatRawCardValue(card.previous_value, card) }}
              </span>
            </div>
          </div>
        </div>
      </div>

      <!-- Consolidated BCMath CPM & Delivery Strip -->
      <div v-if="kpiData?.current" class="b2b-card consolidated-metrics-strip">
        <div class="consolidated-cpm-pill">
          <div class="cpm-label-group">
            <span class="cpm-title">{{ t('analytics.metrics.cpm') }}</span>
            <a-tooltip
              v-if="kpiData.previous?.cpm !== undefined"
              :title="`${t('dashboard.previousPeriodLabel')}: ${formatCurrency(kpiData.previous.cpm, activeCurrency, 4)}`"
            >
              <span class="delta-badge tabular-nums" :class="consolidatedCpmToneClass">
                <ArrowUpOutlined v-if="consolidatedCpmChange?.direction === 'up'" />
                <ArrowDownOutlined v-else-if="consolidatedCpmChange?.direction === 'down'" />
                <MinusOutlined v-else />
                <span>{{ consolidatedCpmChangeText }}</span>
              </span>
            </a-tooltip>
          </div>
          <MetricNumber
            :value="kpiData.current.cpm"
            type="currency"
            :currency="activeCurrency"
            :decimals="4"
            inline
            strong
            class="cpm-value-num"
          />
        </div>

        <div class="consolidated-delivery-pills tabular-nums">
          <div class="delivery-pill-item">
            <span class="delivery-pill-label">{{ t('analytics.metrics.impressions') }}</span>
            <MetricNumber :value="kpiData.current.impressions" type="number" inline strong />
          </div>
          <div class="delivery-pill-item">
            <span class="delivery-pill-label">{{ t('analytics.metrics.clicks') }}</span>
            <MetricNumber :value="kpiData.current.clicks" type="number" inline strong />
          </div>
          <div class="delivery-pill-item">
            <span class="delivery-pill-label">{{ t('analytics.metrics.orders') }}</span>
            <MetricNumber :value="kpiData.current.orders" type="number" inline strong />
          </div>
          <div class="delivery-pill-item">
            <span class="delivery-pill-label">{{ t('analytics.metrics.units') }}</span>
            <MetricNumber :value="kpiData.current.units" type="number" inline strong />
          </div>
        </div>
      </div>

      <!-- Trend Chart + Event Annotations Timeline -->
      <div class="trends-layout">
        <div class="b2b-card trend-panel-card">
          <div class="panel-header">
            <div>
              <h2 class="panel-title">{{ t('dashboard.trends.title') }}</h2>
              <p class="panel-subtitle">{{ t('dashboard.trends.subtitle') }}</p>
            </div>
          </div>

          <MultiMetricTrendChart
            :series="trendsData?.series ?? []"
            :previous-series="trendsData?.previous_series ?? []"
            :annotations="trendsData?.annotations ?? []"
            :currency="activeCurrency"
            v-model:granularity="granularity"
            v-model:compare="compare"
            v-model:primary-metric="primaryMetric"
            v-model:secondary-metric="secondaryMetric"
            v-model:selected-event-types="selectedEventTypes"
            :active-annotation-id="activeAnnotationId"
            :loading="loadingTrends"
            height="390px"
            @annotation-click="handleAnnotationClick"
            @bucket-click="handleBucketClick"
          />
        </div>

        <div class="b2b-card timeline-panel-card">
          <div class="panel-header">
            <div>
              <div class="timeline-title-row">
                <h2 class="panel-title">
                  <PushpinOutlined class="title-pin-icon" />
                  {{ t('dashboard.trends.annotationsTitle') }}
                </h2>
                <a-tag color="blue" class="tabular-nums meta-tag">
                  {{ t('dashboard.trends.annotationCount', { count: timelineAnnotations.length }) }}
                </a-tag>
              </div>
              <p class="panel-subtitle">{{ t('dashboard.trends.annotationsSubtitle') }}</p>
            </div>
          </div>

          <div class="event-checkbox-box">
            <div class="event-checkbox-header">
              <span class="event-filter-title">{{ t('dashboard.trends.eventFilterLabel') }}</span>
              <div class="event-bulk-actions">
                <a-button type="link" size="small" class="compact-link-btn" @click="selectAllEvents">
                  {{ t('dashboard.trends.allEvents') }}
                </a-button>
                <a-button type="link" size="small" class="compact-link-btn" @click="clearAllEvents">
                  {{ t('dashboard.trends.clearEvents') }}
                </a-button>
              </div>
            </div>

            <div class="event-checkbox-grid">
              <a-checkbox
                v-for="evType in ANNOTATION_EVENT_TYPES"
                :key="evType"
                :checked="activeEventTypeSet.has(evType)"
                class="event-checkbox-item"
                @change="handleCheckboxEventChange(evType, $event)"
              >
                <span class="checkbox-label-inner">
                  <span
                    class="event-dot"
                    :style="{ backgroundColor: themeTokens.annotationColors[evType] ?? themeTokens.warningColor }"
                  />
                  <span>{{ getEventTypeLabel(evType) }}</span>
                </span>
              </a-checkbox>
            </div>
          </div>

          <div v-if="selectedBucketKey" class="bucket-filter-chip">
            <a-tag closable color="processing" class="tabular-nums" @close="selectedBucketKey = null">
              {{ t('dashboard.trends.bucket') }}: {{ selectedBucketKey }}
            </a-tag>
          </div>

          <div class="timeline-scroll-body">
            <a-spin :spinning="loadingTrends">
              <a-empty
                v-if="timelineAnnotations.length === 0"
                :description="t('dashboard.trends.annotationsEmpty')"
                :image-style="{ height: '48px' }"
              />

              <div v-else class="timeline-list">
                <div
                  v-for="ann in timelineAnnotations"
                  :key="ann.id"
                  :ref="(el) => setAnnotationRef(ann.id, el)"
                  class="timeline-item"
                  :class="{ 'is-active': activeAnnotationId === ann.id }"
                  @click="selectTimelineAnnotation(ann)"
                >
                  <div class="timeline-item-top">
                    <span
                      class="event-type-badge"
                      :style="{
                        borderColor: themeTokens.annotationColors[ann.event_type] ?? themeTokens.warningColor,
                      }"
                    >
                      <span
                        class="event-dot"
                        :style="{
                          backgroundColor: themeTokens.annotationColors[ann.event_type] ?? themeTokens.warningColor,
                        }"
                      />
                      <span>{{ getEventTypeLabel(ann.event_type) }}</span>
                    </span>

                    <span class="timeline-time tabular-nums">
                      {{ formatDateTime(ann.event_at, appStore.timezone, 'YYYY-MM-DD HH:mm') }}
                    </span>
                  </div>

                  <div class="timeline-item-title">{{ ann.title }}</div>

                  <div class="timeline-meta-row">
                    <span class="timeline-meta-chip">
                      <UserOutlined />
                      <span>{{ t('dashboard.trends.actor') }}: {{ ann.actor_name }}</span>
                    </span>
                    <span v-if="ann.account_name" class="timeline-meta-chip">
                      <ShopOutlined />
                      <span>{{ ann.account_name }}</span>
                    </span>
                    <span class="timeline-meta-chip tabular-nums">
                      {{ getEntityTypeLabel(ann.entity_type) }}
                      <template v-if="ann.entity_id !== null">#{{ ann.entity_id }}</template>
                    </span>
                    <span class="timeline-meta-chip tabular-nums">
                      {{ t('dashboard.trends.bucket') }}: {{ ann.bucket_key }}
                    </span>
                  </div>

                  <div
                    v-if="formatDetailEntries(ann.detail).length > 0"
                    class="timeline-diff-tags"
                  >
                    <a-tag
                      v-for="(tagText, idx) in formatDetailEntries(ann.detail)"
                      :key="idx"
                      class="diff-tag mono-text tabular-nums"
                    >
                      {{ tagText }}
                    </a-tag>
                  </div>
                </div>
              </div>
            </a-spin>
          </div>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.header-meta-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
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

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
}

@media (max-width: 1280px) {
  .kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 680px) {
  .kpi-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

.kpi-card {
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 10px;
  min-height: 132px;
  transition: opacity 0.2s ease, border-color 0.2s ease;
}

.kpi-card.is-loading {
  opacity: 0.72;
}

.kpi-card.is-sales-card {
  border-top: 2px solid var(--accent-primary);
}

.kpi-card.is-tacos-card {
  border-top: 2px solid var(--status-warning);
}

.kpi-card-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
}

.kpi-title-wrap {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  min-width: 0;
}

.kpi-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-secondary);
}

.kpi-hint-icon {
  font-size: 12px;
  color: var(--text-muted);
  cursor: help;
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

.kpi-primary-value {
  display: flex;
  justify-content: flex-end;
  align-items: baseline;
}

.kpi-metric-number {
  font-size: 22px;
  font-weight: 700;
  letter-spacing: -0.02em;
  line-height: 1.25;
}

.kpi-sub-panel {
  padding-top: 8px;
  border-top: 1px solid var(--border-subtle);
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.sales-split-bar {
  display: flex;
  width: 100%;
  height: 6px;
  border-radius: 999px;
  overflow: hidden;
  background-color: var(--bg-surface-subtle);
  margin-bottom: 2px;
}

.split-seg {
  height: 100%;
  transition: width 0.25s ease;
}

.split-seg.is-direct {
  background-color: var(--accent-primary);
}

.split-seg.is-halo {
  background-color: var(--status-success);
}

.sub-kv-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 11px;
  color: var(--text-secondary);
}

.sub-label {
  color: var(--text-muted);
}

.sub-label-with-dot {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  color: var(--text-secondary);
  min-width: 0;
}

.dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  flex-shrink: 0;
}

.dot.is-direct {
  background-color: var(--accent-primary);
}

.dot.is-halo {
  background-color: var(--status-success);
}

.sub-val-group {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
  color: var(--text-primary);
  font-weight: 600;
}

.share-pill {
  padding: 0 5px;
  border-radius: 4px;
  font-size: 10px;
  font-weight: 500;
  color: var(--text-secondary);
  background-color: var(--bg-surface-subtle);
  border: 1px solid var(--border-subtle);
}

.sub-muted-row {
  font-size: 11px;
  color: var(--text-muted);
}

.consolidated-metrics-strip {
  padding: 10px 16px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  border-left: 3px solid var(--accent-primary);
}

.consolidated-cpm-pill {
  display: flex;
  align-items: center;
  gap: 14px;
  flex-wrap: wrap;
}

.cpm-label-group {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.cpm-title {
  font-size: 12px;
  font-weight: 700;
  color: var(--text-secondary);
}

.cpm-value-num {
  font-size: 17px;
  font-weight: 700;
}

.consolidated-delivery-pills {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 16px;
}

.delivery-pill-item {
  display: inline-flex;
  align-items: baseline;
  gap: 6px;
  font-size: 12px;
}

.delivery-pill-label {
  font-size: 11px;
  color: var(--text-muted);
}

.trends-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 400px;
  gap: 14px;
  align-items: stretch;
}

@media (max-width: 1320px) {
  .trends-layout {
    grid-template-columns: minmax(0, 1fr);
  }
}

.trend-panel-card,
.timeline-panel-card {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-width: 0;
}

.panel-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
}

.panel-title {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: var(--text-primary);
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.title-pin-icon {
  color: var(--accent-primary);
}

.panel-subtitle {
  margin: 2px 0 0;
  font-size: 12px;
  color: var(--text-muted);
}

.timeline-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.event-checkbox-box {
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.event-checkbox-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.event-filter-title {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
}

.event-bulk-actions {
  display: inline-flex;
  align-items: center;
  gap: 2px;
}

.compact-link-btn {
  padding: 0 4px;
  height: 20px;
  font-size: 11px;
}

.event-checkbox-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 4px 8px;
}

.event-checkbox-item {
  margin-inline-start: 0 !important;
  font-size: 11px;
}

.checkbox-label-inner {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 11px;
  color: var(--text-secondary);
}

.event-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  flex-shrink: 0;
}

.bucket-filter-chip {
  display: flex;
  align-items: center;
}

.timeline-scroll-body {
  flex: 1;
  min-height: 280px;
  max-height: 410px;
  overflow-y: auto;
  padding-right: 2px;
}

.timeline-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.timeline-item {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 6px;
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease;
}

.timeline-item:hover {
  border-color: var(--border-strong);
}

.timeline-item.is-active {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
}

.timeline-item-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.event-type-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 1px 7px;
  border-radius: 4px;
  border: 1px solid var(--border-strong);
  background-color: var(--bg-surface);
  font-size: 10px;
  font-weight: 700;
  color: var(--text-primary);
}

.timeline-time {
  font-size: 11px;
  color: var(--text-muted);
}

.timeline-item-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
  line-height: 1.4;
}

.timeline-meta-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  font-size: 11px;
  color: var(--text-secondary);
}

.timeline-meta-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.timeline-diff-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.diff-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
}
</style>
