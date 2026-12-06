<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  CloudDownloadOutlined,
  EyeOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import {
  downloadTaskFile,
  fetchTaskDetail,
  fetchTasks,
  triggerBlobDownload,
} from '@/api/tasks';
import ProTable from '@/components/ProTable/ProTable.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type {
  AsyncTaskItem,
  AsyncTaskStatus,
  ProTableColumn,
  ProTablePaginationConfig,
  TaskListQuery,
} from '@/types/phase2';
import { formatDateTime } from '@/utils/dayjs';

const { t, te } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const downloadingId = ref<number | null>(null);
const tasks = ref<AsyncTaskItem[]>([]);
const total = ref(0);
const autoPoll = ref(true);

const detailDrawerOpen = ref(false);
const detailLoading = ref(false);
const detailTask = ref<AsyncTaskItem | null>(null);

let pollTimer: number | null = null;

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);

const filters = reactive<{
  status: AsyncTaskStatus | undefined;
  task_type: string | undefined;
  format: string | undefined;
  page: number;
  per_page: number;
}>({
  status: undefined,
  task_type: undefined,
  format: undefined,
  page: 1,
  per_page: 20,
});

const statusOptions = computed(() => [
  { value: 'pending', label: t('tasks.statuses.pending') },
  { value: 'processing', label: t('tasks.statuses.processing') },
  { value: 'running', label: t('tasks.statuses.running') },
  { value: 'completed', label: t('tasks.statuses.completed') },
  { value: 'failed', label: t('tasks.statuses.failed') },
  { value: 'partial_failed', label: t('tasks.statuses.partial_failed') },
]);

const taskTypeOptions = computed(() => [
  { value: 'export_campaigns', label: t('tasks.types.export_campaigns') },
  { value: 'export_ad_groups', label: t('tasks.types.export_ad_groups') },
  { value: 'export_items', label: t('tasks.types.export_items') },
  { value: 'export_keywords', label: t('tasks.types.export_keywords') },
  { value: 'export_negative_keywords', label: t('tasks.types.export_negative_keywords') },
  { value: 'export_search_terms', label: t('tasks.types.export_search_terms') },
  { value: 'export_catalog_products', label: t('tasks.types.export_catalog_products') },
  { value: 'bulk_mutation', label: t('tasks.types.bulk_mutation') },
]);

const formatOptions = [
  { value: 'csv', label: 'CSV' },
  { value: 'xlsx', label: 'XLSX' },
];

const hasActiveTasks = computed(() =>
  tasks.value.some((task) =>
    ['pending', 'processing', 'running'].includes(task.status),
  ),
);

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
}));

const columns = computed<Array<ProTableColumn<AsyncTaskItem>>>(() => [
  {
    key: 'id',
    title: t('tasks.taskId'),
    dataIndex: 'id',
    width: 90,
    isNumeric: true,
    hideable: false,
  },
  {
    key: 'task_type',
    title: t('tasks.taskType'),
    dataIndex: 'task_type',
    width: 190,
    hideable: false,
  },
  {
    key: 'format',
    title: t('tasks.format'),
    dataIndex: 'format',
    width: 90,
  },
  {
    key: 'status',
    title: t('tasks.status'),
    dataIndex: 'status',
    width: 130,
  },
  {
    key: 'progress',
    title: t('tasks.progress'),
    width: 210,
  },
  {
    key: 'file_name',
    title: t('tasks.fileName'),
    dataIndex: 'file_name',
    width: 230,
  },
  {
    key: 'file_size',
    title: t('tasks.fileSize'),
    dataIndex: 'file_size',
    width: 115,
    isNumeric: true,
  },
  {
    key: 'created_at',
    title: t('tasks.createdAt'),
    dataIndex: 'created_at',
    width: 165,
  },
  {
    key: 'finished_at',
    title: t('tasks.finishedAt'),
    dataIndex: 'finished_at',
    width: 165,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 190,
    fixed: 'right',
    hideable: false,
  },
]);

function asTask(record: unknown): AsyncTaskItem {
  return record as AsyncTaskItem;
}

function resolveTaskTypeLabel(taskType: string): string {
  const key = `tasks.types.${taskType}`;
  if (te(key)) {
    return t(key);
  }
  if (taskType.startsWith('bulk_')) {
    return t('tasks.types.bulk_mutation');
  }
  return taskType;
}

function resolveStatusLabel(status: string): string {
  const key = `tasks.statuses.${status}`;
  return te(key) ? t(key) : status;
}

function resolveStatusColor(status: string): string {
  switch (status) {
    case 'completed':
      return 'success';
    case 'failed':
      return 'error';
    case 'partial_failed':
      return 'warning';
    case 'running':
    case 'processing':
      return 'processing';
    default:
      return 'default';
  }
}

function resolveProgressStatus(status: string): 'normal' | 'exception' | 'success' | 'active' {
  switch (status) {
    case 'completed':
      return 'success';
    case 'failed':
      return 'exception';
    case 'running':
    case 'processing':
      return 'active';
    default:
      return 'normal';
  }
}

function formatFileSize(bytes: number | null | undefined): string {
  if (bytes === null || bytes === undefined || bytes < 0) {
    return '--';
  }
  if (bytes < 1024) {
    return `${bytes} B`;
  }
  if (bytes < 1024 * 1024) {
    return `${(bytes / 1024).toFixed(1)} KB`;
  }
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

function formatJson(obj: Record<string, unknown> | null | undefined): string {
  if (!obj) {
    return t('common.none');
  }
  try {
    return JSON.stringify(obj, null, 2);
  } catch {
    return String(obj);
  }
}

function buildQueryParams(): TaskListQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    status: filters.status,
    task_type: filters.task_type,
    format: filters.format,
  };
}

async function loadTasks(silent = false): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  if (!silent) {
    loading.value = true;
  }
  try {
    const res = await fetchTasks(buildQueryParams());
    tasks.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    if (!silent) {
      message.error(extractApiError(err).message || t('common.requestFailed'));
    }
  } finally {
    if (!silent) {
      loading.value = false;
    }
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadTasks();
}

function handleReset(): void {
  filters.status = undefined;
  filters.task_type = undefined;
  filters.format = undefined;
  filters.page = 1;
  void loadTasks();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadTasks();
}

function handleTableChange(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

async function openDetailDrawer(record: AsyncTaskItem): Promise<void> {
  detailTask.value = record;
  detailDrawerOpen.value = true;
  detailLoading.value = true;
  try {
    detailTask.value = await fetchTaskDetail(record.id);
  } catch {
    // Keep table row snapshot on transient fetch error
  } finally {
    detailLoading.value = false;
  }
}

async function handleDownload(record: AsyncTaskItem): Promise<void> {
  if (downloadingId.value !== null || record.status !== 'completed') {
    return;
  }
  downloadingId.value = record.id;
  try {
    const { blob, filename } = await downloadTaskFile(record.id);
    const resolvedName = filename || record.file_name || `task_${record.id}.${record.format || 'csv'}`;
    triggerBlobDownload(blob, resolvedName);
    message.success(t('tasks.downloadSuccess'));
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    downloadingId.value = null;
  }
}

function syncPollingTimer(): void {
  if (pollTimer !== null) {
    window.clearInterval(pollTimer);
    pollTimer = null;
  }
  if (autoPoll.value && hasActiveTasks.value && !requiresTenantSelection.value) {
    pollTimer = window.setInterval(() => {
      void loadTasks(true);
    }, 5000);
  }
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

watch([autoPoll, hasActiveTasks, requiresTenantSelection], () => {
  syncPollingTimer();
});

onMounted(async () => {
  await loadTasks();
  syncPollingTimer();
});

onBeforeUnmount(() => {
  if (pollTimer !== null) {
    window.clearInterval(pollTimer);
    pollTimer = null;
  }
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('tasks.title') }}</h1>
        <p class="page-header-subtitle">{{ t('tasks.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <span class="auto-poll-label">{{ t('tasks.autoRefresh') }}</span>
        <a-switch v-model:checked="autoPoll" size="small" />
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
        table-key="async-tasks"
        :columns="columns"
        :data-source="tasks"
        :loading="loading"
        :pagination="paginationConfig"
        :exportable="false"
        :selectable="false"
        :scroll-x="1560"
        @refresh="loadTasks()"
        @page-change="handlePageChange"
        @change="handleTableChange"
      >
        <template #filters>
          <a-select
            v-model:value="filters.status"
            :options="statusOptions"
            :placeholder="t('tasks.status')"
            allow-clear
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.task_type"
            :options="taskTypeOptions"
            :placeholder="t('tasks.taskType')"
            allow-clear
            size="small"
            class="filter-select-lg"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.format"
            :options="formatOptions"
            :placeholder="t('tasks.format')"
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

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'id'">
            <span class="mono-text tabular-nums">#{{ asTask(record).id }}</span>
          </template>

          <template v-else-if="column.key === 'task_type'">
            <span class="task-type-text">{{ resolveTaskTypeLabel(asTask(record).task_type) }}</span>
          </template>

          <template v-else-if="column.key === 'format'">
            <a-tag v-if="asTask(record).format" color="geekblue" class="mono-text">
              {{ String(asTask(record).format).toUpperCase() }}
            </a-tag>
            <span v-else>--</span>
          </template>

          <template v-else-if="column.key === 'status'">
            <a-tag :color="resolveStatusColor(asTask(record).status)">
              {{ resolveStatusLabel(asTask(record).status) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'progress'">
            <div class="progress-cell">
              <a-progress
                :percent="asTask(record).progress"
                size="small"
                :status="resolveProgressStatus(asTask(record).status)"
              />
              <span class="rows-progress tabular-nums">
                {{ asTask(record).processed_rows }} / {{ asTask(record).total_rows }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'file_name'">
            <span class="mono-text file-name-text">
              {{ asTask(record).file_name || '--' }}
            </span>
          </template>

          <template v-else-if="column.key === 'file_size'">
            <span class="tabular-nums">{{ formatFileSize(asTask(record).file_size) }}</span>
          </template>

          <template v-else-if="column.key === 'created_at'">
            <span class="tabular-nums">
              {{ formatDateTime(asTask(record).created_at, appStore.timezone) }}
            </span>
          </template>

          <template v-else-if="column.key === 'finished_at'">
            <span class="tabular-nums">
              {{ formatDateTime(asTask(record).finished_at, appStore.timezone) }}
            </span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <a-button type="link" size="small" @click="openDetailDrawer(asTask(record))">
                <template #icon><EyeOutlined /></template>
                {{ t('common.detail') }}
              </a-button>

              <a-button
                v-if="asTask(record).status === 'completed' && asTask(record).file_name"
                type="link"
                size="small"
                :loading="downloadingId === asTask(record).id"
                @click="handleDownload(asTask(record))"
              >
                <template #icon><CloudDownloadOutlined /></template>
                {{
                  downloadingId === asTask(record).id
                    ? t('tasks.downloading')
                    : t('tasks.download')
                }}
              </a-button>
            </div>
          </template>
        </template>
      </ProTable>
    </template>

    <a-drawer
      v-model:open="detailDrawerOpen"
      :title="detailTask ? `${t('tasks.resultSummary')} #${detailTask.id}` : t('tasks.resultSummary')"
      :width="560"
      :destroy-on-close="true"
    >
      <a-spin :spinning="detailLoading">
        <div v-if="detailTask" class="detail-body">
          <a-alert
            v-if="detailTask.error_message"
            type="error"
            show-icon
            :message="t('tasks.errorDetail')"
            :description="detailTask.error_message"
          />

          <dl class="kv-grid">
            <div class="kv-item">
              <dt>{{ t('tasks.taskType') }}</dt>
              <dd>{{ resolveTaskTypeLabel(detailTask.task_type) }}</dd>
            </div>
            <div class="kv-item">
              <dt>{{ t('tasks.status') }}</dt>
              <dd>
                <a-tag :color="resolveStatusColor(detailTask.status)">
                  {{ resolveStatusLabel(detailTask.status) }}
                </a-tag>
              </dd>
            </div>
            <div class="kv-item">
              <dt>{{ t('tasks.rowsProgress') }}</dt>
              <dd class="tabular-nums">{{ detailTask.processed_rows }} / {{ detailTask.total_rows }}</dd>
            </div>
            <div class="kv-item">
              <dt>{{ t('tasks.fileSize') }}</dt>
              <dd class="tabular-nums">{{ formatFileSize(detailTask.file_size) }}</dd>
            </div>
            <div class="kv-item">
              <dt>{{ t('tasks.startedAt') }}</dt>
              <dd class="tabular-nums">{{ formatDateTime(detailTask.started_at, appStore.timezone) }}</dd>
            </div>
            <div class="kv-item">
              <dt>{{ t('tasks.finishedAt') }}</dt>
              <dd class="tabular-nums">{{ formatDateTime(detailTask.finished_at, appStore.timezone) }}</dd>
            </div>
            <div class="kv-item">
              <dt>{{ t('tasks.expiresAt') }}</dt>
              <dd class="tabular-nums">{{ formatDateTime(detailTask.expires_at, appStore.timezone) }}</dd>
            </div>
          </dl>

          <div class="summary-json-card">
            <div class="summary-json-title">{{ t('tasks.resultSummary') }}</div>
            <pre class="summary-json-pre mono-text">{{ formatJson(detailTask.result_summary) }}</pre>
          </div>
        </div>
      </a-spin>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="detailDrawerOpen = false">{{ t('common.close') }}</a-button>
          <a-button
            v-if="detailTask && detailTask.status === 'completed' && detailTask.file_name"
            type="primary"
            :loading="downloadingId === detailTask.id"
            @click="handleDownload(detailTask)"
          >
            <template #icon><CloudDownloadOutlined /></template>
            {{ t('tasks.download') }}
          </a-button>
        </div>
      </template>
    </a-drawer>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.auto-poll-label {
  font-size: 12px;
  color: var(--text-secondary);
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

.filter-select {
  width: 155px;
}

.filter-select-lg {
  width: 210px;
}

.filter-select-sm {
  width: 115px;
}

.task-type-text {
  font-weight: 600;
  color: var(--text-primary);
}

.progress-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.rows-progress {
  font-size: 11px;
  color: var(--text-muted);
}

.file-name-text {
  font-size: 12px;
  color: var(--text-secondary);
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 4px;
}

.detail-body {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.kv-grid {
  margin: 0;
  padding: 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.kv-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  font-size: 12px;
}

.kv-item dt {
  color: var(--text-muted);
}

.kv-item dd {
  margin: 0;
  color: var(--text-primary);
  font-weight: 500;
}

.summary-json-card {
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.summary-json-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.summary-json-pre {
  margin: 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--text-secondary);
  white-space: pre-wrap;
  word-break: break-word;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
