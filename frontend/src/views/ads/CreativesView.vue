<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  AuditOutlined,
  BankOutlined,
  DeleteOutlined,
  EditOutlined,
  ExclamationCircleOutlined,
  EyeOutlined,
  PlusOutlined,
  SearchOutlined,
  SendOutlined,
} from '@ant-design/icons-vue';
import { fetchCampaigns } from '@/api/ads';
import { deleteCreative, fetchCreatives, submitCreative } from '@/api/creatives';
import { extractApiError } from '@/api/http';
import { fetchAdAccounts } from '@/api/settings';
import ProTable from '@/components/ProTable/ProTable.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem } from '@/types/phase1';
import type {
  AdCampaignItem,
  ProTableColumn,
  ProTablePaginationConfig,
} from '@/types/phase2';
import {
  CREATIVE_REVIEW_STATUSES,
  CREATIVE_TYPES,
  type AdCreativeItem,
  type AdCreativeQuery,
} from '@/types/phase4';
import { formatDateTime } from '@/utils/dayjs';
import { formatNumber } from '@/utils/decimal';
import CreativeFormDrawer from './components/CreativeFormDrawer.vue';
import CreativeReviewDrawer from './components/CreativeReviewDrawer.vue';

const { t, te } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const deletingId = ref<number | null>(null);
const submittingIds = ref<Set<number>>(new Set());

const creatives = ref<AdCreativeItem[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);
const campaigns = ref<AdCampaignItem[]>([]);
const total = ref(0);

const formDrawerOpen = ref(false);
const editingCreative = ref<AdCreativeItem | null>(null);
const reviewDrawerOpen = ref(false);
const reviewingCreative = ref<AdCreativeItem | null>(null);

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('ads.creatives.manage'));

const filters = reactive<{
  keyword: string;
  ad_account_id: number | undefined;
  creative_type: string | undefined;
  review_status: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  ad_account_id: undefined,
  creative_type: undefined,
  review_status: undefined,
  page: 1,
  per_page: 20,
});

const accountOptions = computed(() =>
  adAccounts.value.map((acc) => ({
    value: acc.id,
    label: `${acc.name} (${acc.external_id} · ${acc.marketplace})`,
  })),
);

const creativeTypeOptions = computed(() =>
  CREATIVE_TYPES.map((type) => ({
    value: type,
    label: te(`creatives.types.${type}`) ? t(`creatives.types.${type}`) : type,
  })),
);

const reviewStatusOptions = computed(() =>
  CREATIVE_REVIEW_STATUSES.map((status) => ({
    value: status,
    label: te(`creatives.statuses.${status}`) ? t(`creatives.statuses.${status}`) : status,
  })),
);

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
}));

const columns = computed<Array<ProTableColumn<AdCreativeItem>>>(() => [
  {
    key: 'name',
    title: t('creatives.fields.name'),
    dataIndex: 'name',
    width: 260,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'creative_type',
    title: t('creatives.fields.creativeType'),
    dataIndex: 'creative_type',
    width: 195,
  },
  {
    key: 'ad_account_name',
    title: `${t('creatives.fields.adAccount')} / ${t('ads.common.campaign')}`,
    width: 215,
  },
  {
    key: 'specs',
    title: t('creatives.fields.mediaMeta'),
    width: 225,
    isNumeric: true,
  },
  {
    key: 'review_status',
    title: t('creatives.fields.reviewStatus'),
    dataIndex: 'review_status',
    width: 215,
  },
  {
    key: 'submitted_at',
    title: t('creatives.fields.submittedAt'),
    dataIndex: 'submitted_at',
    width: 165,
  },
  {
    key: 'reviewed_at',
    title: t('creatives.fields.reviewedAt'),
    dataIndex: 'reviewed_at',
    width: 165,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 260,
    fixed: 'right',
    hideable: false,
  },
]);

function asCreative(record: unknown): AdCreativeItem {
  return record as AdCreativeItem;
}

function buildQueryParams(): AdCreativeQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    keyword: filters.keyword.trim() || undefined,
    ad_account_id: filters.ad_account_id,
    creative_type: filters.creative_type,
    review_status: filters.review_status,
  };
}

async function loadReferenceData(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  const tasks: Promise<void>[] = [];
  if (authStore.hasPermission('settings.ad_accounts.view')) {
    tasks.push(
      fetchAdAccounts({ per_page: 100 })
        .then((res) => {
          adAccounts.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (authStore.hasPermission('ads.campaigns.view')) {
    tasks.push(
      fetchCampaigns({ per_page: 100 })
        .then((res) => {
          campaigns.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  await Promise.allSettled(tasks);
}

async function loadCreatives(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchCreatives(buildQueryParams());
    creatives.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadCreatives();
}

function handleReset(): void {
  filters.keyword = '';
  filters.ad_account_id = undefined;
  filters.creative_type = undefined;
  filters.review_status = undefined;
  filters.page = 1;
  void loadCreatives();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadCreatives();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function replaceRow(updated: AdCreativeItem): void {
  const idx = creatives.value.findIndex((item) => item.id === updated.id);
  if (idx !== -1) {
    const next = [...creatives.value];
    next[idx] = updated;
    creatives.value = next;
  } else {
    void loadCreatives();
  }
}

function openCreateDrawer(): void {
  editingCreative.value = null;
  formDrawerOpen.value = true;
}

function openEditDrawer(record: AdCreativeItem): void {
  editingCreative.value = record;
  formDrawerOpen.value = true;
}

function openReviewDrawer(record: AdCreativeItem): void {
  reviewingCreative.value = record;
  reviewDrawerOpen.value = true;
}

function handleSaved(saved: AdCreativeItem): void {
  replaceRow(saved);
}

function handleReviewed(updated: AdCreativeItem): void {
  replaceRow(updated);
}

async function handleSubmitCreative(record: AdCreativeItem): Promise<void> {
  if (!canManage.value || submittingIds.value.has(record.id)) {
    return;
  }
  submittingIds.value = new Set([...submittingIds.value, record.id]);
  try {
    const updated = await submitCreative(record.id);
    replaceRow(updated);
    message.success(t('creatives.actions.submitSuccess'));
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    const next = new Set(submittingIds.value);
    next.delete(record.id);
    submittingIds.value = next;
  }
}

async function handleDelete(record: AdCreativeItem): Promise<void> {
  if (!canManage.value || deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteCreative(record.id);
    message.success(t('common.deleteSuccess'));
    if (creatives.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadCreatives();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

function creativeTypeColor(type: string): string {
  switch (type) {
    case 'sb_banner':
      return 'purple';
    case 'sv_video':
      return 'cyan';
    case 'dss_display':
      return 'geekblue';
    default:
      return 'default';
  }
}

function reviewStatusColor(status: string): string {
  switch (status) {
    case 'approved':
      return 'success';
    case 'pending_review':
      return 'processing';
    case 'rejected':
      return 'error';
    case 'draft':
    default:
      return 'default';
  }
}

function resolveTypeLabel(type: string): string {
  const key = `creatives.types.${type}`;
  return te(key) ? t(key) : type;
}

function resolveStatusLabel(status: string): string {
  const key = `creatives.statuses.${status}`;
  return te(key) ? t(key) : status;
}

function isSpecValid(item: AdCreativeItem): boolean {
  if (typeof item.spec_valid === 'boolean') {
    return item.spec_valid;
  }
  if (typeof item.media_meta?.spec_passed === 'boolean') {
    return item.media_meta.spec_passed;
  }
  if (Array.isArray(item.spec_checks) && item.spec_checks.length > 0) {
    return item.spec_checks.every((chk) => chk.passed);
  }
  return false;
}

function formatResolution(item: AdCreativeItem): string | null {
  const w = item.media_meta?.width;
  const h = item.media_meta?.height;
  if (w && h) {
    return `${w} × ${h}`;
  }
  return null;
}

function formatFileSize(item: AdCreativeItem): string | null {
  const rawKb = item.media_meta?.file_size_kb;
  if (rawKb === null || rawKb === undefined) {
    return null;
  }
  const kb = Number(rawKb);
  if (!Number.isFinite(kb)) {
    return null;
  }
  return `${formatNumber(kb)} KB`;
}

function canEditRow(item: AdCreativeItem): boolean {
  return item.review_status === 'draft' || item.review_status === 'rejected';
}

function canDeleteRow(item: AdCreativeItem): boolean {
  return item.review_status === 'draft' || item.review_status === 'rejected';
}

function submitConfirmText(item: AdCreativeItem): string {
  const base = t('creatives.actions.submitConfirm', { name: item.name });
  if (!isSpecValid(item)) {
    return `${t('creatives.specs.hasFailures')} · ${base}`;
  }
  return base;
}

onMounted(async () => {
  await loadReferenceData();
  await loadCreatives();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('creatives.title') }}</h1>
        <p class="page-header-subtitle">{{ t('creatives.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'ads.creatives.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('creatives.create') }}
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
        table-key="ads-creatives"
        :columns="columns"
        :data-source="creatives"
        :loading="loading"
        :pagination="paginationConfig"
        :exportable="false"
        :scroll-x="1660"
        @refresh="loadCreatives"
        @page-change="handlePageChange"
        @change="handleTableChange"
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
            v-model:value="filters.ad_account_id"
            :options="accountOptions"
            :placeholder="t('ads.common.allAccounts')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select-lg"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.creative_type"
            :options="creativeTypeOptions"
            :placeholder="t('creatives.fields.creativeType')"
            allow-clear
            size="small"
            class="filter-select-lg"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.review_status"
            :options="reviewStatusOptions"
            :placeholder="t('creatives.fields.reviewStatus')"
            allow-clear
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-button type="primary" size="small" @click="handleSearch">
            <template #icon><SearchOutlined /></template>
            {{ t('common.search') }}
          </a-button>
          <a-button size="small" @click="handleReset">
            {{ t('common.reset') }}
          </a-button>
        </template>

        <template #emptyText>
          <a-empty :description="t('creatives.empty')" />
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <div class="creative-name-cell">
              <button
                type="button"
                class="entity-link-btn"
                @click="openReviewDrawer(asCreative(record))"
              >
                {{ asCreative(record).name }}
              </button>
              <span v-if="asCreative(record).brand_name" class="creative-brand">
                {{ asCreative(record).brand_name }}
              </span>
              <span
                v-if="asCreative(record).headline"
                class="creative-headline"
                :title="asCreative(record).headline || undefined"
              >
                {{ asCreative(record).headline }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'creative_type'">
            <a-tag :color="creativeTypeColor(asCreative(record).creative_type)" class="mini-tag">
              {{ resolveTypeLabel(asCreative(record).creative_type) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'ad_account_name'">
            <div class="account-cell">
              <span class="account-name">
                {{ asCreative(record).ad_account_name || `#${asCreative(record).ad_account_id}` }}
              </span>
              <span class="campaign-sub">
                {{
                  asCreative(record).campaign_name ||
                  (asCreative(record).campaign_id ? `#${asCreative(record).campaign_id}` : '--')
                }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'specs'">
            <div class="specs-cell tabular-nums">
              <div class="spec-line">
                <span v-if="formatResolution(asCreative(record))">
                  {{ formatResolution(asCreative(record)) }}
                </span>
                <span v-else>--</span>
                <span
                  v-if="
                    asCreative(record).creative_type === 'sv_video' &&
                    asCreative(record).media_meta?.duration_sec !== null &&
                    asCreative(record).media_meta?.duration_sec !== undefined
                  "
                  class="spec-sep"
                >
                  · {{ asCreative(record).media_meta?.duration_sec }}s
                </span>
                <span v-if="formatFileSize(asCreative(record))" class="spec-sep">
                  · {{ formatFileSize(asCreative(record)) }}
                </span>
              </div>
              <div class="spec-tags">
                <a-tag
                  v-if="asCreative(record).media_meta?.format"
                  class="mini-tag mono-text"
                >
                  {{ String(asCreative(record).media_meta?.format).toUpperCase() }}
                </a-tag>
                <a-tag
                  :color="isSpecValid(asCreative(record)) ? 'success' : 'error'"
                  class="mini-tag"
                >
                  {{
                    isSpecValid(asCreative(record))
                      ? t('creatives.specs.passed')
                      : t('creatives.specs.failed')
                  }}
                </a-tag>
              </div>
            </div>
          </template>

          <template v-else-if="column.key === 'review_status'">
            <div class="status-cell">
              <a-tag :color="reviewStatusColor(asCreative(record).review_status)" class="mini-tag">
                {{ resolveStatusLabel(asCreative(record).review_status) }}
              </a-tag>

              <a-tooltip
                v-if="asCreative(record).rejection_reason"
                :title="asCreative(record).rejection_reason || undefined"
              >
                <span class="rejection-snippet">
                  <ExclamationCircleOutlined class="rejection-icon" />
                  {{ asCreative(record).rejection_reason }}
                </span>
              </a-tooltip>
            </div>
          </template>

          <template v-else-if="column.key === 'submitted_at'">
            <span class="tabular-nums time-text">
              {{ formatDateTime(asCreative(record).submitted_at, appStore.timezone) }}
            </span>
          </template>

          <template v-else-if="column.key === 'reviewed_at'">
            <span class="tabular-nums time-text">
              {{ formatDateTime(asCreative(record).reviewed_at, appStore.timezone) }}
            </span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <a-button
                v-if="asCreative(record).review_status === 'pending_review' && canManage"
                v-permission="'ads.creatives.manage'"
                type="link"
                size="small"
                @click="openReviewDrawer(asCreative(record))"
              >
                <template #icon><AuditOutlined /></template>
                {{ t('creatives.actions.mockReview') }}
              </a-button>

              <a-tooltip v-else :title="t('common.detail')">
                <a-button
                  type="link"
                  size="small"
                  @click="openReviewDrawer(asCreative(record))"
                >
                  <template #icon><EyeOutlined /></template>
                </a-button>
              </a-tooltip>

              <span v-permission="'ads.creatives.manage'" class="row-actions">
                <a-button
                  v-if="canEditRow(asCreative(record))"
                  type="link"
                  size="small"
                  @click="openEditDrawer(asCreative(record))"
                >
                  <template #icon><EditOutlined /></template>
                  {{
                    asCreative(record).review_status === 'rejected'
                      ? t('creatives.actions.resubmit')
                      : t('common.edit')
                  }}
                </a-button>

                <a-popconfirm
                  v-if="asCreative(record).review_status === 'draft'"
                  :title="submitConfirmText(asCreative(record))"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  @confirm="handleSubmitCreative(asCreative(record))"
                >
                  <a-button
                    type="link"
                    size="small"
                    :loading="submittingIds.has(asCreative(record).id)"
                  >
                    <template #icon><SendOutlined /></template>
                    {{ t('creatives.actions.submit') }}
                  </a-button>
                </a-popconfirm>

                <a-popconfirm
                  v-if="canDeleteRow(asCreative(record))"
                  :title="t('common.confirmDelete', { name: asCreative(record).name })"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  @confirm="handleDelete(asCreative(record))"
                >
                  <a-button
                    type="link"
                    size="small"
                    danger
                    :loading="deletingId === asCreative(record).id"
                  >
                    <template #icon><DeleteOutlined /></template>
                  </a-button>
                </a-popconfirm>
              </span>
            </div>
          </template>
        </template>
      </ProTable>
    </template>

    <CreativeFormDrawer
      v-model:open="formDrawerOpen"
      :creative="editingCreative"
      :ad-accounts="adAccounts"
      :campaigns="campaigns"
      :default-ad-account-id="filters.ad_account_id"
      @saved="handleSaved"
    />

    <CreativeReviewDrawer
      v-model:open="reviewDrawerOpen"
      :creative="reviewingCreative"
      @reviewed="handleReviewed"
      @request-edit="openEditDrawer"
    />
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

.filter-select {
  width: 165px;
}

.filter-select-lg {
  width: 215px;
}

.creative-name-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.entity-link-btn {
  padding: 0;
  border: none;
  background: transparent;
  text-align: left;
  font-weight: 600;
  color: var(--accent-primary);
  cursor: pointer;
}

.entity-link-btn:hover {
  text-decoration: underline;
}

.creative-brand {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
}

.creative-headline {
  font-size: 11px;
  color: var(--text-muted);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.account-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.account-name {
  font-size: 12px;
  font-weight: 500;
  color: var(--text-primary);
}

.campaign-sub {
  font-size: 11px;
  color: var(--text-muted);
}

.specs-cell {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
  width: 100%;
}

.spec-line {
  font-size: 12px;
  font-weight: 500;
  color: var(--text-primary);
  white-space: nowrap;
}

.spec-sep {
  color: var(--text-secondary);
}

.spec-tags {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
}

.status-cell {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  min-width: 0;
}

.rejection-snippet {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 195px;
  font-size: 11px;
  color: var(--status-danger);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  cursor: help;
}

.rejection-icon {
  flex-shrink: 0;
}

.mini-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
}

.time-text {
  font-size: 12px;
  color: var(--text-secondary);
}

.row-actions {
  display: inline-flex;
  align-items: center;
  gap: 2px;
}
</style>
