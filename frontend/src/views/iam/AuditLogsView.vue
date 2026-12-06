<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { message, type TableColumnsType, type TablePaginationConfig } from 'ant-design-vue';
import {
  CopyOutlined,
  EyeOutlined,
  ReloadOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import { fetchAuditLog, fetchAuditLogs } from '@/api/iam';
import { useAppStore } from '@/stores/app';
import type { AuditLogDiffEntry, AuditLogItem, AuditLogQuery } from '@/types/phase1';
import { formatDateTime } from '@/utils/dayjs';

interface DiffTableRow {
  key: string;
  field: string;
  before: unknown;
  after: unknown;
}

const { t, te } = useI18n();
const appStore = useAppStore();

const isZh = computed(() => appStore.locale === 'zh-CN');

const loading = ref(false);
const detailLoading = ref(false);
const detailOpen = ref(false);
const logs = ref<AuditLogItem[]>([]);
const detailLog = ref<AuditLogItem | null>(null);

const pagination = reactive({
  current: 1,
  pageSize: 20,
  total: 0,
});

const filters = reactive<{
  keyword: string;
  actor_type: string | undefined;
  execution_status: string | undefined;
  module: string;
  trace_id: string;
}>({
  keyword: '',
  actor_type: undefined,
  execution_status: undefined,
  module: '',
  trace_id: '',
});

const dateRange = ref<[string, string] | undefined>(undefined);

const actorTypeOptions = computed(() => [
  { value: 'human', label: t('iam.auditLogs.actors.human') },
  { value: 'rule', label: t('iam.auditLogs.actors.rule') },
  { value: 'system', label: t('iam.auditLogs.actors.system') },
  { value: 'external_sync', label: t('iam.auditLogs.actors.external_sync') },
]);

const executionStatusOptions = computed(() => [
  { value: 'success', label: t('iam.auditLogs.statuses.success') },
  { value: 'failed', label: t('iam.auditLogs.statuses.failed') },
  { value: 'pending_approval', label: t('iam.auditLogs.statuses.pending_approval') },
]);

const tablePagination = computed<TablePaginationConfig>(() => ({
  current: pagination.current,
  pageSize: pagination.pageSize,
  total: pagination.total,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (total: number) => t('common.total', { total }),
}));

const columns = computed<TableColumnsType<AuditLogItem>>(() => [
  {
    title: t('iam.auditLogs.createdAt'),
    dataIndex: 'created_at',
    key: 'created_at',
    width: 170,
  },
  {
    title: t('iam.auditLogs.actorType'),
    dataIndex: 'actor_type',
    key: 'actor_type',
    width: 125,
  },
  {
    title: t('iam.auditLogs.actorName'),
    dataIndex: 'actor_name',
    key: 'actor_name',
    width: 150,
    ellipsis: true,
  },
  {
    title: `${t('iam.auditLogs.module')} / ${t('iam.auditLogs.action')}`,
    key: 'module_action',
    width: 220,
  },
  {
    title: t('iam.auditLogs.target'),
    key: 'target',
    width: 175,
  },
  {
    title: t('iam.auditLogs.executionStatus'),
    dataIndex: 'execution_status',
    key: 'execution_status',
    width: 115,
  },
  {
    title: t('iam.auditLogs.latency'),
    dataIndex: 'api_latency_ms',
    key: 'api_latency_ms',
    width: 110,
    align: 'right',
    className: 'num-col',
  },
  {
    title: t('iam.auditLogs.traceId'),
    dataIndex: 'trace_id',
    key: 'trace_id',
    width: 210,
  },
  {
    title: t('common.actions'),
    key: 'actions',
    width: 90,
    fixed: 'right',
  },
]);

const diffColumns = computed<TableColumnsType<DiffTableRow>>(() => [
  {
    title: t('iam.auditLogs.fieldName'),
    dataIndex: 'field',
    key: 'field',
    width: 180,
  },
  {
    title: t('iam.auditLogs.beforeValue'),
    dataIndex: 'before',
    key: 'before',
  },
  {
    title: t('iam.auditLogs.afterValue'),
    dataIndex: 'after',
    key: 'after',
  },
]);

const diffRows = computed<DiffTableRow[]>(() => {
  const diffMap = detailLog.value?.diff;
  if (!diffMap || typeof diffMap !== 'object') {
    return [];
  }
  return Object.entries(diffMap).map(([field, entry]: [string, AuditLogDiffEntry]) => ({
    key: field,
    field,
    before: entry?.before ?? null,
    after: entry?.after ?? null,
  }));
});

function formatErrorMessage(err: unknown): string {
  const apiErr = extractApiError(err);
  return apiErr.message || t('common.requestFailed');
}

function getActorTypeColor(actorType: AuditLogItem['actor_type']): string {
  switch (actorType) {
    case 'human':
      return 'blue';
    case 'rule':
      return 'purple';
    case 'external_sync':
      return 'cyan';
    default:
      return 'default';
  }
}

function getActorTypeLabel(actorType: AuditLogItem['actor_type']): string {
  const key = `iam.auditLogs.actors.${actorType}`;
  return te(key) ? t(key) : actorType;
}

function getStatusColor(status: AuditLogItem['execution_status']): string {
  switch (status) {
    case 'success':
      return 'success';
    case 'failed':
      return 'error';
    case 'pending_approval':
      return 'warning';
    default:
      return 'default';
  }
}

function getStatusLabel(status: AuditLogItem['execution_status']): string {
  const key = `iam.auditLogs.statuses.${status}`;
  return te(key) ? t(key) : status;
}

function shortModelName(auditableType: string): string {
  if (!auditableType) {
    return '--';
  }
  const parts = auditableType.split('\\');
  return parts[parts.length - 1] || auditableType;
}

function formatDiffCell(value: unknown): string {
  if (value === null || value === undefined) {
    return '--';
  }
  if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
    return String(value);
  }
  try {
    return JSON.stringify(value, null, 2);
  } catch {
    return String(value);
  }
}

function formatJsonSnapshot(snapshot: Record<string, unknown> | null | undefined): string {
  if (!snapshot) {
    return t('common.none');
  }
  try {
    return JSON.stringify(snapshot, null, 2);
  } catch {
    return String(snapshot);
  }
}

async function copyTraceId(traceId: string | null | undefined): Promise<void> {
  if (!traceId) {
    return;
  }
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(traceId);
    }
    message.success(t('common.copied'));
  } catch {
    message.info(traceId);
  }
}

async function loadLogs(): Promise<void> {
  loading.value = true;
  try {
    const query: AuditLogQuery = {
      page: pagination.current,
      per_page: pagination.pageSize,
    };
    if (filters.keyword.trim()) {
      query.keyword = filters.keyword.trim();
    }
    if (filters.actor_type) {
      query.actor_type = filters.actor_type;
    }
    if (filters.execution_status) {
      query.execution_status = filters.execution_status;
    }
    if (filters.module.trim()) {
      query.module = filters.module.trim();
    }
    if (filters.trace_id.trim()) {
      query.trace_id = filters.trace_id.trim();
    }
    if (dateRange.value && dateRange.value[0] && dateRange.value[1]) {
      query.date_from = dateRange.value[0];
      query.date_to = dateRange.value[1];
    }

    const res = await fetchAuditLogs(query);
    logs.value = res.items;
    pagination.total = res.pagination.total;
    pagination.current = res.pagination.current_page;
    pagination.pageSize = res.pagination.per_page;
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  pagination.current = 1;
  void loadLogs();
}

function handleReset(): void {
  filters.keyword = '';
  filters.actor_type = undefined;
  filters.execution_status = undefined;
  filters.module = '';
  filters.trace_id = '';
  dateRange.value = undefined;
  pagination.current = 1;
  void loadLogs();
}

function handleTableChange(pag: TablePaginationConfig): void {
  pagination.current = pag.current ?? 1;
  pagination.pageSize = pag.pageSize ?? 20;
  void loadLogs();
}

async function openDetailDrawer(record: AuditLogItem): Promise<void> {
  detailLog.value = record;
  detailOpen.value = true;
  detailLoading.value = true;
  try {
    const fresh = await fetchAuditLog(record.id);
    if (detailLog.value?.id === record.id) {
      detailLog.value = fresh;
    }
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  } finally {
    detailLoading.value = false;
  }
}

onMounted(() => {
  void loadLogs();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('iam.auditLogs.title') }}</h1>
        <p class="page-header-subtitle">{{ t('iam.auditLogs.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button size="small" :loading="loading" @click="loadLogs">
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card filter-toolbar">
      <div class="filters-grid">
        <a-input
          v-model:value="filters.keyword"
          allow-clear
          size="small"
          class="filter-input"
          :placeholder="t('common.keywordPlaceholder')"
          @press-enter="handleSearch"
        >
          <template #prefix><SearchOutlined /></template>
        </a-input>

        <a-select
          v-model:value="filters.actor_type"
          allow-clear
          size="small"
          class="filter-select"
          :options="actorTypeOptions"
          :placeholder="t('iam.auditLogs.actorType')"
        />

        <a-select
          v-model:value="filters.execution_status"
          allow-clear
          size="small"
          class="filter-select"
          :options="executionStatusOptions"
          :placeholder="t('iam.auditLogs.executionStatus')"
        />

        <a-input
          v-model:value="filters.module"
          allow-clear
          size="small"
          class="filter-module"
          :placeholder="t('iam.auditLogs.module')"
          @press-enter="handleSearch"
        />

        <a-input
          v-model:value="filters.trace_id"
          allow-clear
          size="small"
          class="filter-trace mono-text"
          :placeholder="t('iam.auditLogs.traceId')"
          @press-enter="handleSearch"
        />

        <a-range-picker
          v-model:value="dateRange"
          size="small"
          value-format="YYYY-MM-DD"
          allow-clear
          class="filter-range"
        />
      </div>

      <div class="filter-buttons">
        <a-button type="primary" size="small" @click="handleSearch">
          <template #icon><SearchOutlined /></template>
          {{ t('common.search') }}
        </a-button>
        <a-button size="small" @click="handleReset">
          {{ t('common.reset') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card table-card">
      <a-table
        size="small"
        row-key="id"
        :columns="columns"
        :data-source="logs"
        :loading="loading"
        :pagination="tablePagination"
        :scroll="{ x: 1360 }"
        @change="handleTableChange"
      >
        <template #emptyText>
          <a-empty :description="t('common.noData')" />
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'created_at'">
            <span class="tabular-nums">
              {{ formatDateTime(record.created_at, appStore.timezone) }}
            </span>
          </template>

          <template v-else-if="column.key === 'actor_type'">
            <a-tag :color="getActorTypeColor(record.actor_type)">
              {{ getActorTypeLabel(record.actor_type) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'module_action'">
            <div class="module-action-cell">
              <a-tag class="compact-tag">{{ record.module }}</a-tag>
              <span class="mono-text action-text">{{ record.action }}</span>
            </div>
          </template>

          <template v-else-if="column.key === 'target'">
            <a-tooltip :title="record.auditable_type">
              <span class="target-text">
                <span>{{ shortModelName(record.auditable_type) }}</span>
                <span v-if="record.auditable_id !== null && record.auditable_id !== undefined" class="mono-text target-id">
                  #{{ record.auditable_id }}
                </span>
              </span>
            </a-tooltip>
          </template>

          <template v-else-if="column.key === 'execution_status'">
            <a-tag :color="getStatusColor(record.execution_status)">
              {{ getStatusLabel(record.execution_status) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'api_latency_ms'">
            <span class="tabular-nums">
              {{ record.api_latency_ms !== null && record.api_latency_ms !== undefined ? `${record.api_latency_ms} ms` : '--' }}
            </span>
          </template>

          <template v-else-if="column.key === 'trace_id'">
            <div v-if="record.trace_id" class="trace-cell">
              <span class="mono-text trace-text" :title="record.trace_id">{{ record.trace_id }}</span>
              <a-button
                type="text"
                size="small"
                :title="t('common.copy')"
                @click="copyTraceId(record.trace_id)"
              >
                <template #icon><CopyOutlined /></template>
              </a-button>
            </div>
            <span v-else class="muted-cell">--</span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <a-button type="link" size="small" @click="openDetailDrawer(record)">
              <template #icon><EyeOutlined /></template>
              {{ t('common.detail') }}
            </a-button>
          </template>
        </template>
      </a-table>
    </div>

    <a-drawer
      v-model:open="detailOpen"
      :title="t('iam.auditLogs.detailTitle')"
      :width="740"
      :destroy-on-close="false"
    >
      <a-spin :spinning="detailLoading">
        <div v-if="detailLog" class="detail-stack">
          <a-alert
            v-if="detailLog.error_message"
            type="error"
            show-icon
            :message="t('iam.auditLogs.errorMessage')"
            :description="detailLog.error_message"
          />

          <a-descriptions bordered size="small" :column="2">
            <a-descriptions-item :label="t('iam.auditLogs.createdAt')">
              <span class="tabular-nums">
                {{ formatDateTime(detailLog.created_at, appStore.timezone) }}
              </span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('iam.auditLogs.executionStatus')">
              <a-tag :color="getStatusColor(detailLog.execution_status)">
                {{ getStatusLabel(detailLog.execution_status) }}
              </a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('iam.auditLogs.actorType')">
              <a-tag :color="getActorTypeColor(detailLog.actor_type)">
                {{ getActorTypeLabel(detailLog.actor_type) }}
              </a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('iam.auditLogs.actorName')">
              {{ detailLog.actor_name }}
            </a-descriptions-item>

            <a-descriptions-item :label="t('iam.auditLogs.module')">
              <a-tag>{{ detailLog.module }}</a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('iam.auditLogs.action')">
              <span class="mono-text">{{ detailLog.action }}</span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('iam.auditLogs.target')">
              <span class="mono-text">
                {{ detailLog.auditable_type }}
                <template v-if="detailLog.auditable_id !== null && detailLog.auditable_id !== undefined">
                  #{{ detailLog.auditable_id }}
                </template>
              </span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('iam.auditLogs.latency')">
              <span class="tabular-nums">
                {{
                  detailLog.api_latency_ms !== null && detailLog.api_latency_ms !== undefined
                    ? `${detailLog.api_latency_ms} ms`
                    : '--'
                }}
              </span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('iam.auditLogs.ipAddress')">
              <span class="mono-text">{{ detailLog.ip_address || '--' }}</span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('iam.auditLogs.traceId')">
              <div v-if="detailLog.trace_id" class="trace-cell">
                <span class="mono-text">{{ detailLog.trace_id }}</span>
                <a-button
                  type="text"
                  size="small"
                  :title="t('common.copy')"
                  @click="copyTraceId(detailLog.trace_id)"
                >
                  <template #icon><CopyOutlined /></template>
                </a-button>
              </div>
              <span v-else class="muted-cell">--</span>
            </a-descriptions-item>

            <a-descriptions-item
              v-if="detailLog.tenant_id !== null && detailLog.tenant_id !== undefined"
              :label="isZh ? '租户 ID' : 'Tenant ID'"
              :span="2"
            >
              <span class="mono-text tabular-nums">#{{ detailLog.tenant_id }}</span>
            </a-descriptions-item>
          </a-descriptions>

          <div class="detail-section">
            <h3 class="detail-section-title">{{ t('iam.auditLogs.diffTitle') }}</h3>
            <a-table
              v-if="diffRows.length > 0"
              size="small"
              bordered
              row-key="key"
              :columns="diffColumns"
              :data-source="diffRows"
              :pagination="false"
            >
              <template #bodyCell="{ column, record }">
                <template v-if="column.key === 'field'">
                  <span class="mono-text diff-field">{{ record.field }}</span>
                </template>
                <template v-else-if="column.key === 'before'">
                  <pre class="diff-value-pre mono-text diff-before">{{ formatDiffCell(record.before) }}</pre>
                </template>
                <template v-else-if="column.key === 'after'">
                  <pre class="diff-value-pre mono-text diff-after">{{ formatDiffCell(record.after) }}</pre>
                </template>
              </template>
            </a-table>
            <div v-else class="empty-diff-box">
              {{ t('iam.auditLogs.noDiff') }}
            </div>
          </div>

          <div class="snapshots-grid">
            <div class="snapshot-card">
              <div class="snapshot-title">{{ t('iam.auditLogs.beforeSnapshot') }}</div>
              <pre class="snapshot-pre mono-text">{{ formatJsonSnapshot(detailLog.before_snapshot) }}</pre>
            </div>
            <div class="snapshot-card">
              <div class="snapshot-title">{{ t('iam.auditLogs.afterSnapshot') }}</div>
              <pre class="snapshot-pre mono-text">{{ formatJsonSnapshot(detailLog.after_snapshot) }}</pre>
            </div>
          </div>
        </div>
      </a-spin>
    </a-drawer>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filters-grid {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.filter-input {
  width: 190px;
}

.filter-select {
  width: 145px;
}

.filter-module {
  width: 135px;
}

.filter-trace {
  width: 175px;
}

.filter-range {
  width: 230px;
}

.filter-buttons {
  display: flex;
  align-items: center;
  gap: 8px;
}

.module-action-cell {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.compact-tag {
  margin: 0;
  font-size: 11px;
}

.action-text {
  font-size: 12px;
  color: var(--text-primary);
}

.target-text {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.target-id {
  font-size: 11px;
  color: var(--text-secondary);
}

.trace-cell {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 100%;
}

.trace-text {
  font-size: 11px;
  color: var(--text-secondary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 155px;
}

.muted-cell {
  color: var(--text-muted);
}

.detail-stack {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.detail-section {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.detail-section-title {
  margin: 0;
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.diff-field {
  font-weight: 600;
  font-size: 12px;
}

.diff-value-pre {
  margin: 0;
  white-space: pre-wrap;
  word-break: break-word;
  font-size: 11px;
  line-height: 1.4;
}

.diff-before {
  color: var(--status-danger);
}

.diff-after {
  color: var(--status-success);
}

.empty-diff-box {
  padding: 12px 14px;
  border: 1px dashed var(--border-subtle);
  border-radius: var(--radius-sm);
  color: var(--text-muted);
  font-size: 12px;
}

.snapshots-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.snapshot-card {
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
  background-color: var(--bg-surface-subtle);
  overflow: hidden;
  display: flex;
  flex-direction: column;
}

.snapshot-title {
  padding: 8px 12px;
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
  border-bottom: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
}

.snapshot-pre {
  margin: 0;
  padding: 10px 12px;
  font-size: 11px;
  line-height: 1.5;
  color: var(--text-secondary);
  overflow: auto;
  max-height: 300px;
  white-space: pre-wrap;
  word-break: break-word;
}

@media (max-width: 720px) {
  .snapshots-grid {
    grid-template-columns: 1fr;
  }
}
</style>
