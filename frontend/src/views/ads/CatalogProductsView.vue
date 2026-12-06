<script setup lang="ts">
import { computed, h, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { TableColumnsType } from 'ant-design-vue';
import type { Key, TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  CheckCircleOutlined,
  DashboardOutlined,
  ExperimentOutlined,
  PlayCircleOutlined,
  RadarChartOutlined,
  SafetyCertificateOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import {
  checkCatalogReadiness,
  fetchCatalogProducts,
  patrolBuyBoxGuard,
  updateCatalogGuard,
} from '@/api/catalog';
import { extractApiError } from '@/api/http';
import { fetchStores } from '@/api/settings';
import { createExportTask } from '@/api/tasks';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import ProTable from '@/components/ProTable/ProTable.vue';
import RetailReadinessBadge from '@/components/RetailReadinessBadge/RetailReadinessBadge.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { StoreItem } from '@/types/phase1';
import type {
  CatalogProductItem,
  CatalogProductQuery,
  CatalogReadinessResultItem,
  ExportFormat,
  ProTableColumn,
  ProTablePaginationConfig,
} from '@/types/phase2';
import type { BuyBoxPatrolProductOutcome, BuyBoxPatrolResult } from '@/types/phase4';
import { formatDateTime } from '@/utils/dayjs';
import { formatNumber } from '@/utils/decimal';

const { t, te } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const exporting = ref(false);
const checking = ref(false);
const patrollingDryRun = ref(false);
const patrollingLive = ref(false);
const simulating = ref(false);
const guardUpdatingIds = ref<Set<number>>(new Set());

const products = ref<CatalogProductItem[]>([]);
const stores = ref<StoreItem[]>([]);
const total = ref(0);
const selectedRowKeys = ref<Key[]>([]);

const readinessDrawerOpen = ref(false);
const readinessResults = ref<CatalogReadinessResultItem[]>([]);

const patrolDrawerOpen = ref(false);
const patrolResult = ref<BuyBoxPatrolResult | null>(null);

const simulateDrawerOpen = ref(false);
const simulateProduct = ref<CatalogProductItem | null>(null);
const simulateForm = reactive<{
  stock_status: string;
  has_buy_box: boolean;
  inventory_qty: number | null;
  auto_pause_on_stockout: boolean;
  run_guard_now: boolean;
}>({
  stock_status: 'in_stock',
  has_buy_box: true,
  inventory_qty: 120,
  auto_pause_on_stockout: true,
  run_guard_now: true,
});

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('catalog.products.manage'));
const isPatrolling = computed(() => patrollingDryRun.value || patrollingLive.value);

const filters = reactive<{
  keyword: string;
  store_id: number | undefined;
  marketplace: string | undefined;
  stock_status: string | undefined;
  has_buy_box: string | undefined;
  retail_ready: string | undefined;
  top_128_only: boolean;
  brand: string;
  page: number;
  per_page: number;
}>({
  keyword: '',
  store_id: undefined,
  marketplace: undefined,
  stock_status: undefined,
  has_buy_box: undefined,
  retail_ready: undefined,
  top_128_only: false,
  brand: '',
  page: 1,
  per_page: 20,
});

const storeOptions = computed(() =>
  stores.value.map((s) => ({
    value: s.id,
    label: `${s.code} · ${s.name}`,
  })),
);

const marketplaceOptions = [
  { value: 'US', label: 'US' },
  { value: 'CA', label: 'CA' },
  { value: 'MX', label: 'MX' },
];

const stockStatusOptions = computed(() => [
  { value: 'in_stock', label: t('catalog.stockStatuses.in_stock') },
  { value: 'low_stock', label: t('catalog.stockStatuses.low_stock') },
  { value: 'out_of_stock', label: t('catalog.stockStatuses.out_of_stock') },
]);

const buyBoxFilterOptions = computed(() => [
  { value: 'true', label: t('catalog.buyBoxOwned') },
  { value: 'false', label: t('catalog.buyBoxLost') },
]);

const readinessFilterOptions = computed(() => [
  { value: 'true', label: t('catalog.readiness.green') },
  { value: 'false', label: t('catalog.readiness.yellow') },
]);

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
}));

const selectedNumericIds = computed<number[]>(() =>
  selectedRowKeys.value.map((k) => Number(k)).filter((n) => Number.isFinite(n) && n > 0),
);

const columns = computed<Array<ProTableColumn<CatalogProductItem>>>(() => [
  {
    key: 'title',
    title: t('catalog.productTitle'),
    dataIndex: 'title',
    width: 260,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'store_name',
    title: t('ads.common.store'),
    width: 155,
  },
  {
    key: 'price',
    title: t('catalog.price'),
    dataIndex: 'price',
    width: 105,
    isNumeric: true,
  },
  {
    key: 'buy_box',
    title: t('catalog.hasBuyBox'),
    width: 165,
  },
  {
    key: 'stock',
    title: t('catalog.stockStatus'),
    width: 150,
  },
  {
    key: 'inventory_qty',
    title: t('catalog.inventoryQty'),
    dataIndex: 'inventory_qty',
    width: 105,
    isNumeric: true,
  },
  {
    key: 'organic_rank',
    title: t('catalog.organicRank'),
    dataIndex: 'organic_rank',
    width: 155,
  },
  {
    key: 'category_match',
    title: t('catalog.categoryMatch'),
    width: 110,
  },
  {
    key: 'quality',
    title: `${t('catalog.rating')} / ${t('catalog.reviewCount')} / ${t('catalog.listingScore')}`,
    width: 195,
    isNumeric: true,
  },
  {
    key: 'readiness',
    title: t('catalog.retailReady'),
    width: 175,
  },
  {
    key: 'auto_pause_on_stockout',
    title: t('catalog.autoPauseOnStockout'),
    width: 175,
  },
  {
    key: 'linked_ad_items',
    title: t('buyBoxGuard.linkedAdItems'),
    width: 195,
    isNumeric: true,
  },
  {
    key: 'last_checked_at',
    title: t('catalog.lastCheckedAt'),
    width: 165,
    defaultVisible: false,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 270,
    fixed: 'right',
    hideable: false,
  },
]);

const patrolOutcomeColumns = computed<TableColumnsType<BuyBoxPatrolProductOutcome>>(() => [
  {
    key: 'product',
    title: t('buyBoxGuard.columns.product'),
    width: 215,
  },
  {
    key: 'stockAndBuyBox',
    title: t('buyBoxGuard.columns.stockAndBuyBox'),
    width: 185,
  },
  {
    key: 'action',
    title: t('buyBoxGuard.columns.action'),
    width: 145,
  },
  {
    key: 'paused_count',
    title: t('buyBoxGuard.columns.pausedCount'),
    dataIndex: 'paused_count',
    width: 100,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    key: 'restored_count',
    title: t('buyBoxGuard.columns.restoredCount'),
    dataIndex: 'restored_count',
    width: 100,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    key: 'skipped_manual_count',
    title: t('buyBoxGuard.columns.skippedManualCount'),
    dataIndex: 'skipped_manual_count',
    width: 115,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    key: 'reason',
    title: t('buyBoxGuard.columns.reason'),
    width: 210,
  },
]);

const patrolCheckedCount = computed<number>(
  () => patrolResult.value?.checked_products ?? patrolResult.value?.outcomes.length ?? 0,
);
const patrolPausedCount = computed<number>(() => patrolResult.value?.paused_ad_items ?? 0);
const patrolRestoredCount = computed<number>(() => patrolResult.value?.restored_ad_items ?? 0);
const patrolSkippedCount = computed<number>(() => patrolResult.value?.skipped_manual_items ?? 0);
const patrolAnnotationsCount = computed<number>(
  () => patrolResult.value?.annotations_created ?? 0,
);

function asProduct(record: unknown): CatalogProductItem {
  return record as CatalogProductItem;
}

function asOutcome(record: unknown): BuyBoxPatrolProductOutcome {
  return record as BuyBoxPatrolProductOutcome;
}

function buildQueryParams(): CatalogProductQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    keyword: filters.keyword.trim() || undefined,
    store_id: filters.store_id,
    marketplace: filters.marketplace,
    stock_status: filters.stock_status,
    has_buy_box:
      filters.has_buy_box === 'true' ? true : filters.has_buy_box === 'false' ? false : undefined,
    retail_ready:
      filters.retail_ready === 'true' ? true : filters.retail_ready === 'false' ? false : undefined,
    top_128_only: filters.top_128_only || undefined,
    brand: filters.brand.trim() || undefined,
  };
}

async function loadStores(): Promise<void> {
  if (requiresTenantSelection.value || !authStore.hasPermission('settings.stores.view')) {
    return;
  }
  try {
    const res = await fetchStores({ per_page: 200 });
    stores.value = res.items;
  } catch {
    // Non-critical reference list
  }
}

async function loadProducts(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchCatalogProducts(buildQueryParams());
    products.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadProducts();
}

function handleReset(): void {
  filters.keyword = '';
  filters.store_id = undefined;
  filters.marketplace = undefined;
  filters.stock_status = undefined;
  filters.has_buy_box = undefined;
  filters.retail_ready = undefined;
  filters.top_128_only = false;
  filters.brand = '';
  filters.page = 1;
  void loadProducts();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadProducts();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

async function runReadinessCheck(productIds: number[]): Promise<void> {
  if (checking.value || productIds.length === 0) {
    return;
  }
  checking.value = true;
  try {
    const res = await checkCatalogReadiness({ product_ids: productIds });
    readinessResults.value = res.items;
    readinessDrawerOpen.value = true;
    message.success(t('catalog.checkSuccess'));
    await loadProducts();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    checking.value = false;
  }
}

function handleCheckSelectedOrPage(): void {
  const ids =
    selectedNumericIds.value.length > 0
      ? selectedNumericIds.value
      : products.value.map((p) => p.id);
  void runReadinessCheck(ids);
}

async function handleToggleGuard(record: CatalogProductItem, nextVal: boolean): Promise<void> {
  if (!canManage.value || guardUpdatingIds.value.has(record.id)) {
    return;
  }
  guardUpdatingIds.value = new Set([...guardUpdatingIds.value, record.id]);
  const prev = record.auto_pause_on_stockout;
  record.auto_pause_on_stockout = nextVal;
  try {
    const updated = await updateCatalogGuard(record.id, {
      auto_pause_on_stockout: nextVal,
    });
    Object.assign(record, updated);
    message.success(t('catalog.guardUpdated'));
  } catch (err: unknown) {
    record.auto_pause_on_stockout = prev;
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    const next = new Set(guardUpdatingIds.value);
    next.delete(record.id);
    guardUpdatingIds.value = next;
  }
}

async function handlePatrol(dryRun: boolean): Promise<void> {
  if (isPatrolling.value || !canManage.value) {
    return;
  }
  if (dryRun) {
    patrollingDryRun.value = true;
  } else {
    patrollingLive.value = true;
  }
  try {
    const result = await patrolBuyBoxGuard({
      store_id: filters.store_id,
      product_ids: selectedNumericIds.value.length > 0 ? selectedNumericIds.value : undefined,
      dry_run: dryRun,
    });
    patrolResult.value = result;
    patrolDrawerOpen.value = true;
    message.success(
      dryRun ? t('buyBoxGuard.patrolDryRunSuccess') : t('buyBoxGuard.patrolSuccess'),
    );
    if (!dryRun) {
      await loadProducts();
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    patrollingDryRun.value = false;
    patrollingLive.value = false;
  }
}

function openSimulateDrawer(record: CatalogProductItem): void {
  simulateProduct.value = record;
  simulateForm.stock_status = record.stock_status;
  simulateForm.has_buy_box = record.has_buy_box;
  simulateForm.inventory_qty = record.inventory_qty;
  simulateForm.auto_pause_on_stockout = record.auto_pause_on_stockout;
  simulateForm.run_guard_now = true;
  simulateDrawerOpen.value = true;
}

function applySimulateStockout(): void {
  simulateForm.stock_status = 'out_of_stock';
  simulateForm.inventory_qty = 0;
}

function applySimulateLostBuyBox(): void {
  simulateForm.has_buy_box = false;
}

function applySimulateRestore(): void {
  simulateForm.stock_status = 'in_stock';
  simulateForm.has_buy_box = true;
  simulateForm.inventory_qty = 120;
}

function normalizeGuardExecution(raw: unknown): BuyBoxPatrolResult | null {
  if (!raw || typeof raw !== 'object') {
    return null;
  }
  const rec = raw as Record<string, unknown>;
  if (Array.isArray(rec.outcomes)) {
    return rec as unknown as BuyBoxPatrolResult;
  }
  if ('action' in rec && 'product_id' in rec) {
    const outcome = rec as unknown as BuyBoxPatrolProductOutcome;
    const paused = outcome.paused_count ?? 0;
    const restored = outcome.restored_count ?? 0;
    const skipped = outcome.skipped_manual_count ?? 0;
    return {
      dry_run: outcome.dry_run ?? false,
      patrolled_at: new Date().toISOString(),
      checked_products: 1,
      paused_products: outcome.action === 'paused' ? 1 : 0,
      restored_products: outcome.action === 'restored' ? 1 : 0,
      paused_ad_items: paused,
      restored_ad_items: restored,
      skipped_manual_items: skipped,
      annotations_created: paused > 0 || restored > 0 ? 1 : 0,
      outcomes: [outcome],
    };
  }
  return null;
}

async function handleSimulateSubmit(): Promise<void> {
  if (!canManage.value || !simulateProduct.value || simulating.value) {
    return;
  }
  simulating.value = true;
  const targetId = simulateProduct.value.id;
  try {
    const updated = await updateCatalogGuard(targetId, {
      stock_status: simulateForm.stock_status,
      has_buy_box: simulateForm.has_buy_box,
      inventory_qty: simulateForm.inventory_qty ?? 0,
      auto_pause_on_stockout: simulateForm.auto_pause_on_stockout,
      run_guard_now: simulateForm.run_guard_now,
    });
    const idx = products.value.findIndex((p) => p.id === targetId);
    if (idx !== -1) {
      const next = [...products.value];
      next[idx] = { ...next[idx], ...updated };
      products.value = next;
    }
    simulateProduct.value = updated;
    message.success(t('catalog.guardUpdated'));
    await loadProducts();
    simulateDrawerOpen.value = false;
    const normalizedGuard = normalizeGuardExecution(updated.guard_execution);
    if (normalizedGuard) {
      patrolResult.value = normalizedGuard;
      patrolDrawerOpen.value = true;
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    simulating.value = false;
  }
}

function goToDashboardAnnotations(): void {
  patrolDrawerOpen.value = false;
  simulateDrawerOpen.value = false;
  void router.push('/dashboard');
}

async function handleExport(format: ExportFormat): Promise<void> {
  if (exporting.value) {
    return;
  }
  exporting.value = true;
  try {
    const query = buildQueryParams();
    const task = await createExportTask({
      dataset: 'catalog_products',
      format,
      filters: {
        keyword: query.keyword,
        store_id: query.store_id,
        marketplace: query.marketplace,
        stock_status: query.stock_status,
        has_buy_box: query.has_buy_box,
        retail_ready: query.retail_ready,
        top_128_only: query.top_128_only,
        brand: query.brand,
      },
    });
    notification.success({
      message: t('proTable.export'),
      description: t('proTable.exportQueued', { id: task.id }),
      btn: () =>
        h(
          Button,
          {
            type: 'link',
            size: 'small',
            onClick: () => {
              void router.push('/tasks');
            },
          },
          () => t('menu.asyncTasks'),
        ),
    });
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    exporting.value = false;
  }
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

function stockColor(status: string): string {
  switch (status) {
    case 'in_stock':
      return 'success';
    case 'low_stock':
      return 'warning';
    default:
      return 'error';
  }
}

function stockLabel(status: string | undefined): string {
  if (!status) {
    return '--';
  }
  const key = `catalog.stockStatuses.${status}`;
  return te(key) ? t(key) : status;
}

function outcomeActionColor(action: string): string {
  switch (action) {
    case 'paused':
      return 'warning';
    case 'restored':
      return 'success';
    case 'skipped':
      return 'purple';
    default:
      return 'default';
  }
}

function outcomeActionLabel(action: string): string {
  const key = `buyBoxGuard.outcomes.${action}`;
  return te(key) ? t(key) : action;
}

function resolveCheckMessage(check: {
  message?: string;
  message_en?: string;
  message_zh?: string;
}): string {
  if (appStore.locale === 'zh-CN') {
    return (check as Record<string, string>).message_zh || check.message || '';
  }
  return (check as Record<string, string>).message_en || check.message || '';
}

onMounted(async () => {
  await loadStores();
  await loadProducts();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('catalog.title') }}</h1>
        <p class="page-header-subtitle">{{ t('catalog.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'catalog.products.manage'"
          size="small"
          :disabled="requiresTenantSelection || products.length === 0"
          :loading="patrollingDryRun"
          @click="handlePatrol(true)"
        >
          <template #icon><RadarChartOutlined /></template>
          {{ patrollingDryRun ? t('buyBoxGuard.patrolling') : t('buyBoxGuard.patrolDryRun') }}
        </a-button>

        <a-button
          v-permission="'catalog.products.manage'"
          size="small"
          :disabled="requiresTenantSelection || products.length === 0"
          :loading="patrollingLive"
          @click="handlePatrol(false)"
        >
          <template #icon><PlayCircleOutlined /></template>
          {{ patrollingLive ? t('buyBoxGuard.patrolling') : t('buyBoxGuard.patrolNow') }}
        </a-button>

        <a-button
          type="primary"
          size="small"
          :disabled="requiresTenantSelection || products.length === 0"
          :loading="checking"
          @click="handleCheckSelectedOrPage"
        >
          <template #icon><SafetyCertificateOutlined /></template>
          {{ checking ? t('catalog.checking') : t('catalog.checkReadiness') }}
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
      <ProTable
        table-key="catalog-products"
        :columns="columns"
        :data-source="products"
        :loading="loading"
        :pagination="paginationConfig"
        selectable
        v-model:selected-row-keys="selectedRowKeys"
        :exporting="exporting"
        :scroll-x="2360"
        @refresh="loadProducts"
        @page-change="handlePageChange"
        @change="handleTableChange"
        @export="handleExport"
      >
        <template #filters>
          <a-input
            v-model:value="filters.keyword"
            :placeholder="t('phase2.filters.keyword')"
            allow-clear
            size="small"
            class="filter-input"
            @press-enter="handleSearch"
          />

          <a-select
            v-model:value="filters.store_id"
            :options="storeOptions"
            :placeholder="t('ads.common.store')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.marketplace"
            :options="marketplaceOptions"
            :placeholder="t('ads.common.marketplace')"
            allow-clear
            size="small"
            class="filter-select-xs"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.stock_status"
            :options="stockStatusOptions"
            :placeholder="t('catalog.stockStatus')"
            allow-clear
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.has_buy_box"
            :options="buyBoxFilterOptions"
            :placeholder="t('catalog.hasBuyBox')"
            allow-clear
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.retail_ready"
            :options="readinessFilterOptions"
            :placeholder="t('catalog.retailReady')"
            allow-clear
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-checkbox v-model:checked="filters.top_128_only" @change="handleSearch">
            {{ t('catalog.top128Badge') }}
          </a-checkbox>

          <a-input
            v-model:value="filters.brand"
            :placeholder="t('catalog.brand')"
            allow-clear
            size="small"
            class="filter-input-sm"
            @press-enter="handleSearch"
          />

          <a-button type="primary" size="small" @click="handleSearch">
            <template #icon><SearchOutlined /></template>
            {{ t('common.search') }}
          </a-button>
          <a-button size="small" @click="handleReset">
            {{ t('common.reset') }}
          </a-button>
        </template>

        <template #batch-actions>
          <a-button
            type="primary"
            size="small"
            :loading="checking"
            :disabled="selectedNumericIds.length === 0"
            @click="runReadinessCheck(selectedNumericIds)"
          >
            <template #icon><CheckCircleOutlined /></template>
            {{ t('catalog.checkReadiness') }}
          </a-button>

          <a-button
            v-permission="'catalog.products.manage'"
            size="small"
            :loading="patrollingDryRun"
            :disabled="selectedNumericIds.length === 0"
            @click="handlePatrol(true)"
          >
            <template #icon><RadarChartOutlined /></template>
            {{ t('buyBoxGuard.patrolDryRun') }}
          </a-button>

          <a-button
            v-permission="'catalog.products.manage'"
            size="small"
            :loading="patrollingLive"
            :disabled="selectedNumericIds.length === 0"
            @click="handlePatrol(false)"
          >
            <template #icon><PlayCircleOutlined /></template>
            {{ t('buyBoxGuard.patrolNow') }}
          </a-button>
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'title'">
            <div class="product-cell">
              <span class="product-title">{{ asProduct(record).title }}</span>
              <span class="product-meta mono-text">
                {{ asProduct(record).sku }} · {{ asProduct(record).item_id }}
              </span>
              <span v-if="asProduct(record).brand || asProduct(record).category_name" class="product-sub">
                {{ [asProduct(record).brand, asProduct(record).category_name].filter(Boolean).join(' · ') }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'store_name'">
            <div class="store-cell">
              <span>{{ asProduct(record).store_name || `#${asProduct(record).store_id}` }}</span>
              <a-tag v-if="asProduct(record).marketplace" color="geekblue" class="mini-tag mono-text">
                {{ asProduct(record).marketplace }}
              </a-tag>
            </div>
          </template>

          <template v-else-if="column.key === 'price'">
            <MetricNumber
              :value="asProduct(record).price"
              type="currency"
              :currency="asProduct(record).currency || 'USD'"
            />
          </template>

          <template v-else-if="column.key === 'buy_box'">
            <div class="buybox-cell">
              <a-tag :color="asProduct(record).has_buy_box ? 'success' : 'error'" class="mini-tag">
                {{
                  asProduct(record).has_buy_box
                    ? t('catalog.buyBoxOwned')
                    : t('catalog.buyBoxLost')
                }}
              </a-tag>
              <MetricNumber
                v-if="asProduct(record).buy_box_price !== null"
                :value="asProduct(record).buy_box_price"
                type="currency"
                :currency="asProduct(record).currency || 'USD'"
                align="left"
                inline
              />
            </div>
          </template>

          <template v-else-if="column.key === 'stock'">
            <a-tag :color="stockColor(asProduct(record).stock_status)">
              {{ stockLabel(asProduct(record).stock_status) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'inventory_qty'">
            <MetricNumber :value="asProduct(record).inventory_qty" type="number" muted-zero />
          </template>

          <template v-else-if="column.key === 'organic_rank'">
            <div class="rank-cell">
              <span class="tabular-nums rank-num">
                {{
                  asProduct(record).organic_rank !== null
                    ? `#${asProduct(record).organic_rank}`
                    : '--'
                }}
              </span>
              <a-tag
                :color="
                  asProduct(record).organic_rank !== null &&
                  (asProduct(record).organic_rank ?? 999) <= 128
                    ? 'blue'
                    : 'default'
                "
                class="mini-tag"
              >
                {{
                  asProduct(record).organic_rank !== null &&
                  (asProduct(record).organic_rank ?? 999) <= 128
                    ? t('catalog.top128Badge')
                    : t('catalog.notTop128')
                }}
              </a-tag>
            </div>
          </template>

          <template v-else-if="column.key === 'category_match'">
            <a-tag :color="asProduct(record).category_match ? 'success' : 'warning'">
              {{ asProduct(record).category_match ? t('common.yes') : t('common.no') }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'quality'">
            <div class="quality-cell tabular-nums">
              <span>{{ asProduct(record).rating }}★</span>
              <span>·</span>
              <span>{{ asProduct(record).review_count }}</span>
              <span>·</span>
              <span>{{ asProduct(record).listing_score }}/100</span>
            </div>
          </template>

          <template v-else-if="column.key === 'readiness'">
            <RetailReadinessBadge
              :product="asProduct(record)"
              :readiness="asProduct(record).readiness"
            />
          </template>

          <template v-else-if="column.key === 'auto_pause_on_stockout'">
            <span v-permission="'catalog.products.manage'">
              <a-switch
                :checked="asProduct(record).auto_pause_on_stockout"
                :loading="guardUpdatingIds.has(asProduct(record).id)"
                size="small"
                @change="(val: boolean | string | number) => handleToggleGuard(asProduct(record), Boolean(val))"
              />
            </span>
            <a-tag
              v-if="!canManage"
              :color="asProduct(record).auto_pause_on_stockout ? 'success' : 'default'"
            >
              {{ asProduct(record).auto_pause_on_stockout ? t('common.enabled') : t('common.disabled') }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'linked_ad_items'">
            <div class="linked-items-cell tabular-nums">
              <a-tag
                :color="(asProduct(record).active_ad_items_count ?? 0) > 0 ? 'processing' : 'default'"
                class="mini-tag tabular-nums"
              >
                {{ t('buyBoxGuard.activeTag', { count: asProduct(record).active_ad_items_count ?? 0 }) }}
              </a-tag>
              <a-tag
                v-if="(asProduct(record).guard_paused_ad_items_count ?? 0) > 0"
                color="warning"
                class="mini-tag tabular-nums"
              >
                {{
                  t('buyBoxGuard.guardPausedTag', {
                    count: asProduct(record).guard_paused_ad_items_count ?? 0,
                  })
                }}
              </a-tag>
            </div>
          </template>

          <template v-else-if="column.key === 'last_checked_at'">
            <span class="tabular-nums">
              {{ formatDateTime(asProduct(record).last_checked_at, appStore.timezone) }}
            </span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <a-button
                type="link"
                size="small"
                :loading="checking"
                @click="runReadinessCheck([asProduct(record).id])"
              >
                <template #icon><SafetyCertificateOutlined /></template>
                {{ t('catalog.checkReadiness') }}
              </a-button>

              <a-button
                v-permission="'catalog.products.manage'"
                type="link"
                size="small"
                @click="openSimulateDrawer(asProduct(record))"
              >
                <template #icon><ExperimentOutlined /></template>
                {{ t('buyBoxGuard.simulateButton') }}
              </a-button>
            </div>
          </template>
        </template>
      </ProTable>
    </template>

    <a-drawer
      v-model:open="readinessDrawerOpen"
      :title="t('catalog.readiness.popoverTitle')"
      :width="600"
      :destroy-on-close="true"
    >
      <div class="readiness-results-list">
        <div
          v-for="(item, idx) in readinessResults"
          :key="item.product_id ?? item.item_id ?? idx"
          class="readiness-result-card"
        >
          <div class="result-card-header">
            <div class="result-ident">
              <span class="mono-text result-sku">{{ item.sku || `#${item.product_id}` }}</span>
              <span v-if="item.item_id" class="mono-text result-item-id">{{ item.item_id }}</span>
            </div>
            <RetailReadinessBadge :readiness="item.readiness" />
          </div>

          <div class="result-checks">
            <div v-for="chk in item.readiness.checks" :key="chk.key" class="result-check-row">
              <a-tag :color="chk.passed ? 'success' : chk.status === 'warn' ? 'warning' : 'error'">
                {{ chk.passed ? t('common.yes') : t('common.no') }}
              </a-tag>
              <span class="result-check-msg">{{ resolveCheckMessage(chk) }}</span>
            </div>
          </div>
        </div>
      </div>
    </a-drawer>

    <a-drawer
      v-model:open="simulateDrawerOpen"
      :title="t('buyBoxGuard.simulateDrawerTitle')"
      :width="580"
      :destroy-on-close="true"
    >
      <div v-if="simulateProduct" class="simulate-drawer-body">
        <p class="drawer-subtitle">{{ t('buyBoxGuard.simulateDrawerSubtitle') }}</p>

        <div class="simulate-product-card">
          <div class="sim-product-top">
            <div class="sim-product-ident">
              <span class="product-title">{{ simulateProduct.title }}</span>
              <span class="product-meta mono-text">
                {{ simulateProduct.sku }} · {{ simulateProduct.item_id }}
              </span>
            </div>
            <RetailReadinessBadge :product="simulateProduct" :readiness="simulateProduct.readiness" />
          </div>

          <div class="sim-linked-row tabular-nums">
            <a-tag
              :color="(simulateProduct.active_ad_items_count ?? 0) > 0 ? 'processing' : 'default'"
              class="mini-tag"
            >
              {{ t('buyBoxGuard.activeTag', { count: simulateProduct.active_ad_items_count ?? 0 }) }}
            </a-tag>
            <a-tag
              :color="(simulateProduct.guard_paused_ad_items_count ?? 0) > 0 ? 'warning' : 'default'"
              class="mini-tag"
            >
              {{
                t('buyBoxGuard.guardPausedTag', {
                  count: simulateProduct.guard_paused_ad_items_count ?? 0,
                })
              }}
            </a-tag>
          </div>
        </div>

        <div class="preset-bar">
          <a-button size="small" danger @click="applySimulateStockout">
            {{ t('buyBoxGuard.simulateStockout') }}
          </a-button>
          <a-button size="small" @click="applySimulateLostBuyBox">
            {{ t('buyBoxGuard.simulateLostBuyBox') }}
          </a-button>
          <a-button size="small" type="primary" ghost @click="applySimulateRestore">
            {{ t('buyBoxGuard.simulateRestore') }}
          </a-button>
        </div>

        <a-form layout="vertical" class="simulate-form">
          <div class="form-grid-2">
            <a-form-item :label="t('catalog.stockStatus')">
              <a-select
                v-model:value="simulateForm.stock_status"
                :options="stockStatusOptions"
              />
            </a-form-item>

            <a-form-item :label="t('catalog.inventoryQty')">
              <a-input-number
                v-model:value="simulateForm.inventory_qty"
                :min="0"
                :max="1000000"
                :precision="0"
                class="full-width-num tabular-nums"
              />
            </a-form-item>
          </div>

          <div class="form-grid-2">
            <a-form-item :label="t('catalog.hasBuyBox')">
              <div class="switch-row">
                <a-switch v-model:checked="simulateForm.has_buy_box" />
                <a-tag :color="simulateForm.has_buy_box ? 'success' : 'error'" class="mini-tag">
                  {{
                    simulateForm.has_buy_box
                      ? t('catalog.buyBoxOwned')
                      : t('catalog.buyBoxLost')
                  }}
                </a-tag>
              </div>
            </a-form-item>

            <a-form-item :label="t('catalog.autoPauseOnStockout')">
              <div class="switch-row">
                <a-switch v-model:checked="simulateForm.auto_pause_on_stockout" />
                <span class="switch-label">
                  {{
                    simulateForm.auto_pause_on_stockout
                      ? t('common.enabled')
                      : t('common.disabled')
                  }}
                </span>
              </div>
            </a-form-item>
          </div>

          <div class="run-guard-box">
            <a-checkbox v-model:checked="simulateForm.run_guard_now">
              <span class="run-guard-title">{{ t('buyBoxGuard.runGuardNow') }}</span>
            </a-checkbox>
            <p class="run-guard-hint">{{ t('buyBoxGuard.runGuardNowHint') }}</p>
          </div>
        </a-form>

        <a-alert
          type="info"
          show-icon
          :message="t('buyBoxGuard.skipManualPauseTitle')"
          :description="t('buyBoxGuard.skipManualPauseExplanation')"
        />
      </div>

      <template #footer>
        <div class="drawer-footer">
          <a-button type="link" size="small" @click="goToDashboardAnnotations">
            <template #icon><DashboardOutlined /></template>
            {{ t('buyBoxGuard.viewDashboardAnnotations') }}
          </a-button>

          <div class="drawer-footer-right">
            <a-button @click="simulateDrawerOpen = false">{{ t('common.cancel') }}</a-button>
            <a-button
              v-permission="'catalog.products.manage'"
              type="primary"
              :loading="simulating"
              @click="handleSimulateSubmit"
            >
              {{ t('common.save') }}
            </a-button>
          </div>
        </div>
      </template>
    </a-drawer>

    <a-drawer
      v-model:open="patrolDrawerOpen"
      :title="t('buyBoxGuard.patrolDrawerTitle')"
      :width="840"
      :destroy-on-close="true"
    >
      <div v-if="patrolResult" class="patrol-drawer-body">
        <div class="patrol-top-bar">
          <div class="patrol-meta-left">
            <a-tag :color="patrolResult.dry_run ? 'processing' : 'success'" class="mini-tag">
              {{
                patrolResult.dry_run
                  ? t('buyBoxGuard.patrolDryRun')
                  : t('buyBoxGuard.patrolNow')
              }}
            </a-tag>
            <span v-if="patrolResult.patrolled_at" class="patrol-time tabular-nums">
              {{ formatDateTime(patrolResult.patrolled_at, appStore.timezone) }}
            </span>
          </div>

          <a-button type="primary" ghost size="small" @click="goToDashboardAnnotations">
            <template #icon><DashboardOutlined /></template>
            {{ t('buyBoxGuard.viewDashboardAnnotations') }}
          </a-button>
        </div>

        <p class="drawer-subtitle">{{ t('buyBoxGuard.patrolDrawerSubtitle') }}</p>

        <div class="patrol-kpi-grid">
          <div class="patrol-kpi-card">
            <span class="kpi-label">
              {{ appStore.locale === 'zh-CN' ? '检查商品数' : 'Checked Products' }}
            </span>
            <span class="kpi-value tabular-nums">{{ formatNumber(patrolCheckedCount) }}</span>
          </div>

          <div class="patrol-kpi-card">
            <span class="kpi-label">{{ t('buyBoxGuard.columns.pausedCount') }}</span>
            <span class="kpi-value kpi-warn tabular-nums">{{ formatNumber(patrolPausedCount) }}</span>
          </div>

          <div class="patrol-kpi-card">
            <span class="kpi-label">{{ t('buyBoxGuard.columns.restoredCount') }}</span>
            <span class="kpi-value kpi-success tabular-nums">
              {{ formatNumber(patrolRestoredCount) }}
            </span>
          </div>

          <div class="patrol-kpi-card">
            <span class="kpi-label">{{ t('buyBoxGuard.columns.skippedManualCount') }}</span>
            <span class="kpi-value tabular-nums">{{ formatNumber(patrolSkippedCount) }}</span>
          </div>

          <div class="patrol-kpi-card">
            <span class="kpi-label">
              {{ appStore.locale === 'zh-CN' ? '事件打点数' : 'Annotations Created' }}
            </span>
            <span class="kpi-value kpi-accent tabular-nums">
              {{ formatNumber(patrolAnnotationsCount) }}
            </span>
          </div>
        </div>

        <a-alert
          type="success"
          show-icon
          :message="
            t('buyBoxGuard.lastPatrolSummary', {
              checked: patrolCheckedCount,
              paused: patrolPausedCount,
              restored: patrolRestoredCount,
              skipped: patrolSkippedCount,
            })
          "
        />

        <a-alert
          type="info"
          show-icon
          :message="t('buyBoxGuard.skipManualPauseTitle')"
          :description="t('buyBoxGuard.skipManualPauseExplanation')"
        />

        <a-table
          size="small"
          :columns="patrolOutcomeColumns"
          :data-source="patrolResult.outcomes"
          :row-key="(rec: BuyBoxPatrolProductOutcome) => `${rec.product_id}:${rec.action}`"
          :pagination="patrolResult.outcomes.length > 20 ? { pageSize: 20 } : false"
          :scroll="{ x: 800 }"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'product'">
              <div class="product-cell">
                <span class="product-title">
                  {{ asOutcome(record).title || `#${asOutcome(record).product_id}` }}
                </span>
                <span class="product-meta mono-text">
                  {{ [asOutcome(record).sku, asOutcome(record).item_id].filter(Boolean).join(' · ') || `#${asOutcome(record).product_id}` }}
                </span>
              </div>
            </template>

            <template v-else-if="column.key === 'stockAndBuyBox'">
              <div class="outcome-stock-cell">
                <a-tag
                  v-if="asOutcome(record).stock_status"
                  :color="stockColor(asOutcome(record).stock_status || '')"
                  class="mini-tag"
                >
                  {{ stockLabel(asOutcome(record).stock_status) }}
                </a-tag>
                <a-tag
                  v-if="typeof asOutcome(record).has_buy_box === 'boolean'"
                  :color="asOutcome(record).has_buy_box ? 'success' : 'error'"
                  class="mini-tag"
                >
                  {{
                    asOutcome(record).has_buy_box
                      ? t('catalog.buyBoxOwned')
                      : t('catalog.buyBoxLost')
                  }}
                </a-tag>
                <span
                  v-if="asOutcome(record).inventory_qty !== undefined"
                  class="qty-text tabular-nums"
                >
                  ({{ formatNumber(asOutcome(record).inventory_qty) }})
                </span>
              </div>
            </template>

            <template v-else-if="column.key === 'action'">
              <a-tag :color="outcomeActionColor(asOutcome(record).action)" class="mini-tag">
                {{ outcomeActionLabel(asOutcome(record).action) }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'paused_count'">
              <MetricNumber :value="asOutcome(record).paused_count ?? 0" type="number" muted-zero />
            </template>

            <template v-else-if="column.key === 'restored_count'">
              <MetricNumber :value="asOutcome(record).restored_count ?? 0" type="number" muted-zero />
            </template>

            <template v-else-if="column.key === 'skipped_manual_count'">
              <MetricNumber
                :value="asOutcome(record).skipped_manual_count ?? 0"
                type="number"
                muted-zero
              />
            </template>

            <template v-else-if="column.key === 'reason'">
              <span class="outcome-reason">
                {{ asOutcome(record).reason || asOutcome(record).reason_code || '--' }}
              </span>
            </template>
          </template>
        </a-table>
      </div>
    </a-drawer>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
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

.filter-input {
  width: 185px;
}

.filter-input-sm {
  width: 125px;
}

.filter-select {
  width: 165px;
}

.filter-select-sm {
  width: 125px;
}

.filter-select-xs {
  width: 90px;
}

.product-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.product-title {
  font-weight: 600;
  color: var(--text-primary);
}

.product-meta {
  font-size: 11px;
  color: var(--text-muted);
}

.product-sub {
  font-size: 11px;
  color: var(--text-secondary);
}

.store-cell {
  display: flex;
  align-items: center;
  gap: 6px;
}

.mini-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
}

.buybox-cell {
  display: flex;
  align-items: center;
  gap: 6px;
}

.rank-cell {
  display: flex;
  align-items: center;
  gap: 6px;
}

.rank-num {
  font-weight: 600;
  color: var(--text-primary);
}

.quality-cell {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  width: 100%;
  font-size: 12px;
  color: var(--text-primary);
}

.linked-items-cell {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  width: 100%;
}

.row-actions {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.readiness-results-list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.readiness-result-card {
  padding: 12px 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.result-card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.result-ident {
  display: flex;
  align-items: center;
  gap: 8px;
}

.result-sku {
  font-weight: 700;
  color: var(--text-primary);
}

.result-item-id {
  font-size: 11px;
  color: var(--text-muted);
}

.result-checks {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.result-check-row {
  display: flex;
  align-items: flex-start;
  gap: 6px;
  font-size: 12px;
}

.result-check-msg {
  color: var(--text-secondary);
}

.simulate-drawer-body,
.patrol-drawer-body {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.drawer-subtitle {
  margin: 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.simulate-product-card {
  padding: 12px 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.sim-product-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
}

.sim-product-ident {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.sim-linked-row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.preset-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.simulate-form {
  display: flex;
  flex-direction: column;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.full-width-num {
  width: 100%;
}

.full-width-num :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.switch-row {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.switch-label {
  font-size: 12px;
  color: var(--text-secondary);
}

.run-guard-box {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.run-guard-title {
  font-weight: 600;
  color: var(--text-primary);
}

.run-guard-hint {
  margin: 4px 0 0 24px;
  font-size: 11px;
  color: var(--text-secondary);
}

.drawer-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.drawer-footer-right {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.patrol-top-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.patrol-meta-left {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.patrol-time {
  font-size: 12px;
  color: var(--text-muted);
}

.patrol-kpi-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 10px;
}

.patrol-kpi-card {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.kpi-label {
  font-size: 11px;
  color: var(--text-muted);
}

.kpi-value {
  font-size: 18px;
  font-weight: 700;
  text-align: right;
  color: var(--text-primary);
}

.kpi-warn {
  color: var(--status-warning);
}

.kpi-success {
  color: var(--status-success);
}

.kpi-accent {
  color: var(--accent-primary);
}

.outcome-stock-cell {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}

.qty-text {
  font-size: 11px;
  color: var(--text-secondary);
}

.outcome-reason {
  font-size: 12px;
  color: var(--text-secondary);
}

@media (max-width: 720px) {
  .form-grid-2 {
    grid-template-columns: 1fr;
  }

  .patrol-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
