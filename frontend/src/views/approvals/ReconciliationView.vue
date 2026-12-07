<script setup lang="ts">
import { computed, h, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import {
  Button,
  message,
  notification,
  type TableColumnsType,
  type TablePaginationConfig,
} from 'ant-design-vue';
import {
  ArrowRightOutlined,
  BankOutlined,
  EyeOutlined,
  PlayCircleOutlined,
  ReloadOutlined,
  SyncOutlined,
} from '@ant-design/icons-vue';
import {
  fetchReconciliationLogDetail,
  fetchReconciliationLogs,
  runReconciliation,
} from '@/api/approvals';
import { extractApiError, newIdempotencyKey } from '@/api/http';
import { fetchAdAccounts } from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem } from '@/types/phase1';
import type {
  ReconciliationConflictItem,
  ReconciliationLogItem,
  ReconciliationLogQuery,
  ReconciliationSyncMode,
} from '@/types/phase5';
import { formatDateTime } from '@/utils/dayjs';

const { t, te } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const requiresTenantContext = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);

const loading = ref(false);
const running = ref(false);
const adAccounts = ref<AdAccountItem[]>([]);
const logs = ref<ReconciliationLogItem[]>([]);

const pagination = reactive({
  current: 1,
  pageSize: 20,
  total: 0,
});

const triggerForm = reactive<{
  ad_account_id: number | undefined;
  sync_mode: ReconciliationSyncMode;
  async: boolean;
}>({
  ad_account_id: undefined,
  sync_mode: 'incremental',
  async: false,
});

const logFilters = reactive<{
  ad_account_id: number | undefined;
  sync_mode: ReconciliationSyncMode | undefined;
  status: string | undefined;
}>({
  ad_account_id: undefined,
  sync_mode: undefined,
  status: undefined,
});

const lastAsyncTaskId = ref<number | null>(null);
const lastSyncSummary = ref<{
  accounts_count: number;
  external_changes_count: number;
  overwritten_count: number;
} | null>(null);

// Conflict drawer state
const conflictsDrawerOpen = ref(false);
const detailLoading = ref(false);
const detailLog = ref<ReconciliationLogItem | null>(null);

const accountMap = computed<Record<number, AdAccountItem>>(() => {
  const map: Record<number, AdAccountItem> = {};
  for (const acc of adAccounts.value) {
    map[acc.id] = acc;
  }
  return map;
});

const accountSelectOptions = computed(() =>
  adAccounts.value.map((acc) => ({
    value: acc.id,
    label: `${acc.external_id} · ${acc.name} (${acc.account_type === '1p_supplier' ? '1P' : '3P'} · ${acc.marketplace})`,
  })),
);

const syncModeOptions = computed(() => [
  { value: 'incremental', label: t('reconciliation.syncModes.incremental') },
  { value: 'full', label: t('reconciliation.syncModes.full') },
]);

const logStatusOptions = computed(() => [
  { value: 'completed', label: t('reconciliation.statuses.completed') },
  { value: 'running', label: t('reconciliation.statuses.running') },
  { value: 'failed', label: t('reconciliation.statuses.failed') },
]);

const tablePagination = computed<TablePaginationConfig>(() => ({
  current: pagination.current,
  pageSize: pagination.pageSize,
  total: pagination.total,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (total: number) => t('common.total', { total }),
}));

const columns = computed<TableColumnsType<ReconciliationLogItem>>(() => [
  {
    title: t('reconciliation.columns.id'),
    dataIndex: 'id',
    key: 'id',
    width: 90,
    align: 'right',
    className: 'num-col tabular-nums',
    fixed: 'left',
  },
  {
    title: t('reconciliation.columns.adAccount'),
    key: 'ad_account',
    width: 230,
  },
  {
    title: t('reconciliation.columns.syncMode'),
    dataIndex: 'sync_mode',
    key: 'sync_mode',
    width: 170,
  },
  {
    title: t('reconciliation.columns.externalChangesCount'),
    dataIndex: 'external_changes_count',
    key: 'external_changes_count',
    width: 135,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    title: t('reconciliation.columns.overwrittenCount'),
    dataIndex: 'overwritten_count',
    key: 'overwritten_count',
    width: 130,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    title: t('reconciliation.columns.status'),
    dataIndex: 'status',
    key: 'status',
    width: 115,
  },
  {
    title: t('reconciliation.columns.startedAt'),
    dataIndex: 'started_at',
    key: 'started_at',
    width: 170,
  },
  {
    title: t('reconciliation.columns.finishedAt'),
    dataIndex: 'finished_at',
    key: 'finished_at',
    width: 170,
  },
  {
    title: t('common.actions'),
    key: 'actions',
    width: 175,
    fixed: 'right',
  },
]);

const conflictColumns = computed<TableColumnsType<ReconciliationConflictItem>>(() => [
  {
    title: t('reconciliation.conflicts.entityType'),
    dataIndex: 'entity_type',
    key: 'entity_type',
    width: 135,
  },
  {
    title: `${t('reconciliation.conflicts.entityName')} / ${t('reconciliation.conflicts.externalId')}`,
    key: 'entity',
    width: 210,
  },
  {
    title: t('reconciliation.conflicts.field'),
    dataIndex: 'field',
    key: 'field',
    width: 145,
  },
  {
    title: t('reconciliation.conflicts.localValue'),
    dataIndex: 'local_value',
    key: 'local_value',
    width: 120,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    title: t('reconciliation.conflicts.externalValue'),
    dataIndex: 'external_value',
    key: 'external_value',
    width: 140,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    title: t('reconciliation.conflicts.externalUpdatedAt'),
    dataIndex: 'external_updated_at',
    key: 'external_updated_at',
    width: 165,
  },
  {
    title: t('reconciliation.conflicts.resolution'),
    dataIndex: 'resolution',
    key: 'resolution',
    width: 195,
  },
]);

function asLog(record: unknown): ReconciliationLogItem {
  return record as ReconciliationLogItem;
}

function asConflict(record: unknown): ReconciliationConflictItem {
  return record as ReconciliationConflictItem;
}

function getSyncModeColor(mode: string): string {
  return mode === 'full' ? 'purple' : 'blue';
}

function getSyncModeLabel(mode: string): string {
  const key = `reconciliation.syncModes.${mode}`;
  return te(key) ? t(key) : mode;
}

function getStatusColor(status: string): string {
  switch (status) {
    case 'completed':
      return 'success';
    case 'running':
      return 'processing';
    case 'failed':
      return 'error';
    default:
      return 'default';
  }
}

function getStatusLabel(status: string): string {
  const key = `reconciliation.statuses.${status}`;
  return te(key) ? t(key) : status;
}

function getEntityTypeLabel(entityType: string): string {
  const key = `reconciliation.entityTypes.${entityType}`;
  return te(key) ? t(key) : entityType;
}

function getFieldLabel(field: string): string {
  const key = `reconciliation.fieldsMap.${field}`;
  return te(key) ? t(key) : field;
}

function getResolutionLabel(resolution: string | undefined): string {
  if (!resolution) {
    return t('reconciliation.conflicts.resolutions.external_overwrote_local');
  }
  const key = `reconciliation.conflicts.resolutions.${resolution}`;
  return te(key) ? t(key) : resolution;
}

function formatConflictValue(value: unknown): string {
  if (value === null || value === undefined || value === '') {
    return '--';
  }
  if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
    return String(value);
  }
  try {
    return JSON.stringify(value);
  } catch {
    return String(value);
  }
}

function resolveAdAccountDisplay(record: ReconciliationLogItem): {
  name: string;
  externalId: string | null;
} {
  const cached = accountMap.value[record.ad_account_id];
  return {
    name: record.ad_account_name || cached?.name || `Ad Account #${record.ad_account_id}`,
    externalId: record.ad_account_external_id || cached?.external_id || null,
  };
}

async function loadAdAccounts(): Promise<void> {
  if (requiresTenantContext.value) {
    adAccounts.value = [];
    return;
  }
  if (!authStore.hasPermission('settings.ad_accounts.view')) {
    return;
  }
  try {
    const res = await fetchAdAccounts({ per_page: 200 });
    adAccounts.value = res.items;
  } catch {
    // Non-fatal if user lacks ad-accounts listing permission
  }
}

function buildLogQuery(): ReconciliationLogQuery {
  const query: ReconciliationLogQuery = {
    page: pagination.current,
    per_page: pagination.pageSize,
  };
  if (logFilters.ad_account_id) {
    query.ad_account_id = logFilters.ad_account_id;
  }
  if (logFilters.sync_mode) {
    query.sync_mode = logFilters.sync_mode;
  }
  if (logFilters.status) {
    query.status = logFilters.status;
  }
  return query;
}

async function loadLogs(): Promise<void> {
  if (requiresTenantContext.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchReconciliationLogs(buildLogQuery());
    logs.value = res.items;
    pagination.total = res.pagination.total;
    pagination.current = res.pagination.current_page;
    pagination.pageSize = res.pagination.per_page;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleLogFilterChange(): void {
  pagination.current = 1;
  void loadLogs();
}

function handleResetFilters(): void {
  logFilters.ad_account_id = undefined;
  logFilters.sync_mode = undefined;
  logFilters.status = undefined;
  pagination.current = 1;
  void loadLogs();
}

function handleTableChange(pag: TablePaginationConfig): void {
  pagination.current = pag.current ?? 1;
  pagination.pageSize = pag.pageSize ?? 20;
  void loadLogs();
}

function goToTasks(): void {
  void router.push('/tasks');
}

async function handleRunReconciliation(): Promise<void> {
  if (requiresTenantContext.value || running.value) {
    return;
  }
  running.value = true;
  try {
    const res = await runReconciliation(
      {
        sync_mode: triggerForm.sync_mode,
        ad_account_id: triggerForm.ad_account_id,
        async: triggerForm.async,
      },
      { idempotencyKey: newIdempotencyKey() },
    );

    if (res.mode === 'async') {
      const taskId = res.task_id ?? res.task?.id ?? 0;
      lastAsyncTaskId.value = taskId > 0 ? taskId : null;
      lastSyncSummary.value = null;

      notification.info({
        message: t('reconciliation.trigger.title'),
        description: t('reconciliation.trigger.asyncQueued', { taskId }),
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
      await loadLogs();
    } else {
      const summary = res.summary ?? {
        accounts_count: res.logs?.length ?? 0,
        external_changes_count: 0,
        overwritten_count: 0,
      };
      lastAsyncTaskId.value = null;
      lastSyncSummary.value = summary;

      message.success(
        t('reconciliation.trigger.syncSuccess', {
          accounts: summary.accounts_count,
          changes: summary.external_changes_count,
          overwritten: summary.overwritten_count,
        }),
      );
      pagination.current = 1;
      await loadLogs();
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    running.value = false;
  }
}

async function openConflictsDrawer(record: ReconciliationLogItem): Promise<void> {
  detailLog.value = { ...record };
  conflictsDrawerOpen.value = true;
  detailLoading.value = true;
  try {
    const fresh = await fetchReconciliationLogDetail(record.id);
    if (detailLog.value?.id === record.id) {
      detailLog.value = fresh;
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    detailLoading.value = false;
  }
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

watch(
  () => [authStore.contextVersion, requiresTenantContext.value] as const,
  ([, needsTenant]) => {
    if (!needsTenant) {
      lastAsyncTaskId.value = null;
      lastSyncSummary.value = null;
      pagination.current = 1;
      void loadAdAccounts();
      void loadLogs();
    } else {
      adAccounts.value = [];
      logs.value = [];
      pagination.total = 0;
    }
  },
);

onMounted(() => {
  if (!requiresTenantContext.value) {
    void loadAdAccounts();
    void loadLogs();
  }
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">
          <SyncOutlined class="header-title-icon" />
          {{ t('reconciliation.title') }}
        </h1>
        <p class="page-header-subtitle">{{ t('reconciliation.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button
          size="small"
          :loading="loading"
          :disabled="requiresTenantContext"
          @click="loadLogs"
        >
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
      </div>
    </div>

    <div v-if="requiresTenantContext" class="b2b-card tenant-required-card">
      <a-alert
        type="warning"
        show-icon
        :message="t('layout.tenantSwitcher')"
        :description="
          isZh
            ? '当前处于平台全局视角，请先选择一个租户工作区以触发双边对账并查看冲突明细。'
            : 'Select an active tenant workspace below to run bilateral reconciliation and inspect conflict logs.'
        "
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
      <a-alert
        type="info"
        show-icon
        :message="t('reconciliation.policyNote.title')"
        :description="t('reconciliation.policyNote.description')"
      />

      <!-- Top Trigger Control Toolbar -->
      <div class="b2b-card trigger-toolbar">
        <div class="trigger-header">
          <span class="trigger-title">{{ t('reconciliation.trigger.title') }}</span>
          <span class="trigger-subtitle">{{ t('reconciliation.trigger.subtitle') }}</span>
        </div>

        <div class="trigger-controls-row">
          <div class="control-item control-account">
            <label class="control-label">{{ t('reconciliation.trigger.adAccount') }}</label>
            <a-select
              v-model:value="triggerForm.ad_account_id"
              :options="accountSelectOptions"
              :placeholder="t('reconciliation.trigger.allActiveAccounts')"
              allow-clear
              show-search
              option-filter-prop="label"
              size="small"
              style="width: 100%"
            />
          </div>

          <div class="control-item control-mode">
            <label class="control-label">{{ t('reconciliation.trigger.syncMode') }}</label>
            <a-radio-group
              v-model:value="triggerForm.sync_mode"
              size="small"
              button-style="solid"
            >
              <a-radio-button value="incremental">
                {{ t('reconciliation.syncModes.incremental') }}
              </a-radio-button>
              <a-radio-button value="full">
                {{ t('reconciliation.syncModes.full') }}
              </a-radio-button>
            </a-radio-group>
          </div>

          <div class="control-item control-async">
            <label class="control-label">{{ t('reconciliation.trigger.asyncMode') }}</label>
            <div class="async-switch-row">
              <a-tooltip :title="t('reconciliation.trigger.asyncHint')">
                <a-switch v-model:checked="triggerForm.async" size="small" />
              </a-tooltip>
              <span class="async-hint-text">
                {{ triggerForm.async ? t('common.enabled') : t('common.disabled') }}
              </span>
            </div>
          </div>

          <div class="control-action">
            <span v-permission="'reconciliation.run'">
              <a-button
                type="primary"
                size="small"
                :loading="running"
                @click="handleRunReconciliation"
              >
                <template #icon><PlayCircleOutlined /></template>
                {{
                  running
                    ? t('reconciliation.trigger.running')
                    : t('reconciliation.trigger.button')
                }}
              </a-button>
            </span>
          </div>
        </div>

        <div class="sync-mode-hint">
          {{ t(`reconciliation.syncModeDescriptions.${triggerForm.sync_mode}`) }}
        </div>
      </div>

      <!-- Async / Sync Result Banner -->
      <a-alert
        v-if="lastAsyncTaskId !== null"
        type="info"
        show-icon
        closable
        :message="t('reconciliation.trigger.asyncQueued', { taskId: lastAsyncTaskId })"
        @close="lastAsyncTaskId = null"
      >
        <template #action>
          <a-button type="link" size="small" @click="goToTasks">
            {{ t('menu.asyncTasks') }} (#{{ lastAsyncTaskId }})
          </a-button>
        </template>
      </a-alert>

      <a-alert
        v-else-if="lastSyncSummary !== null"
        type="success"
        show-icon
        closable
        :message="t('reconciliation.trigger.summaryNotice')"
        :description="
          t('reconciliation.trigger.syncSuccess', {
            accounts: lastSyncSummary.accounts_count,
            changes: lastSyncSummary.external_changes_count,
            overwritten: lastSyncSummary.overwritten_count,
          })
        "
        @close="lastSyncSummary = null"
      />

      <!-- Logs Filter Toolbar -->
      <div class="b2b-card filter-toolbar">
        <div class="filter-left">
          <a-select
            v-model:value="logFilters.ad_account_id"
            :options="accountSelectOptions"
            :placeholder="t('reconciliation.columns.adAccount')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-account"
            @change="handleLogFilterChange"
          />

          <a-select
            v-model:value="logFilters.sync_mode"
            :options="syncModeOptions"
            :placeholder="t('reconciliation.columns.syncMode')"
            allow-clear
            size="small"
            class="filter-select"
            @change="handleLogFilterChange"
          />

          <a-select
            v-model:value="logFilters.status"
            :options="logStatusOptions"
            :placeholder="t('reconciliation.columns.status')"
            allow-clear
            size="small"
            class="filter-select-sm"
            @change="handleLogFilterChange"
          />

          <a-button size="small" @click="handleResetFilters">
            {{ t('common.reset') }}
          </a-button>
        </div>
      </div>

      <!-- Reconciliation Logs Table -->
      <div class="b2b-card table-card">
        <a-table
          size="small"
          row-key="id"
          :columns="columns"
          :data-source="logs"
          :loading="loading"
          :pagination="tablePagination"
          :scroll="{ x: 1380 }"
          @change="handleTableChange"
        >
          <template #emptyText>
            <a-empty :description="t('reconciliation.empty')" />
          </template>

          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'id'">
              <span class="mono-text tabular-nums">#{{ asLog(record).id }}</span>
            </template>

            <template v-else-if="column.key === 'ad_account'">
              <div class="account-cell">
                <span class="account-name">
                  {{ resolveAdAccountDisplay(asLog(record)).name }}
                </span>
                <span
                  v-if="resolveAdAccountDisplay(asLog(record)).externalId"
                  class="account-ext mono-text"
                >
                  {{ resolveAdAccountDisplay(asLog(record)).externalId }}
                </span>
              </div>
            </template>

            <template v-else-if="column.key === 'sync_mode'">
              <a-tag :color="getSyncModeColor(asLog(record).sync_mode)">
                {{ getSyncModeLabel(asLog(record).sync_mode) }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'external_changes_count'">
              <span class="tabular-nums">{{ asLog(record).external_changes_count ?? 0 }}</span>
            </template>

            <template v-else-if="column.key === 'overwritten_count'">
              <span
                class="tabular-nums"
                :class="{ 'overwritten-highlight': (asLog(record).overwritten_count ?? 0) > 0 }"
              >
                {{ asLog(record).overwritten_count ?? 0 }}
              </span>
            </template>

            <template v-else-if="column.key === 'status'">
              <a-tooltip
                v-if="asLog(record).status === 'failed' && asLog(record).error_message"
                :title="asLog(record).error_message"
              >
                <a-tag :color="getStatusColor(asLog(record).status)">
                  {{ getStatusLabel(asLog(record).status) }}
                </a-tag>
              </a-tooltip>
              <a-tag v-else :color="getStatusColor(asLog(record).status)">
                {{ getStatusLabel(asLog(record).status) }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'started_at'">
              <span class="tabular-nums">
                {{ formatDateTime(asLog(record).started_at, appStore.timezone) }}
              </span>
            </template>

            <template v-else-if="column.key === 'finished_at'">
              <span class="tabular-nums">
                {{ formatDateTime(asLog(record).finished_at, appStore.timezone) }}
              </span>
            </template>

            <template v-else-if="column.key === 'actions'">
              <a-button
                type="link"
                size="small"
                @click="openConflictsDrawer(asLog(record))"
              >
                <template #icon><EyeOutlined /></template>
                {{
                  t('reconciliation.conflicts.inspectConflicts', {
                    count: Array.isArray(asLog(record).conflicts)
                      ? asLog(record).conflicts.length
                      : 0,
                  })
                }}
              </a-button>
            </template>
          </template>
        </a-table>
      </div>
    </template>

    <!-- Right-side Conflict Diff Drawer -->
    <a-drawer
      v-model:open="conflictsDrawerOpen"
      :width="720"
      :title="
        detailLog
          ? `${t('reconciliation.conflicts.title')} #${detailLog.id}`
          : t('reconciliation.conflicts.title')
      "
      :destroy-on-close="false"
    >
      <a-spin :spinning="detailLoading">
        <div v-if="detailLog" class="drawer-stack">
          <p class="drawer-subtitle">{{ t('reconciliation.conflicts.subtitle') }}</p>

          <a-alert
            v-if="detailLog.error_message"
            type="error"
            show-icon
            :message="t('reconciliation.columns.errorMessage')"
            :description="detailLog.error_message"
          />

          <a-descriptions bordered size="small" :column="2">
            <a-descriptions-item :label="t('reconciliation.columns.id')">
              <span class="mono-text tabular-nums">#{{ detailLog.id }}</span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('reconciliation.columns.status')">
              <a-tag :color="getStatusColor(detailLog.status)">
                {{ getStatusLabel(detailLog.status) }}
              </a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('reconciliation.columns.adAccount')">
              <span>{{ resolveAdAccountDisplay(detailLog).name }}</span>
              <span
                v-if="resolveAdAccountDisplay(detailLog).externalId"
                class="account-ext mono-text"
              >
                ({{ resolveAdAccountDisplay(detailLog).externalId }})
              </span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('reconciliation.columns.syncMode')">
              <a-tag :color="getSyncModeColor(detailLog.sync_mode)">
                {{ getSyncModeLabel(detailLog.sync_mode) }}
              </a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('reconciliation.columns.externalChangesCount')">
              <span class="tabular-nums">{{ detailLog.external_changes_count ?? 0 }}</span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('reconciliation.columns.overwrittenCount')">
              <span
                class="tabular-nums"
                :class="{ 'overwritten-highlight': (detailLog.overwritten_count ?? 0) > 0 }"
              >
                {{ detailLog.overwritten_count ?? 0 }}
              </span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('reconciliation.columns.startedAt')">
              <span class="tabular-nums">
                {{ formatDateTime(detailLog.started_at, appStore.timezone) }}
              </span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('reconciliation.columns.finishedAt')">
              <span class="tabular-nums">
                {{ formatDateTime(detailLog.finished_at, appStore.timezone) }}
              </span>
            </a-descriptions-item>
          </a-descriptions>

          <div class="conflicts-section">
            <div class="section-heading">
              {{ t('reconciliation.columns.conflictsCount') }}
              ({{ detailLog.conflicts?.length ?? 0 }})
            </div>

            <a-table
              v-if="detailLog.conflicts && detailLog.conflicts.length > 0"
              size="small"
              bordered
              :row-key="
                (item: ReconciliationConflictItem, idx?: number) =>
                  `${item.entity_type}-${item.entity_id}-${item.field}-${idx ?? 0}`
              "
              :columns="conflictColumns"
              :data-source="detailLog.conflicts"
              :pagination="false"
              :scroll="{ x: 980 }"
            >
              <template #bodyCell="{ column, record }">
                <template v-if="column.key === 'entity_type'">
                  <a-tag>{{ getEntityTypeLabel(asConflict(record).entity_type) }}</a-tag>
                </template>

                <template v-else-if="column.key === 'entity'">
                  <div class="account-cell">
                    <span class="account-name">
                      {{
                        asConflict(record).entity_name ||
                        `#${asConflict(record).entity_id}`
                      }}
                    </span>
                    <span class="account-ext mono-text">
                      #{{ asConflict(record).entity_id }}
                      <template v-if="asConflict(record).external_id">
                        · {{ asConflict(record).external_id }}
                      </template>
                    </span>
                  </div>
                </template>

                <template v-else-if="column.key === 'field'">
                  <div class="account-cell">
                    <span class="account-name">{{ getFieldLabel(asConflict(record).field) }}</span>
                    <span class="account-ext mono-text">{{ asConflict(record).field }}</span>
                  </div>
                </template>

                <template v-else-if="column.key === 'local_value'">
                  <span class="diff-before mono-text tabular-nums">
                    {{ formatConflictValue(asConflict(record).local_value) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'external_value'">
                  <span class="diff-after-wrap mono-text tabular-nums">
                    <ArrowRightOutlined class="diff-arrow" />
                    <span class="diff-after">
                      {{ formatConflictValue(asConflict(record).external_value) }}
                    </span>
                  </span>
                </template>

                <template v-else-if="column.key === 'external_updated_at'">
                  <span class="tabular-nums">
                    {{
                      formatDateTime(
                        asConflict(record).external_updated_at,
                        appStore.timezone,
                      )
                    }}
                  </span>
                </template>

                <template v-else-if="column.key === 'resolution'">
                  <a-tag color="cyan">
                    {{ getResolutionLabel(asConflict(record).resolution) }}
                  </a-tag>
                </template>
              </template>
            </a-table>

            <a-empty v-else :description="t('reconciliation.conflicts.empty')" />
          </div>
        </div>
      </a-spin>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="conflictsDrawerOpen = false">{{ t('common.close') }}</a-button>
        </div>
      </template>
    </a-drawer>
  </section>
</template>

<style scoped>
.header-title-icon {
  margin-right: 6px;
  color: var(--accent-primary);
}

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

.trigger-toolbar {
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.trigger-header {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 10px;
}

.trigger-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.trigger-subtitle {
  font-size: 12px;
  color: var(--text-secondary);
}

.trigger-controls-row {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: 14px;
}

.control-item {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.control-account {
  min-width: 280px;
  flex: 1 1 280px;
}

.control-mode {
  flex-shrink: 0;
}

.control-async {
  flex-shrink: 0;
}

.control-label {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
}

.async-switch-row {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 24px;
}

.async-hint-text {
  font-size: 12px;
  color: var(--text-secondary);
}

.control-action {
  display: flex;
  align-items: flex-end;
  flex-shrink: 0;
}

.sync-mode-hint {
  font-size: 11px;
  color: var(--text-muted);
}

.filter-left {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.filter-account {
  width: 260px;
}

.filter-select {
  width: 195px;
}

.filter-select-sm {
  width: 135px;
}

.account-cell {
  display: flex;
  flex-direction: column;
  gap: 1px;
}

.account-name {
  font-weight: 600;
  color: var(--text-primary);
}

.account-ext {
  font-size: 11px;
  color: var(--text-muted);
}

.overwritten-highlight {
  font-weight: 700;
  color: var(--status-warning);
}

.drawer-stack {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.drawer-subtitle {
  margin: 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.conflicts-section {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.section-heading {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.diff-before {
  color: var(--text-secondary);
}

.diff-after-wrap {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 5px;
}

.diff-arrow {
  font-size: 11px;
  color: var(--text-muted);
}

.diff-after {
  font-weight: 700;
  color: var(--accent-primary);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
}
</style>
