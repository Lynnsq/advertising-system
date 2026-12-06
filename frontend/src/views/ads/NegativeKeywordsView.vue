<script setup lang="ts">
import { computed, h, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import type { Key, TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  DeleteOutlined,
  EditOutlined,
  PlusOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import {
  createNegativeKeyword,
  deleteNegativeKeyword,
  fetchAdGroups,
  fetchCampaigns,
  fetchNegativeKeywords,
  inlineUpdateNegativeKeyword,
  retryNegativeKeywordSync,
  updateNegativeKeyword,
} from '@/api/ads';
import { extractApiError, newIdempotencyKey } from '@/api/http';
import { fetchAdAccounts } from '@/api/settings';
import { createExportTask } from '@/api/tasks';
import InlineEditableCell from '@/components/ProTable/InlineEditableCell.vue';
import ProTable from '@/components/ProTable/ProTable.vue';
import SyncStateBadge from '@/components/ProTable/SyncStateBadge.vue';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem } from '@/types/phase1';
import type {
  AdCampaignItem,
  AdGroupItem,
  AdNegativeKeywordCreatePayload,
  AdNegativeKeywordItem,
  AdNegativeKeywordListQuery,
  AdNegativeKeywordUpdatePayload,
  BatchMutationResponse,
  ExportFormat,
  ProTableColumn,
  ProTablePaginationConfig,
} from '@/types/phase2';
import BatchActionModal from './components/BatchActionModal.vue';

const { t } = useI18n();
const router = useRouter();
const authStore = useAuthStore();

const loading = ref(false);
const exporting = ref(false);
const saving = ref(false);
const deletingId = ref<number | null>(null);
const retryingIds = ref<Set<number>>(new Set());

const negativeKeywords = ref<AdNegativeKeywordItem[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);
const campaigns = ref<AdCampaignItem[]>([]);
const adGroups = ref<AdGroupItem[]>([]);
const total = ref(0);
const selectedRowKeys = ref<Key[]>([]);

const drawerOpen = ref(false);
const editingRecord = ref<AdNegativeKeywordItem | null>(null);
const formRef = ref<FormInstance>();
const batchModalOpen = ref(false);

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('ads.negative_keywords.manage'));

const filters = reactive<{
  keyword: string;
  ad_account_id: number | undefined;
  campaign_id: number | undefined;
  ad_group_id: number | undefined;
  match_type: string | undefined;
  status: string | undefined;
  sync_state: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  ad_account_id: undefined,
  campaign_id: undefined,
  ad_group_id: undefined,
  match_type: undefined,
  status: undefined,
  sync_state: undefined,
  page: 1,
  per_page: 20,
});

const formState = reactive<{
  level: 'campaign' | 'ad_group';
  campaign_id: number | undefined;
  ad_group_id: number | undefined;
  keyword_text: string;
  match_type: string;
  status: string;
}>({
  level: 'campaign',
  campaign_id: undefined,
  ad_group_id: undefined,
  keyword_text: '',
  match_type: 'negative_exact',
  status: 'enabled',
});

const accountOptions = computed(() =>
  adAccounts.value.map((a) => ({ value: a.id, label: `${a.name} (${a.external_id})` })),
);

const campaignOptions = computed(() =>
  campaigns.value
    .filter((c) => !filters.ad_account_id || c.ad_account_id === filters.ad_account_id)
    .map((c) => ({ value: c.id, label: c.name })),
);

const filterAdGroupOptions = computed(() =>
  adGroups.value
    .filter((g) => !filters.campaign_id || g.campaign_id === filters.campaign_id)
    .map((g) => ({ value: g.id, label: g.name })),
);

const formCampaignOptions = computed(() => {
  const list = campaigns.value.map((c) => ({
    value: c.id,
    label: `${c.name} · ${c.ad_account_name || `#${c.ad_account_id}`}`,
  }));
  if (
    editingRecord.value &&
    !list.some((opt) => opt.value === editingRecord.value?.campaign_id)
  ) {
    list.unshift({
      value: editingRecord.value.campaign_id,
      label: editingRecord.value.campaign_name || `#${editingRecord.value.campaign_id}`,
    });
  }
  return list;
});

const formAdGroupOptions = computed(() =>
  adGroups.value
    .filter((g) => !formState.campaign_id || g.campaign_id === formState.campaign_id)
    .map((g) => ({ value: g.id, label: g.name })),
);

const levelOptions = computed(() => [
  { value: 'campaign', label: t('ads.negativeKeywords.campaignLevel') },
  { value: 'ad_group', label: t('ads.negativeKeywords.adGroupLevel') },
]);

const matchTypeOptions = computed(() => [
  { value: 'negative_exact', label: t('ads.negativeKeywords.matchTypes.negative_exact') },
  { value: 'negative_phrase', label: t('ads.negativeKeywords.matchTypes.negative_phrase') },
]);

const statusOptions = computed(() => [
  { value: 'enabled', label: t('ads.common.statuses.enabled') },
  { value: 'paused', label: t('ads.common.statuses.paused') },
]);

const syncStateOptions = computed(() => [
  { value: 'synced', label: t('proTable.syncStates.synced') },
  { value: 'pending', label: t('proTable.syncStates.pending') },
  { value: 'failed', label: t('proTable.syncStates.failed') },
]);

const formRules = computed<Record<string, Rule[]>>(() => ({
  campaign_id: [{ required: true, message: t('ads.common.campaign'), trigger: 'change' }],
  ad_group_id:
    formState.level === 'ad_group'
      ? [{ required: true, message: t('ads.common.adGroup'), trigger: 'change' }]
      : [],
  keyword_text: [
    { required: true, message: t('ads.negativeKeywords.keywordPlaceholder'), trigger: 'blur' },
  ],
  match_type: [
    { required: true, message: t('ads.negativeKeywords.matchType'), trigger: 'change' },
  ],
}));

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
}));

const selectedNumericIds = computed<number[]>(() =>
  selectedRowKeys.value.map((k) => Number(k)).filter((n) => Number.isFinite(n) && n > 0),
);

const columns = computed<Array<ProTableColumn<AdNegativeKeywordItem>>>(() => {
  const cols: Array<ProTableColumn<AdNegativeKeywordItem>> = [
    {
      key: 'keyword_text',
      title: t('ads.negativeKeywords.keywordText'),
      dataIndex: 'keyword_text',
      width: 220,
      fixed: 'left',
      hideable: false,
    },
    {
      key: 'match_type',
      title: t('ads.negativeKeywords.matchType'),
      dataIndex: 'match_type',
      width: 190,
    },
    {
      key: 'level',
      title: t('ads.negativeKeywords.level'),
      width: 150,
    },
    {
      key: 'ad_account_name',
      title: t('ads.common.adAccount'),
      dataIndex: 'ad_account_name',
      width: 175,
    },
    {
      key: 'campaign_name',
      title: t('ads.common.campaign'),
      dataIndex: 'campaign_name',
      width: 195,
    },
    {
      key: 'ad_group_name',
      title: t('ads.common.adGroup'),
      dataIndex: 'ad_group_name',
      width: 180,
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
      width: 165,
    },
  ];
  if (canManage.value) {
    cols.push({
      key: 'actions',
      title: t('common.actions'),
      width: 120,
      fixed: 'right',
      hideable: false,
    });
  }
  return cols;
});

function asNegative(record: unknown): AdNegativeKeywordItem {
  return record as AdNegativeKeywordItem;
}

function buildQueryParams(): AdNegativeKeywordListQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    keyword: filters.keyword.trim() || undefined,
    ad_account_id: filters.ad_account_id,
    campaign_id: filters.campaign_id,
    ad_group_id: filters.ad_group_id,
    match_type: filters.match_type,
    status: filters.status,
    sync_state: filters.sync_state,
  };
}

async function loadReferenceData(): Promise<void> {
  if (requiresTenantSelection.value) {
    return;
  }
  const tasks: Promise<void>[] = [];
  if (authStore.hasPermission('settings.ad_accounts.view')) {
    tasks.push(
      fetchAdAccounts({ per_page: 200 })
        .then((res) => {
          adAccounts.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (authStore.hasPermission('ads.campaigns.view')) {
    tasks.push(
      fetchCampaigns({ per_page: 200 })
        .then((res) => {
          campaigns.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  if (authStore.hasPermission('ads.ad_groups.view')) {
    tasks.push(
      fetchAdGroups({ per_page: 200 })
        .then((res) => {
          adGroups.value = res.items;
        })
        .catch(() => undefined),
    );
  }
  await Promise.allSettled(tasks);
}

async function loadNegativeKeywords(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchNegativeKeywords(buildQueryParams());
    negativeKeywords.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadNegativeKeywords();
}

function handleReset(): void {
  filters.keyword = '';
  filters.ad_account_id = undefined;
  filters.campaign_id = undefined;
  filters.ad_group_id = undefined;
  filters.match_type = undefined;
  filters.status = undefined;
  filters.sync_state = undefined;
  filters.page = 1;
  void loadNegativeKeywords();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadNegativeKeywords();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function replaceRow(updated: AdNegativeKeywordItem): void {
  const idx = negativeKeywords.value.findIndex((item) => item.id === updated.id);
  if (idx !== -1) {
    const next = [...negativeKeywords.value];
    next[idx] = { ...next[idx], ...updated };
    negativeKeywords.value = next;
  }
}

async function handleInlineStatus(
  record: AdNegativeKeywordItem,
  nextValue: string | number,
): Promise<void> {
  if (!canManage.value) {
    return;
  }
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
    replaceRow(updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.inlineEdit.saveSuccess'));
    }
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    if (apiErr.status === 429 || apiErr.code === 42901) {
      record.sync_state = 'failed';
      record.sync_error = apiErr.message || t('proTable.syncStates.syncErrorFallback');
      message.error(record.sync_error);
      void loadNegativeKeywords();
    } else {
      record.status = prevStatus;
      record.sync_state = prevSync;
      record.sync_error = prevErr;
      message.error(apiErr.message || t('common.requestFailed'));
    }
  }
}

async function handleRetry(record: AdNegativeKeywordItem): Promise<void> {
  if (!canManage.value || retryingIds.value.has(record.id)) {
    return;
  }
  retryingIds.value = new Set([...retryingIds.value, record.id]);
  record.sync_state = 'pending';
  try {
    const updated = await retryNegativeKeywordSync(record.id);
    replaceRow(updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('proTable.syncStates.retrySuccess'));
    }
  } catch (err: unknown) {
    record.sync_state = 'failed';
    record.sync_error = extractApiError(err).message || t('proTable.syncStates.syncErrorFallback');
    message.error(record.sync_error);
  } finally {
    const next = new Set(retryingIds.value);
    next.delete(record.id);
    retryingIds.value = next;
  }
}

function handleCampaignSelectChange(): void {
  formState.ad_group_id = undefined;
}

function openCreateDrawer(): void {
  editingRecord.value = null;
  formState.level = filters.ad_group_id ? 'ad_group' : 'campaign';
  formState.campaign_id = filters.campaign_id ?? campaigns.value[0]?.id;
  formState.ad_group_id = filters.ad_group_id;
  formState.keyword_text = '';
  formState.match_type = 'negative_exact';
  formState.status = 'enabled';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: AdNegativeKeywordItem): void {
  editingRecord.value = record;
  formState.level = record.ad_group_id ? 'ad_group' : 'campaign';
  formState.campaign_id = record.campaign_id;
  formState.ad_group_id = record.ad_group_id ?? undefined;
  formState.keyword_text = record.keyword_text;
  formState.match_type = record.match_type;
  formState.status = record.status;
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

async function handleSave(): Promise<void> {
  if (saving.value) {
    return;
  }
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }
  if (!formState.campaign_id) {
    return;
  }

  saving.value = true;
  try {
    if (editingRecord.value) {
      const payload: AdNegativeKeywordUpdatePayload = {
        keyword_text: formState.keyword_text.trim(),
        match_type: formState.match_type,
        status: formState.status,
      };
      const updated = await updateNegativeKeyword(editingRecord.value.id, payload);
      replaceRow(updated);
      message.success(t('common.updateSuccess'));
    } else {
      const payload: AdNegativeKeywordCreatePayload = {
        campaign_id: formState.campaign_id,
        ad_group_id: formState.level === 'ad_group' ? (formState.ad_group_id ?? null) : null,
        keyword_text: formState.keyword_text.trim(),
        match_type: formState.match_type,
        status: formState.status,
      };
      await createNegativeKeyword(payload);
      message.success(t('common.createSuccess'));
      await loadNegativeKeywords();
    }
    drawerOpen.value = false;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: AdNegativeKeywordItem): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteNegativeKeyword(record.id);
    message.success(t('common.deleteSuccess'));
    if (negativeKeywords.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadNegativeKeywords();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

async function handleBatchCompleted(_res: BatchMutationResponse): Promise<void> {
  selectedRowKeys.value = [];
  await loadNegativeKeywords();
}

async function handleExport(format: ExportFormat): Promise<void> {
  if (exporting.value) {
    return;
  }
  exporting.value = true;
  try {
    const query = buildQueryParams();
    const task = await createExportTask({
      dataset: 'negative_keywords',
      format,
      filters: {
        keyword: query.keyword,
        ad_account_id: query.ad_account_id,
        campaign_id: query.campaign_id,
        ad_group_id: query.ad_group_id,
        match_type: query.match_type,
        status: query.status,
        sync_state: query.sync_state,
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

onMounted(async () => {
  await loadReferenceData();
  await loadNegativeKeywords();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('ads.negativeKeywords.title') }}</h1>
        <p class="page-header-subtitle">{{ t('ads.negativeKeywords.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'ads.negative_keywords.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('ads.negativeKeywords.create') }}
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
        table-key="ads-negative-keywords"
        :columns="columns"
        :data-source="negativeKeywords"
        :loading="loading"
        :pagination="paginationConfig"
        :selectable="canManage"
        v-model:selected-row-keys="selectedRowKeys"
        :exporting="exporting"
        :scroll-x="1480"
        @refresh="loadNegativeKeywords"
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
            v-model:value="filters.ad_account_id"
            :options="accountOptions"
            :placeholder="t('ads.common.allAccounts')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.campaign_id"
            :options="campaignOptions"
            :placeholder="t('ads.common.campaign')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.ad_group_id"
            :options="filterAdGroupOptions"
            :placeholder="t('ads.common.adGroup')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.match_type"
            :options="matchTypeOptions"
            :placeholder="t('ads.negativeKeywords.matchType')"
            allow-clear
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.status"
            :options="statusOptions"
            :placeholder="t('ads.common.status')"
            allow-clear
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.sync_state"
            :options="syncStateOptions"
            :placeholder="t('ads.common.syncState')"
            allow-clear
            size="small"
            class="filter-select-sm"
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

        <template #batch-actions="{ selectedRowKeys: keys }">
          <a-button
            v-permission="'ads.negative_keywords.manage'"
            type="primary"
            size="small"
            :disabled="keys.length === 0"
            @click="batchModalOpen = true"
          >
            {{ t('ads.batch.title') }}
          </a-button>
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'keyword_text'">
            <div class="keyword-cell">
              <span class="keyword-main">{{ asNegative(record).keyword_text }}</span>
              <span class="keyword-ext mono-text">{{ asNegative(record).external_id }}</span>
            </div>
          </template>

          <template v-else-if="column.key === 'match_type'">
            <a-tag :color="asNegative(record).match_type === 'negative_exact' ? 'volcano' : 'orange'">
              {{ t(`ads.negativeKeywords.matchTypes.${asNegative(record).match_type}`) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'level'">
            <a-tag :color="asNegative(record).ad_group_id ? 'cyan' : 'purple'">
              {{
                asNegative(record).ad_group_id
                  ? t('ads.negativeKeywords.adGroupLevel')
                  : t('ads.negativeKeywords.campaignLevel')
              }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'ad_group_name'">
            <span>{{ asNegative(record).ad_group_name || '--' }}</span>
          </template>

          <template v-else-if="column.key === 'status'">
            <InlineEditableCell
              :value="asNegative(record).status"
              type="select"
              :options="statusOptions"
              :sync-state="asNegative(record).sync_state"
              :sync-error="asNegative(record).sync_error"
              :editable="canManage"
              @save="(val) => handleInlineStatus(asNegative(record), val)"
            />
          </template>

          <template v-else-if="column.key === 'sync_state'">
            <SyncStateBadge
              :state="asNegative(record).sync_state"
              :error="asNegative(record).sync_error"
              :retrying="retryingIds.has(asNegative(record).id)"
              :disabled="!canManage"
              @retry="handleRetry(asNegative(record))"
            />
          </template>

          <template v-else-if="column.key === 'actions'">
            <div v-permission="'ads.negative_keywords.manage'" class="row-actions">
              <a-button type="link" size="small" @click="openEditDrawer(asNegative(record))">
                <template #icon><EditOutlined /></template>
              </a-button>
              <a-popconfirm
                :title="t('common.confirmDelete', { name: asNegative(record).keyword_text })"
                :ok-text="t('common.confirm')"
                :cancel-text="t('common.cancel')"
                @confirm="handleDelete(asNegative(record))"
              >
                <a-button
                  type="link"
                  size="small"
                  danger
                  :loading="deletingId === asNegative(record).id"
                >
                  <template #icon><DeleteOutlined /></template>
                </a-button>
              </a-popconfirm>
            </div>
          </template>
        </template>
      </ProTable>
    </template>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editingRecord ? t('ads.negativeKeywords.edit') : t('ads.negativeKeywords.create')"
      :width="480"
      :destroy-on-close="true"
    >
      <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
        <a-form-item :label="t('ads.negativeKeywords.level')">
          <a-segmented
            v-model:value="formState.level"
            :options="levelOptions"
            :disabled="Boolean(editingRecord)"
          />
        </a-form-item>

        <a-form-item :label="t('ads.common.campaign')" name="campaign_id">
          <a-select
            v-model:value="formState.campaign_id"
            :options="formCampaignOptions"
            :disabled="Boolean(editingRecord)"
            show-search
            option-filter-prop="label"
            @change="handleCampaignSelectChange"
          />
        </a-form-item>

        <a-form-item
          v-if="formState.level === 'ad_group'"
          :label="t('ads.common.adGroup')"
          name="ad_group_id"
        >
          <a-select
            v-model:value="formState.ad_group_id"
            :options="formAdGroupOptions"
            :disabled="Boolean(editingRecord)"
            show-search
            option-filter-prop="label"
          />
        </a-form-item>

        <a-form-item :label="t('ads.negativeKeywords.keywordText')" name="keyword_text">
          <a-input
            v-model:value="formState.keyword_text"
            :placeholder="t('ads.negativeKeywords.keywordPlaceholder')"
          />
        </a-form-item>

        <a-form-item :label="t('ads.negativeKeywords.matchType')" name="match_type">
          <a-select v-model:value="formState.match_type" :options="matchTypeOptions" />
        </a-form-item>

        <a-form-item :label="t('ads.common.status')" name="status">
          <a-select v-model:value="formState.status" :options="statusOptions" />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'ads.negative_keywords.manage'"
            type="primary"
            :loading="saving"
            @click="handleSave"
          >
            {{ t('common.save') }}
          </a-button>
        </div>
      </template>
    </a-drawer>

    <BatchActionModal
      v-model:open="batchModalOpen"
      entity-type="negative_keywords"
      :selected-ids="selectedNumericIds"
      @completed="handleBatchCompleted"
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

.filter-select-sm {
  width: 120px;
}

.keyword-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.keyword-main {
  font-weight: 600;
  color: var(--text-primary);
}

.keyword-ext {
  font-size: 11px;
  color: var(--text-muted);
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
