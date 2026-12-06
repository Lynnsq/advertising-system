<script setup lang="ts">
import { computed, h, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { Key, TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  CheckCircleOutlined,
  SafetyCertificateOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import {
  checkCatalogReadiness,
  fetchCatalogProducts,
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
import { formatDateTime } from '@/utils/dayjs';

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const exporting = ref(false);
const checking = ref(false);
const guardUpdatingIds = ref<Set<number>>(new Set());

const products = ref<CatalogProductItem[]>([]);
const stores = ref<StoreItem[]>([]);
const total = ref(0);
const selectedRowKeys = ref<Key[]>([]);

const readinessDrawerOpen = ref(false);
const readinessResults = ref<CatalogReadinessResultItem[]>([]);

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('catalog.products.manage'));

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
    key: 'last_checked_at',
    title: t('catalog.lastCheckedAt'),
    width: 165,
    defaultVisible: false,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 145,
    fixed: 'right',
    hideable: false,
  },
]);

function asProduct(record: unknown): CatalogProductItem {
  return record as CatalogProductItem;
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
        :scroll-x="2060"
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
              {{ t(`catalog.stockStatuses.${asProduct(record).stock_status}`) }}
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

          <template v-else-if="column.key === 'last_checked_at'">
            <span class="tabular-nums">
              {{ formatDateTime(asProduct(record).last_checked_at, appStore.timezone) }}
            </span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <a-button
              type="link"
              size="small"
              :loading="checking"
              @click="runReadinessCheck([asProduct(record).id])"
            >
              <template #icon><SafetyCertificateOutlined /></template>
              {{ t('catalog.checkReadiness') }}
            </a-button>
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
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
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
</style>
