<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import { DeleteOutlined, PlusOutlined } from '@ant-design/icons-vue';
import {
  createAdItem,
  createNegativeKeyword,
  deleteAdItem,
  deleteNegativeKeyword,
  fetchAdItems,
  fetchNegativeKeywords,
  inlineUpdateAdItem,
  inlineUpdateNegativeKeyword,
  retryAdItemSync,
  retryNegativeKeywordSync,
} from '@/api/ads';
import { checkCatalogReadiness, fetchCatalogProducts } from '@/api/catalog';
import { extractApiError, newIdempotencyKey } from '@/api/http';
import MetricNumber from '@/components/MetricNumber/MetricNumber.vue';
import InlineEditableCell from '@/components/ProTable/InlineEditableCell.vue';
import ProTable from '@/components/ProTable/ProTable.vue';
import SyncStateBadge from '@/components/ProTable/SyncStateBadge.vue';
import RetailReadinessBadge from '@/components/RetailReadinessBadge/RetailReadinessBadge.vue';
import { useAuthStore } from '@/stores/auth';
import type {
  AdGroupItem,
  AdItemRecord,
  AdNegativeKeywordItem,
  AttributionWindow,
  CatalogProductItem,
  DisplayCurrency,
  ProTableColumn,
  ReadinessVerdict,
} from '@/types/phase2';
import KeywordsTablePanel from './KeywordsTablePanel.vue';

const props = withDefaults(
  defineProps<{
    open: boolean;
    adGroup: AdGroupItem | null;
    attributionWindow?: AttributionWindow;
    displayCurrency?: DisplayCurrency;
  }>(),
  {
    attributionWindow: '14d',
    displayCurrency: 'USD',
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  updated: [];
}>();

const { t } = useI18n();
const authStore = useAuthStore();

const activeTab = ref<'keywords' | 'items' | 'negative_keywords'>('keywords');
const activeWindow = ref<AttributionWindow>(props.attributionWindow);
const activeCurrency = ref<DisplayCurrency>(props.displayCurrency);

const itemsLoading = ref(false);
const itemsList = ref<AdItemRecord[]>([]);
const retryingItemIds = ref<Set<number>>(new Set());
const deletingItemId = ref<number | null>(null);

const negLoading = ref(false);
const negList = ref<AdNegativeKeywordItem[]>([]);
const retryingNegIds = ref<Set<number>>(new Set());
const deletingNegId = ref<number | null>(null);

// Add Promoted Item sub-drawer
const addItemDrawerOpen = ref(false);
const addingItem = ref(false);
const itemFormRef = ref<FormInstance>();
const catalogProducts = ref<CatalogProductItem[]>([]);
const readinessVerdict = ref<ReadinessVerdict | null>(null);
const checkingReadiness = ref(false);
const itemForm = reactive<{
  catalog_product_id: number | undefined;
  bid: number | null;
  status: string;
}>({
  catalog_product_id: undefined,
  bid: 0.6,
  status: 'enabled',
});

// Add Negative Keyword sub-drawer
const addNegDrawerOpen = ref(false);
const addingNeg = ref(false);
const negFormRef = ref<FormInstance>();
const negForm = reactive<{
  keyword_text: string;
  match_type: string;
  status: string;
}>({
  keyword_text: '',
  match_type: 'negative_exact',
  status: 'enabled',
});

const canManageItems = computed(() => authStore.hasPermission('ads.items.manage'));
const canManageNegatives = computed(() => authStore.hasPermission('ads.negative_keywords.manage'));

const statusOptions = computed(() => [
  { value: 'enabled', label: t('ads.common.statuses.enabled') },
  { value: 'paused', label: t('ads.common.statuses.paused') },
]);

const negMatchOptions = computed(() => [
  { value: 'negative_exact', label: t('ads.negativeKeywords.matchTypes.negative_exact') },
  { value: 'negative_phrase', label: t('ads.negativeKeywords.matchTypes.negative_phrase') },
]);

const catalogOptions = computed(() =>
  catalogProducts.value.map((p) => ({
    value: p.id,
    label: `${p.sku} · ${p.item_id} · ${p.title}`,
  })),
);

const selectedCatalogProduct = computed<CatalogProductItem | null>(
  () => catalogProducts.value.find((p) => p.id === itemForm.catalog_product_id) ?? null,
);

const itemFormRules = computed<Record<string, Rule[]>>(() => ({
  catalog_product_id: [
    { required: true, message: t('ads.items.selectProduct'), trigger: 'change' },
  ],
}));

const negFormRules = computed<Record<string, Rule[]>>(() => ({
  keyword_text: [
    { required: true, message: t('ads.negativeKeywords.keywordPlaceholder'), trigger: 'blur' },
  ],
}));

const itemColumns = computed<Array<ProTableColumn<AdItemRecord>>>(() => {
  const cols: Array<ProTableColumn<AdItemRecord>> = [
    {
      key: 'title',
      title: t('ads.items.productTitle'),
      dataIndex: 'title',
      width: 220,
      hideable: false,
    },
    {
      key: 'readiness',
      title: t('ads.items.readiness'),
      width: 170,
    },
    {
      key: 'status',
      title: t('ads.common.status'),
      dataIndex: 'status',
      width: 155,
    },
    {
      key: 'bid',
      title: t('ads.items.bid'),
      dataIndex: 'bid',
      width: 120,
      isNumeric: true,
    },
    {
      key: 'sync_state',
      title: t('ads.common.syncState'),
      dataIndex: 'sync_state',
      width: 155,
    },
    {
      key: 'spend',
      title: t('ads.metrics.spend'),
      width: 110,
      isNumeric: true,
    },
    {
      key: 'sales',
      title: t('ads.metrics.sales'),
      width: 120,
      isNumeric: true,
    },
    {
      key: 'roas',
      title: t('ads.metrics.roas'),
      width: 90,
      isNumeric: true,
    },
  ];
  if (canManageItems.value) {
    cols.push({
      key: 'actions',
      title: t('common.actions'),
      width: 80,
      fixed: 'right',
      hideable: false,
    });
  }
  return cols;
});

const negColumns = computed<Array<ProTableColumn<AdNegativeKeywordItem>>>(() => {
  const cols: Array<ProTableColumn<AdNegativeKeywordItem>> = [
    {
      key: 'keyword_text',
      title: t('ads.negativeKeywords.keywordText'),
      dataIndex: 'keyword_text',
      width: 240,
      hideable: false,
    },
    {
      key: 'match_type',
      title: t('ads.negativeKeywords.matchType'),
      dataIndex: 'match_type',
      width: 185,
    },
    {
      key: 'status',
      title: t('ads.common.status'),
      dataIndex: 'status',
      width: 135,
    },
    {
      key: 'sync_state',
      title: t('ads.common.syncState'),
      dataIndex: 'sync_state',
      width: 155,
    },
  ];
  if (canManageNegatives.value) {
    cols.push({
      key: 'actions',
      title: t('common.actions'),
      width: 80,
      fixed: 'right',
      hideable: false,
    });
  }
  return cols;
});

function asAdItem(record: unknown): AdItemRecord {
  return record as AdItemRecord;
}

function asNegative(record: unknown): AdNegativeKeywordItem {
  return record as AdNegativeKeywordItem;
}

async function loadGroupItems(): Promise<void> {
  if (!props.adGroup || itemsLoading.value) {
    return;
  }
  itemsLoading.value = true;
  try {
    const res = await fetchAdItems(
      {
        ad_group_id: props.adGroup.id,
        per_page: 50,
        attribution_window: activeWindow.value,
        display_currency: activeCurrency.value,
      },
      {
        attributionWindow: activeWindow.value,
        displayCurrency: activeCurrency.value,
      },
    );
    itemsList.value = res.items;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    itemsLoading.value = false;
  }
}

async function loadGroupNegatives(): Promise<void> {
  if (!props.adGroup || negLoading.value) {
    return;
  }
  negLoading.value = true;
  try {
    const res = await fetchNegativeKeywords({
      ad_group_id: props.adGroup.id,
      per_page: 50,
    });
    negList.value = res.items;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    negLoading.value = false;
  }
}

async function handleItemInline(
  record: AdItemRecord,
  field: 'bid' | 'status',
  nextValue: string | number,
): Promise<void> {
  const prevBid = record.bid;
  const prevStatus = record.status;
  const prevSync = record.sync_state;
  const prevErr = record.sync_error;

  if (field === 'bid') {
    record.bid = nextValue;
  } else {
    record.status = String(nextValue);
  }
  record.sync_state = 'pending';
  record.sync_error = null;

  try {
    const updated = await inlineUpdateAdItem(record.id, {
      field,
      value: nextValue,
      idempotency_key: newIdempotencyKey(),
    });
    Object.assign(record, updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.inlineEdit.saveSuccess'));
      emit('updated');
    }
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    if (apiErr.status === 429 || apiErr.code === 42901) {
      record.sync_state = 'failed';
      record.sync_error = apiErr.message || t('proTable.syncStates.syncErrorFallback');
      message.error(record.sync_error);
    } else {
      record.bid = prevBid;
      record.status = prevStatus;
      record.sync_state = prevSync;
      record.sync_error = prevErr;
      message.error(apiErr.message || t('common.requestFailed'));
    }
  }
}

async function handleRetryItem(record: AdItemRecord): Promise<void> {
  if (retryingItemIds.value.has(record.id)) {
    return;
  }
  retryingItemIds.value = new Set([...retryingItemIds.value, record.id]);
  record.sync_state = 'pending';
  try {
    const updated = await retryAdItemSync(record.id);
    Object.assign(record, updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.syncStates.retrySuccess'));
      emit('updated');
    }
  } catch (err: unknown) {
    record.sync_state = 'failed';
    record.sync_error = extractApiError(err).message || t('proTable.syncStates.syncErrorFallback');
    message.error(record.sync_error);
  } finally {
    const next = new Set(retryingItemIds.value);
    next.delete(record.id);
    retryingItemIds.value = next;
  }
}

async function handleDeleteItem(record: AdItemRecord): Promise<void> {
  if (deletingItemId.value !== null) {
    return;
  }
  deletingItemId.value = record.id;
  try {
    await deleteAdItem(record.id);
    message.success(t('common.deleteSuccess'));
    await loadGroupItems();
    emit('updated');
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingItemId.value = null;
  }
}

async function openAddItemDrawer(): Promise<void> {
  itemForm.catalog_product_id = undefined;
  itemForm.bid = props.adGroup ? Number(props.adGroup.default_bid) || 0.5 : 0.5;
  itemForm.status = 'enabled';
  readinessVerdict.value = null;
  addItemDrawerOpen.value = true;
  if (catalogProducts.value.length === 0 && authStore.hasPermission('catalog.products.view')) {
    try {
      const res = await fetchCatalogProducts({ per_page: 200 });
      catalogProducts.value = res.items;
    } catch {
      // Ignore optional catalog load error
    }
  }
}

async function handleSelectCatalogProduct(productId: unknown): Promise<void> {
  if (typeof productId !== 'number') {
    readinessVerdict.value = null;
    return;
  }
  checkingReadiness.value = true;
  try {
    const res = await checkCatalogReadiness({ product_ids: [productId] });
    readinessVerdict.value = res.verdict ?? res.items[0]?.readiness ?? null;
  } catch {
    readinessVerdict.value = selectedCatalogProduct.value?.readiness ?? null;
  } finally {
    checkingReadiness.value = false;
  }
}

async function handleSubmitAddItem(): Promise<void> {
  if (!props.adGroup || addingItem.value) {
    return;
  }
  try {
    await itemFormRef.value?.validate();
  } catch {
    return;
  }
  if (!itemForm.catalog_product_id) {
    return;
  }

  addingItem.value = true;
  try {
    await createAdItem({
      ad_group_id: props.adGroup.id,
      catalog_product_id: itemForm.catalog_product_id,
      item_id: selectedCatalogProduct.value?.item_id,
      sku: selectedCatalogProduct.value?.sku,
      title: selectedCatalogProduct.value?.title,
      bid: itemForm.bid,
      status: itemForm.status,
    });
    message.success(t('common.createSuccess'));
    addItemDrawerOpen.value = false;
    await loadGroupItems();
    emit('updated');
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    addingItem.value = false;
  }
}

async function handleNegativeInline(
  record: AdNegativeKeywordItem,
  nextValue: string | number,
): Promise<void> {
  const prevStatus = record.status;
  const prevSync = record.sync_state;
  const prevErr = record.sync_error;
  record.status = String(nextValue);
  record.sync_state = 'pending';
  record.sync_error = null;

  try {
    const updated = await inlineUpdateNegativeKeyword(record.id, {
      field: 'status',
      value: nextValue,
      idempotency_key: newIdempotencyKey(),
    });
    Object.assign(record, updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.inlineEdit.saveSuccess'));
      emit('updated');
    }
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    if (apiErr.status === 429 || apiErr.code === 42901) {
      record.sync_state = 'failed';
      record.sync_error = apiErr.message || t('proTable.syncStates.syncErrorFallback');
      message.error(record.sync_error);
    } else {
      record.status = prevStatus;
      record.sync_state = prevSync;
      record.sync_error = prevErr;
      message.error(apiErr.message || t('common.requestFailed'));
    }
  }
}

async function handleRetryNegative(record: AdNegativeKeywordItem): Promise<void> {
  if (retryingNegIds.value.has(record.id)) {
    return;
  }
  retryingNegIds.value = new Set([...retryingNegIds.value, record.id]);
  record.sync_state = 'pending';
  try {
    const updated = await retryNegativeKeywordSync(record.id);
    Object.assign(record, updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.syncStates.retrySuccess'));
      emit('updated');
    }
  } catch (err: unknown) {
    record.sync_state = 'failed';
    record.sync_error = extractApiError(err).message || t('proTable.syncStates.syncErrorFallback');
    message.error(record.sync_error);
  } finally {
    const next = new Set(retryingNegIds.value);
    next.delete(record.id);
    retryingNegIds.value = next;
  }
}

async function handleDeleteNegative(record: AdNegativeKeywordItem): Promise<void> {
  if (deletingNegId.value !== null) {
    return;
  }
  deletingNegId.value = record.id;
  try {
    await deleteNegativeKeyword(record.id);
    message.success(t('common.deleteSuccess'));
    await loadGroupNegatives();
    emit('updated');
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingNegId.value = null;
  }
}

function openAddNegDrawer(): void {
  negForm.keyword_text = '';
  negForm.match_type = 'negative_exact';
  negForm.status = 'enabled';
  addNegDrawerOpen.value = true;
  negFormRef.value?.clearValidate();
}

async function handleSubmitAddNegative(): Promise<void> {
  if (!props.adGroup || addingNeg.value) {
    return;
  }
  try {
    await negFormRef.value?.validate();
  } catch {
    return;
  }
  addingNeg.value = true;
  try {
    await createNegativeKeyword({
      campaign_id: props.adGroup.campaign_id,
      ad_group_id: props.adGroup.id,
      keyword_text: negForm.keyword_text.trim(),
      match_type: negForm.match_type,
      status: negForm.status,
    });
    message.success(t('common.createSuccess'));
    addNegDrawerOpen.value = false;
    await loadGroupNegatives();
    emit('updated');
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    addingNeg.value = false;
  }
}

watch(
  () => props.attributionWindow,
  (val) => {
    if (val) {
      activeWindow.value = val;
    }
  },
);

watch(
  () => props.displayCurrency,
  (val) => {
    if (val) {
      activeCurrency.value = val;
    }
  },
);

watch(
  [() => props.open, () => props.adGroup?.id],
  ([isOpen, groupId]) => {
    if (isOpen && groupId) {
      activeTab.value = 'keywords';
      void loadGroupItems();
      void loadGroupNegatives();
    }
  },
  { immediate: true },
);
</script>

<template>
  <a-drawer
    :open="open"
    :title="adGroup ? t('ads.adGroups.drilldownTitle', { name: adGroup.name }) : ''"
    :width="1060"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <div v-if="adGroup" class="drilldown-body">
      <div class="group-summary-card">
        <div class="summary-meta-row">
          <div class="summary-title-wrap">
            <span class="summary-name">{{ adGroup.name }}</span>
            <span class="summary-ext mono-text">{{ adGroup.external_id }}</span>
          </div>
          <div class="summary-tags">
            <a-tag color="blue">{{ adGroup.campaign_name || `#${adGroup.campaign_id}` }}</a-tag>
            <a-tag :color="adGroup.status === 'enabled' ? 'success' : 'default'">
              {{ t(`ads.common.statuses.${adGroup.status}`) }}
            </a-tag>
            <SyncStateBadge :state="adGroup.sync_state" :error="adGroup.sync_error" disabled />
          </div>
        </div>

        <div class="summary-kpis-grid">
          <div class="kpi-mini-box">
            <span class="kpi-mini-label">{{ t('ads.adGroups.defaultBid') }}</span>
            <MetricNumber
              :value="adGroup.default_bid"
              type="currency"
              :currency="adGroup.currency || activeCurrency"
              :decimals="4"
              align="left"
              strong
            />
          </div>
          <div class="kpi-mini-box">
            <span class="kpi-mini-label">{{ t('ads.metrics.spend') }}</span>
            <MetricNumber
              :value="adGroup.metrics?.spend"
              type="currency"
              :currency="adGroup.metrics?.currency || activeCurrency"
              align="left"
              strong
            />
          </div>
          <div class="kpi-mini-box">
            <span class="kpi-mini-label">{{ t('ads.metrics.sales') }}</span>
            <MetricNumber
              :value="adGroup.metrics?.sales"
              type="currency"
              :currency="adGroup.metrics?.currency || activeCurrency"
              :advertised-sales="adGroup.metrics?.advertised_sales"
              :other-sales="adGroup.metrics?.other_sales"
              align="left"
              strong
            />
          </div>
          <div class="kpi-mini-box">
            <span class="kpi-mini-label">{{ t('ads.metrics.roas') }}</span>
            <MetricNumber
              :value="adGroup.metrics?.roas"
              type="decimal"
              :decimals="2"
              suffix="x"
              align="left"
              strong
            />
          </div>
          <div class="kpi-mini-box">
            <span class="kpi-mini-label">{{ t('ads.metrics.acos') }}</span>
            <MetricNumber
              :value="adGroup.metrics?.acos"
              type="percent"
              align="left"
              strong
            />
          </div>
          <div class="kpi-mini-box">
            <span class="kpi-mini-label">{{ t('ads.metrics.orders') }}</span>
            <MetricNumber :value="adGroup.metrics?.orders" type="number" align="left" strong />
          </div>
        </div>
      </div>

      <a-tabs v-model:activeKey="activeTab" class="drilldown-tabs">
        <a-tab-pane key="keywords" :tab="t('ads.adGroups.tabKeywords')">
          <KeywordsTablePanel
            v-model:attribution-window="activeWindow"
            v-model:display-currency="activeCurrency"
            :ad-group-id="adGroup.id"
            :campaign-id="adGroup.campaign_id"
            :ad-account-id="adGroup.ad_account_id"
            :campaign-type="adGroup.campaign_type ?? undefined"
            :targeting-type="adGroup.targeting_type ?? undefined"
            :ad-groups="[adGroup]"
            embedded
            @mutated="emit('updated')"
          />
        </a-tab-pane>

        <a-tab-pane key="items" :tab="t('ads.adGroups.tabItems')">
          <ProTable
            table-key="ads-adgroup-items"
            :columns="itemColumns"
            :data-source="itemsList"
            :loading="itemsLoading"
            :exportable="false"
            :show-column-settings="false"
            :scroll-x="1050"
            @refresh="loadGroupItems"
          >
            <template #actions>
              <a-button
                v-permission="'ads.items.manage'"
                type="primary"
                size="small"
                @click="openAddItemDrawer"
              >
                <template #icon><PlusOutlined /></template>
                {{ t('ads.items.create') }}
              </a-button>
            </template>

            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'title'">
                <div class="item-title-cell">
                  <span class="item-name">{{ asAdItem(record).title }}</span>
                  <span class="item-meta mono-text">
                    {{ asAdItem(record).sku }} · {{ asAdItem(record).item_id }}
                  </span>
                </div>
              </template>

              <template v-else-if="column.key === 'readiness'">
                <RetailReadinessBadge
                  :product="asAdItem(record).catalog_product"
                  :readiness="asAdItem(record).readiness"
                />
              </template>

              <template v-else-if="column.key === 'status'">
                <div class="status-cell">
                  <InlineEditableCell
                    :value="asAdItem(record).status"
                    type="select"
                    :options="statusOptions"
                    :sync-state="asAdItem(record).sync_state"
                    :sync-error="asAdItem(record).sync_error"
                    :editable="canManageItems"
                    @save="(val) => handleItemInline(asAdItem(record), 'status', val)"
                  />
                  <a-tag v-if="asAdItem(record).paused_by_guard" color="warning" class="guard-tag">
                    {{ t('ads.items.pausedByGuardTag') }}
                  </a-tag>
                </div>
              </template>

              <template v-else-if="column.key === 'bid'">
                <InlineEditableCell
                  :value="asAdItem(record).bid"
                  type="currency"
                  :currency="asAdItem(record).currency || activeCurrency"
                  :decimals="4"
                  :min="0.2"
                  :max="1000"
                  :sync-state="asAdItem(record).sync_state"
                  :sync-error="asAdItem(record).sync_error"
                  :editable="canManageItems"
                  @save="(val) => handleItemInline(asAdItem(record), 'bid', val)"
                />
              </template>

              <template v-else-if="column.key === 'sync_state'">
                <SyncStateBadge
                  :state="asAdItem(record).sync_state"
                  :error="asAdItem(record).sync_error"
                  :retrying="retryingItemIds.has(asAdItem(record).id)"
                  :disabled="!canManageItems"
                  @retry="handleRetryItem(asAdItem(record))"
                />
              </template>

              <template v-else-if="column.key === 'spend'">
                <MetricNumber
                  :value="asAdItem(record).metrics?.spend"
                  type="currency"
                  :currency="asAdItem(record).metrics?.currency || activeCurrency"
                  muted-zero
                />
              </template>

              <template v-else-if="column.key === 'sales'">
                <MetricNumber
                  :value="asAdItem(record).metrics?.sales"
                  type="currency"
                  :currency="asAdItem(record).metrics?.currency || activeCurrency"
                  :advertised-sales="asAdItem(record).metrics?.advertised_sales"
                  :other-sales="asAdItem(record).metrics?.other_sales"
                  muted-zero
                />
              </template>

              <template v-else-if="column.key === 'roas'">
                <MetricNumber
                  :value="asAdItem(record).metrics?.roas"
                  type="decimal"
                  :decimals="2"
                  suffix="x"
                  muted-zero
                />
              </template>

              <template v-else-if="column.key === 'actions'">
                <span v-permission="'ads.items.manage'">
                  <a-popconfirm
                    :title="t('common.confirmDelete', { name: asAdItem(record).sku })"
                    :ok-text="t('common.confirm')"
                    :cancel-text="t('common.cancel')"
                    @confirm="handleDeleteItem(asAdItem(record))"
                  >
                    <a-button
                      type="link"
                      size="small"
                      danger
                      :loading="deletingItemId === asAdItem(record).id"
                    >
                      <template #icon><DeleteOutlined /></template>
                    </a-button>
                  </a-popconfirm>
                </span>
              </template>
            </template>
          </ProTable>
        </a-tab-pane>

        <a-tab-pane key="negative_keywords" :tab="t('ads.adGroups.tabNegativeKeywords')">
          <ProTable
            table-key="ads-adgroup-negative-keywords"
            :columns="negColumns"
            :data-source="negList"
            :loading="negLoading"
            :exportable="false"
            :show-column-settings="false"
            :scroll-x="820"
            @refresh="loadGroupNegatives"
          >
            <template #actions>
              <a-button
                v-permission="'ads.negative_keywords.manage'"
                type="primary"
                size="small"
                @click="openAddNegDrawer"
              >
                <template #icon><PlusOutlined /></template>
                {{ t('ads.negativeKeywords.create') }}
              </a-button>
            </template>

            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'match_type'">
                <a-tag color="orange">
                  {{ t(`ads.negativeKeywords.matchTypes.${asNegative(record).match_type}`) }}
                </a-tag>
              </template>

              <template v-else-if="column.key === 'status'">
                <InlineEditableCell
                  :value="asNegative(record).status"
                  type="select"
                  :options="statusOptions"
                  :sync-state="asNegative(record).sync_state"
                  :sync-error="asNegative(record).sync_error"
                  :editable="canManageNegatives"
                  @save="(val) => handleNegativeInline(asNegative(record), val)"
                />
              </template>

              <template v-else-if="column.key === 'sync_state'">
                <SyncStateBadge
                  :state="asNegative(record).sync_state"
                  :error="asNegative(record).sync_error"
                  :retrying="retryingNegIds.has(asNegative(record).id)"
                  :disabled="!canManageNegatives"
                  @retry="handleRetryNegative(asNegative(record))"
                />
              </template>

              <template v-else-if="column.key === 'actions'">
                <span v-permission="'ads.negative_keywords.manage'">
                  <a-popconfirm
                    :title="t('common.confirmDelete', { name: asNegative(record).keyword_text })"
                    :ok-text="t('common.confirm')"
                    :cancel-text="t('common.cancel')"
                    @confirm="handleDeleteNegative(asNegative(record))"
                  >
                    <a-button
                      type="link"
                      size="small"
                      danger
                      :loading="deletingNegId === asNegative(record).id"
                    >
                      <template #icon><DeleteOutlined /></template>
                    </a-button>
                  </a-popconfirm>
                </span>
              </template>
            </template>
          </ProTable>
        </a-tab-pane>
      </a-tabs>
    </div>

    <a-drawer
      v-model:open="addItemDrawerOpen"
      :title="t('ads.items.create')"
      :width="500"
      :destroy-on-close="true"
    >
      <a-form ref="itemFormRef" layout="vertical" :model="itemForm" :rules="itemFormRules">
        <a-form-item :label="t('ads.items.selectProduct')" name="catalog_product_id">
          <a-select
            v-model:value="itemForm.catalog_product_id"
            :options="catalogOptions"
            show-search
            option-filter-prop="label"
            @change="handleSelectCatalogProduct"
          />
        </a-form-item>

        <div v-if="selectedCatalogProduct || checkingReadiness" class="readiness-preview-card">
          <div class="preview-header">
            <span>{{ t('ads.items.readiness') }}</span>
            <a-spin v-if="checkingReadiness" size="small" />
            <RetailReadinessBadge
              v-else
              :product="selectedCatalogProduct"
              :readiness="readinessVerdict"
            />
          </div>
          <a-alert
            v-if="readinessVerdict && (!readinessVerdict.retail_ready || !readinessVerdict.search_ingrid_eligible)"
            type="warning"
            show-icon
            :message="t('ads.items.readinessWarningNotice')"
          />
        </div>

        <a-form-item :label="t('ads.items.bid')">
          <a-input-number
            v-model:value="itemForm.bid"
            :min="0.2"
            :max="1000"
            :step="0.05"
            :precision="4"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item :label="t('ads.common.status')">
          <a-select v-model:value="itemForm.status" :options="statusOptions" />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="addItemDrawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'ads.items.manage'"
            type="primary"
            :loading="addingItem"
            @click="handleSubmitAddItem"
          >
            {{ t('common.save') }}
          </a-button>
        </div>
      </template>
    </a-drawer>

    <a-drawer
      v-model:open="addNegDrawerOpen"
      :title="t('ads.negativeKeywords.create')"
      :width="440"
      :destroy-on-close="true"
    >
      <a-form ref="negFormRef" layout="vertical" :model="negForm" :rules="negFormRules">
        <a-form-item :label="t('ads.negativeKeywords.keywordText')" name="keyword_text">
          <a-input
            v-model:value="negForm.keyword_text"
            :placeholder="t('ads.negativeKeywords.keywordPlaceholder')"
          />
        </a-form-item>

        <a-form-item :label="t('ads.negativeKeywords.matchType')">
          <a-select v-model:value="negForm.match_type" :options="negMatchOptions" />
        </a-form-item>

        <a-form-item :label="t('ads.common.status')">
          <a-select v-model:value="negForm.status" :options="statusOptions" />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="addNegDrawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'ads.negative_keywords.manage'"
            type="primary"
            :loading="addingNeg"
            @click="handleSubmitAddNegative"
          >
            {{ t('common.save') }}
          </a-button>
        </div>
      </template>
    </a-drawer>
  </a-drawer>
</template>

<style scoped>
.drilldown-body {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.group-summary-card {
  padding: 12px 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.summary-meta-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.summary-title-wrap {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.summary-name {
  font-size: 15px;
  font-weight: 700;
  color: var(--text-primary);
}

.summary-ext {
  font-size: 11px;
  color: var(--text-muted);
}

.summary-tags {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.summary-kpis-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
  gap: 10px;
}

.kpi-mini-box {
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.kpi-mini-label {
  font-size: 11px;
  color: var(--text-muted);
}

.item-title-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.item-name {
  font-weight: 600;
  color: var(--text-primary);
}

.item-meta {
  font-size: 11px;
  color: var(--text-muted);
}

.status-cell {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.guard-tag {
  margin: 0;
  font-size: 11px;
}

.readiness-preview-card {
  padding: 10px 12px;
  margin-bottom: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.preview-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.full-width-num {
  width: 100%;
}

.full-width-num :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
