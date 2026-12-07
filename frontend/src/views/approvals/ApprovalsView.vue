<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch, type CSSProperties } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message, type TableColumnsType, type TablePaginationConfig } from 'ant-design-vue';
import {
  ArrowRightOutlined,
  BankOutlined,
  CheckCircleOutlined,
  CheckOutlined,
  CloseCircleOutlined,
  CloseOutlined,
  EyeOutlined,
  ReloadOutlined,
  SafetyCertificateOutlined,
  SearchOutlined,
  WarningOutlined,
} from '@ant-design/icons-vue';
import {
  approveRequest,
  fetchApprovalDetail,
  fetchApprovals,
  rejectRequest,
} from '@/api/approvals';
import { extractApiError } from '@/api/http';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AutomationRulePreviewItem } from '@/types/phase4';
import type {
  ApprovalListQuery,
  ApprovalListSummary,
  ApprovalRequestItem,
} from '@/types/phase5';
import { formatDateTime } from '@/utils/dayjs';

interface SensitiveDiffRow {
  key: string;
  target?: string;
  field: string;
  before: unknown;
  after: unknown;
  changed: boolean;
  breached?: boolean;
}

const { t, te } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const requiresTenantContext = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('approvals.manage'));

const loading = ref(false);
const activeTab = ref<'pending' | 'history'>('pending');
const approvals = ref<ApprovalRequestItem[]>([]);
const summary = reactive<ApprovalListSummary>({
  pending: 0,
  executed: 0,
  rejected: 0,
  total: 0,
});

const pagination = reactive({
  current: 1,
  pageSize: 20,
  total: 0,
});

const filters = reactive<{
  trigger_type: 'all' | 'sensitive_op' | 'rule_action';
  status: string;
  keyword: string;
}>({
  trigger_type: 'all',
  status: 'all',
  keyword: '',
});

// Detail drawer state
const detailDrawerOpen = ref(false);
const detailLoading = ref(false);
const detailItem = ref<ApprovalRequestItem | null>(null);

// Decision modal state
const decisionModalOpen = ref(false);
const decisionMode = ref<'approve' | 'reject'>('approve');
const decisionTarget = ref<ApprovalRequestItem | null>(null);
const decisionNote = ref('');
const deciding = ref(false);

const historyBadgeCount = computed(() => summary.executed + summary.rejected);

const pendingBadgeStyle = computed<CSSProperties>(() =>
  summary.pending > 0
    ? {
        backgroundColor: 'var(--status-warning)',
        color: '#ffffff',
        boxShadow: 'none',
      }
    : {
        backgroundColor: 'var(--bg-surface-subtle)',
        color: 'var(--text-secondary)',
        border: '1px solid var(--border-subtle)',
        boxShadow: 'none',
      },
);

const historyBadgeStyle = computed<CSSProperties>(() => ({
  backgroundColor: 'var(--bg-surface-subtle)',
  color: 'var(--text-secondary)',
  border: '1px solid var(--border-subtle)',
  boxShadow: 'none',
}));

const triggerTypeOptions = computed(() => [
  { value: 'all', label: t('approvals.filters.allTriggers') },
  { value: 'sensitive_op', label: t('approvals.triggerTypes.sensitive_op') },
  { value: 'rule_action', label: t('approvals.triggerTypes.rule_action') },
]);

const historyStatusOptions = computed(() => [
  { value: 'all', label: t('approvals.filters.allStatuses') },
  { value: 'executed', label: t('approvals.statuses.executed') },
  { value: 'rejected', label: t('approvals.statuses.rejected') },
  { value: 'approved', label: t('approvals.statuses.approved') },
  { value: 'expired', label: t('approvals.statuses.expired') },
]);

const tablePagination = computed<TablePaginationConfig>(() => ({
  current: pagination.current,
  pageSize: pagination.pageSize,
  total: pagination.total,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (total: number) => t('common.total', { total }),
}));

const columns = computed<TableColumnsType<ApprovalRequestItem>>(() => [
  {
    title: t('approvals.columns.id'),
    dataIndex: 'id',
    key: 'id',
    width: 90,
    align: 'right',
    className: 'num-col tabular-nums',
    fixed: 'left',
  },
  {
    title: t('approvals.columns.triggerType'),
    dataIndex: 'trigger_type',
    key: 'trigger_type',
    width: 195,
  },
  {
    title: t('approvals.columns.actionType'),
    dataIndex: 'action_type',
    key: 'action_type',
    width: 210,
  },
  {
    title: t('approvals.columns.targetSummary'),
    dataIndex: 'target_summary',
    key: 'target_summary',
    width: 260,
  },
  {
    title: t('approvals.columns.riskReason'),
    dataIndex: 'risk_reason',
    key: 'risk_reason',
    width: 245,
  },
  {
    title: t('approvals.columns.requester'),
    key: 'requester',
    width: 155,
  },
  {
    title: t('approvals.columns.approver'),
    key: 'approver',
    width: 155,
  },
  {
    title: t('approvals.columns.status'),
    dataIndex: 'status',
    key: 'status',
    width: 115,
  },
  {
    title: t('approvals.columns.createdAt'),
    dataIndex: 'created_at',
    key: 'created_at',
    width: 170,
  },
  {
    title: t('common.actions'),
    key: 'actions',
    width: 245,
    fixed: 'right',
  },
]);

const isBatchSensitiveOp = computed(() => {
  const payload = detailItem.value?.payload;
  if (!payload || typeof payload !== 'object') {
    return false;
  }
  return Array.isArray(payload.before_snapshot) || Array.isArray(payload.after_preview);
});

const sensitiveDiffColumns = computed<TableColumnsType<SensitiveDiffRow>>(() => {
  const cols: TableColumnsType<SensitiveDiffRow> = [];
  if (isBatchSensitiveOp.value) {
    cols.push({
      title: isZh.value ? '变更实体' : 'Target Entity',
      dataIndex: 'target',
      key: 'target',
      width: 185,
    });
  }
  cols.push(
    {
      title: t('iam.auditLogs.fieldName'),
      dataIndex: 'field',
      key: 'field',
      width: 150,
    },
    {
      title: t('approvals.drawer.beforeSnapshot'),
      dataIndex: 'before',
      key: 'before',
      align: 'right',
      className: 'num-col tabular-nums',
      width: 135,
    },
    {
      title: t('approvals.drawer.afterPreview'),
      dataIndex: 'after',
      key: 'after',
      align: 'right',
      className: 'num-col tabular-nums',
      width: 155,
    },
  );
  return cols;
});

const rulePreviewColumns = computed<TableColumnsType<AutomationRulePreviewItem>>(() => [
  {
    title: t('automation.runs.entityName'),
    key: 'entity_name',
    width: 180,
  },
  {
    title: t('automation.runs.actionLabel'),
    key: 'action',
    width: 140,
  },
  {
    title: t('automation.runs.beforeValue'),
    key: 'before_value',
    width: 105,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    title: t('automation.runs.afterValue'),
    key: 'after_value',
    width: 120,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    title: t('automation.runs.status'),
    key: 'status',
    width: 115,
  },
  {
    title: t('automation.runs.diffReason'),
    key: 'reason',
    width: 165,
  },
]);

function asApproval(record: unknown): ApprovalRequestItem {
  return record as ApprovalRequestItem;
}

function asDiffRow(record: unknown): SensitiveDiffRow {
  return record as SensitiveDiffRow;
}

function asPreviewItem(record: unknown): AutomationRulePreviewItem {
  return record as AutomationRulePreviewItem;
}

function isSelfApproval(record: ApprovalRequestItem | null | undefined): boolean {
  if (!record || record.requester_id === null || record.requester_id === undefined) {
    return false;
  }
  const currentUserId = authStore.user?.id;
  if (currentUserId === null || currentUserId === undefined) {
    return false;
  }
  return Number(record.requester_id) === Number(currentUserId);
}

function getTriggerTypeColor(triggerType: string): string {
  switch (triggerType) {
    case 'sensitive_op':
      return 'orange';
    case 'rule_action':
      return 'purple';
    default:
      return 'default';
  }
}

function getTriggerTypeLabel(triggerType: string): string {
  const key = `approvals.triggerTypes.${triggerType}`;
  return te(key) ? t(key) : triggerType;
}

function getActionTypeLabel(actionType: string): string {
  const key = `approvals.actionTypes.${actionType}`;
  return te(key) ? t(key) : actionType;
}

function getStatusColor(status: string): string {
  switch (status) {
    case 'pending':
      return 'processing';
    case 'executed':
      return 'success';
    case 'approved':
      return 'cyan';
    case 'rejected':
      return 'error';
    case 'expired':
    default:
      return 'default';
  }
}

function getStatusLabel(status: string): string {
  const key = `approvals.statuses.${status}`;
  return te(key) ? t(key) : status;
}

function getRuleActionLabel(action: string | undefined): string {
  if (!action) {
    return '--';
  }
  const key = `automation.actions.types.${action}`;
  return te(key) ? t(key) : action;
}

function getPreviewStatusColor(item: AutomationRulePreviewItem): string {
  if (item.cooldown_skipped || item.skipped || item.status === 'skipped') {
    return 'warning';
  }
  switch (item.status) {
    case 'completed':
    case 'executed':
      return 'success';
    case 'pending_approval':
      return 'processing';
    case 'failed':
      return 'error';
    default:
      return 'default';
  }
}

function getPreviewStatusLabel(item: AutomationRulePreviewItem): string {
  if (item.status === 'executed') {
    return t('automation.runs.statuses.completed');
  }
  if (item.status === 'skipped' || item.skipped) {
    return isZh.value ? '已跳过' : 'Skipped';
  }
  if (!item.status) {
    return '--';
  }
  const key = `automation.runs.statuses.${item.status}`;
  return te(key) ? t(key) : item.status;
}

function formatFieldLabel(field: string): string {
  const recKey = `reconciliation.fieldsMap.${field}`;
  if (te(recKey)) {
    return `${t(recKey)} (${field})`;
  }
  return field;
}

function formatCellValue(value: unknown): string {
  if (value === null || value === undefined || value === '') {
    return '--';
  }
  if (typeof value === 'boolean') {
    return value ? t('common.yes') : t('common.no');
  }
  if (typeof value === 'string' || typeof value === 'number') {
    return String(value);
  }
  try {
    return JSON.stringify(value);
  } catch {
    return String(value);
  }
}

function valuesDiffer(a: unknown, b: unknown): boolean {
  return formatCellValue(a) !== formatCellValue(b);
}

const batchIds = computed<number[]>(() => {
  const raw = detailItem.value?.payload?.ids;
  if (!Array.isArray(raw)) {
    return [];
  }
  return raw.map((id) => Number(id)).filter((id) => Number.isFinite(id) && id > 0);
});

const sensitiveDiffRows = computed<SensitiveDiffRow[]>(() => {
  const payload = detailItem.value?.payload;
  if (!payload || typeof payload !== 'object') {
    return [];
  }

  const beforeRaw = payload.before_snapshot;
  const afterRaw = payload.after_preview;
  const changesRaw =
    payload.changes && typeof payload.changes === 'object' && !Array.isArray(payload.changes)
      ? (payload.changes as Record<string, unknown>)
      : {};

  // Batch array snapshot mode (e.g. batch pause / batch daily_budget)
  if (Array.isArray(beforeRaw) || Array.isArray(afterRaw)) {
    const beforeList = Array.isArray(beforeRaw)
      ? (beforeRaw as Array<Record<string, unknown>>)
      : [];
    const afterList = Array.isArray(afterRaw)
      ? (afterRaw as Array<Record<string, unknown>>)
      : [];

    const byId = new Map<
      string,
      { before?: Record<string, unknown>; after?: Record<string, unknown> }
    >();

    beforeList.forEach((item, idx) => {
      const idKey = item?.id !== undefined ? String(item.id) : `idx-${idx}`;
      byId.set(idKey, { before: item });
    });

    afterList.forEach((item, idx) => {
      const idKey = item?.id !== undefined ? String(item.id) : `idx-${idx}`;
      const existing = byId.get(idKey) ?? {};
      existing.after = item;
      byId.set(idKey, existing);
    });

    const rows: SensitiveDiffRow[] = [];
    for (const [idKey, pair] of byId.entries()) {
      const b = pair.before ?? {};
      const a = pair.after ?? {};
      const entityName = String(a.name ?? b.name ?? `#${idKey}`);
      const targetLabel = a.id !== undefined || b.id !== undefined ? `#${a.id ?? b.id} · ${entityName}` : entityName;
      const breached = Boolean(a.breached);

      const candidateFields = Array.from(
        new Set([...Object.keys(b), ...Object.keys(a)]),
      ).filter((key) => !['id', 'name', 'breached'].includes(key));

      const changedOnly = candidateFields.filter((key) => valuesDiffer(b[key], a[key]));
      const fieldsToShow = changedOnly.length > 0 ? changedOnly : candidateFields;

      for (const field of fieldsToShow) {
        rows.push({
          key: `${idKey}-${field}`,
          target: targetLabel,
          field,
          before: b[field] ?? null,
          after: a[field] ?? null,
          changed: valuesDiffer(b[field], a[field]),
          breached: breached && field === 'daily_budget',
        });
      }
    }
    return rows;
  }

  // Single entity object snapshot mode
  const beforeObj =
    beforeRaw && typeof beforeRaw === 'object' ? (beforeRaw as Record<string, unknown>) : {};
  const afterObj =
    afterRaw && typeof afterRaw === 'object' ? (afterRaw as Record<string, unknown>) : {};

  const mergedAfter: Record<string, unknown> = {
    ...beforeObj,
    ...changesRaw,
    ...afterObj,
  };

  const fields = Array.from(
    new Set([
      ...Object.keys(beforeObj),
      ...Object.keys(afterObj),
      ...Object.keys(changesRaw),
    ]),
  ).filter((key) => key !== 'id');

  return fields.map((field) => {
    const beforeVal = beforeObj[field] ?? null;
    const afterVal = mergedAfter[field] ?? null;
    return {
      key: field,
      field,
      before: beforeVal,
      after: afterVal,
      changed: valuesDiffer(beforeVal, afterVal),
    };
  });
});

const ruleActionMeta = computed(() => {
  const payload = detailItem.value?.payload;
  if (!payload || typeof payload !== 'object') {
    return null;
  }
  const previewItems = Array.isArray(payload.preview_items)
    ? (payload.preview_items as AutomationRulePreviewItem[])
    : [];
  return {
    ruleId: payload.rule_id !== undefined ? Number(payload.rule_id) : null,
    ruleName: typeof payload.rule_name === 'string' ? payload.rule_name : '--',
    ruleRunId: payload.rule_run_id !== undefined ? Number(payload.rule_run_id) : null,
    entityType: typeof payload.entity_type === 'string' ? payload.entity_type : null,
    matchedCount:
      typeof payload.matched_count === 'number'
        ? payload.matched_count
        : previewItems.length,
    previewItems,
  };
});

const executionResultEntries = computed(() => {
  const exec = detailItem.value?.payload?.execution_result;
  if (!exec || typeof exec !== 'object' || Array.isArray(exec)) {
    return [];
  }
  return Object.entries(exec as Record<string, unknown>).map(([key, value]) => ({
    key,
    value: formatCellValue(value),
  }));
});

function buildQuery(): ApprovalListQuery {
  const query: ApprovalListQuery = {
    tab: activeTab.value,
    page: pagination.current,
    per_page: pagination.pageSize,
  };
  if (filters.trigger_type !== 'all') {
    query.trigger_type = filters.trigger_type;
  }
  if (activeTab.value === 'history' && filters.status !== 'all') {
    query.status = filters.status;
  }
  if (filters.keyword.trim() !== '') {
    query.keyword = filters.keyword.trim();
  }
  return query;
}

async function loadApprovals(): Promise<void> {
  if (requiresTenantContext.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchApprovals(buildQuery());
    approvals.value = res.items;
    pagination.total = res.pagination.total;
    pagination.current = res.pagination.current_page;
    pagination.pageSize = res.pagination.per_page;
    summary.pending = res.summary.pending;
    summary.executed = res.summary.executed;
    summary.rejected = res.summary.rejected;
    summary.total = res.summary.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleTabChange(): void {
  pagination.current = 1;
  if (activeTab.value === 'pending') {
    filters.status = 'all';
  }
  void loadApprovals();
}

function handleSearch(): void {
  pagination.current = 1;
  void loadApprovals();
}

function handleReset(): void {
  filters.trigger_type = 'all';
  filters.status = 'all';
  filters.keyword = '';
  pagination.current = 1;
  void loadApprovals();
}

function handleTableChange(pag: TablePaginationConfig): void {
  pagination.current = pag.current ?? 1;
  pagination.pageSize = pag.pageSize ?? 20;
  void loadApprovals();
}

async function openDetailDrawer(record: ApprovalRequestItem): Promise<void> {
  detailItem.value = { ...record };
  detailDrawerOpen.value = true;
  detailLoading.value = true;
  try {
    const fresh = await fetchApprovalDetail(record.id);
    if (detailItem.value?.id === record.id) {
      detailItem.value = fresh;
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    detailLoading.value = false;
  }
}

function openDecisionModal(record: ApprovalRequestItem, mode: 'approve' | 'reject'): void {
  if (isSelfApproval(record)) {
    message.warning(t('approvals.messages.requesterSelfForbidden'));
    return;
  }
  decisionTarget.value = record;
  decisionMode.value = mode;
  decisionNote.value = '';
  decisionModalOpen.value = true;
}

async function handleSubmitDecision(): Promise<void> {
  if (!decisionTarget.value || deciding.value) {
    return;
  }
  const target = decisionTarget.value;
  if (isSelfApproval(target)) {
    message.error(t('approvals.messages.requesterSelfForbidden'));
    return;
  }

  deciding.value = true;
  const note = decisionNote.value.trim() || null;
  try {
    const updated =
      decisionMode.value === 'approve'
        ? await approveRequest(target.id, { decision_note: note })
        : await rejectRequest(target.id, { decision_note: note });

    message.success(
      decisionMode.value === 'approve'
        ? t('approvals.messages.approveSuccess', { id: target.id })
        : t('approvals.messages.rejectSuccess', { id: target.id }),
    );

    decisionModalOpen.value = false;
    if (detailItem.value?.id === updated.id) {
      detailItem.value = updated;
    }
    await loadApprovals();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deciding.value = false;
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
      pagination.current = 1;
      void loadApprovals();
    } else {
      approvals.value = [];
      pagination.total = 0;
    }
  },
);

onMounted(() => {
  if (!requiresTenantContext.value) {
    void loadApprovals();
  }
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">
          <SafetyCertificateOutlined class="header-title-icon" />
          {{ t('approvals.title') }}
        </h1>
        <p class="page-header-subtitle">{{ t('approvals.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button
          size="small"
          :loading="loading"
          :disabled="requiresTenantContext"
          @click="loadApprovals"
        >
          <template #icon><ReloadOutlined /></template>
          {{ t('approvals.actions.refresh') }}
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
            ? '当前处于平台全局视角，请先选择一个租户工作区以查看或处理敏感操作审批工单。'
            : 'Select an active tenant workspace below to inspect and manage approval requests.'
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
      <div class="b2b-card tabs-shell">
        <a-tabs v-model:activeKey="activeTab" size="small" @change="handleTabChange">
          <a-tab-pane key="pending">
            <template #tab>
              <span class="tab-label-wrap">
                <span>{{ t('approvals.tabs.pending') }}</span>
                <a-badge
                  :count="summary.pending"
                  :overflow-count="999"
                  :show-zero="true"
                  :number-style="pendingBadgeStyle"
                />
              </span>
            </template>
          </a-tab-pane>

          <a-tab-pane key="history">
            <template #tab>
              <span class="tab-label-wrap">
                <span>{{ t('approvals.tabs.history') }}</span>
                <a-badge
                  :count="historyBadgeCount"
                  :overflow-count="999"
                  :show-zero="true"
                  :number-style="historyBadgeStyle"
                />
              </span>
            </template>
          </a-tab-pane>
        </a-tabs>

        <div class="filter-bar">
          <div class="filter-controls">
            <a-select
              v-model:value="filters.trigger_type"
              :options="triggerTypeOptions"
              size="small"
              class="filter-select"
              @change="handleSearch"
            />

            <a-select
              v-if="activeTab === 'history'"
              v-model:value="filters.status"
              :options="historyStatusOptions"
              size="small"
              class="filter-select-sm"
              @change="handleSearch"
            />

            <a-input
              v-model:value="filters.keyword"
              :placeholder="t('approvals.filters.keywordPlaceholder')"
              allow-clear
              size="small"
              class="filter-input"
              @press-enter="handleSearch"
            />

            <a-button type="primary" size="small" @click="handleSearch">
              <template #icon><SearchOutlined /></template>
              {{ t('common.search') }}
            </a-button>

            <a-button size="small" @click="handleReset">
              {{ t('common.reset') }}
            </a-button>
          </div>

          <div class="summary-pills">
            <span class="summary-pill tabular-nums">
              {{ t('approvals.summary.pending') }}:
              <strong>{{ summary.pending }}</strong>
            </span>
            <span class="summary-pill summary-pill-success tabular-nums">
              {{ t('approvals.summary.executed') }}:
              <strong>{{ summary.executed }}</strong>
            </span>
            <span class="summary-pill summary-pill-danger tabular-nums">
              {{ t('approvals.summary.rejected') }}:
              <strong>{{ summary.rejected }}</strong>
            </span>
          </div>
        </div>
      </div>

      <div class="b2b-card table-card">
        <a-table
          size="small"
          row-key="id"
          :columns="columns"
          :data-source="approvals"
          :loading="loading"
          :pagination="tablePagination"
          :scroll="{ x: 1680 }"
          @change="handleTableChange"
        >
          <template #emptyText>
            <a-empty
              :description="
                activeTab === 'pending'
                  ? t('approvals.emptyPending')
                  : t('approvals.emptyHistory')
              "
            />
          </template>

          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'id'">
              <span class="mono-text tabular-nums">#{{ asApproval(record).id }}</span>
            </template>

            <template v-else-if="column.key === 'trigger_type'">
              <a-tag :color="getTriggerTypeColor(asApproval(record).trigger_type)">
                {{ getTriggerTypeLabel(asApproval(record).trigger_type) }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'action_type'">
              <div class="action-cell">
                <span class="action-title">
                  {{ getActionTypeLabel(asApproval(record).action_type) }}
                </span>
                <span class="action-code mono-text">
                  {{ asApproval(record).action_type }}
                </span>
              </div>
            </template>

            <template v-else-if="column.key === 'target_summary'">
              <span class="target-summary-text">
                {{ asApproval(record).target_summary || '--' }}
              </span>
            </template>

            <template v-else-if="column.key === 'risk_reason'">
              <a-tooltip
                v-if="asApproval(record).risk_reason"
                :title="asApproval(record).risk_reason"
              >
                <a-tag color="volcano" class="risk-tag">
                  <template #icon><WarningOutlined /></template>
                  {{ asApproval(record).risk_reason }}
                </a-tag>
              </a-tooltip>
              <span v-else class="muted-cell">--</span>
            </template>

            <template v-else-if="column.key === 'requester'">
              <div class="person-cell">
                <span class="person-name">
                  {{
                    asApproval(record).requester_name ||
                    (asApproval(record).requester_id
                      ? `#${asApproval(record).requester_id}`
                      : '--')
                  }}
                </span>
                <span v-if="asApproval(record).requester_email" class="person-email">
                  {{ asApproval(record).requester_email }}
                </span>
              </div>
            </template>

            <template v-else-if="column.key === 'approver'">
              <div v-if="asApproval(record).approver_id || asApproval(record).approver_name" class="person-cell">
                <span class="person-name">
                  {{
                    asApproval(record).approver_name ||
                    `#${asApproval(record).approver_id}`
                  }}
                </span>
                <span v-if="asApproval(record).decided_at" class="person-email tabular-nums">
                  {{ formatDateTime(asApproval(record).decided_at, appStore.timezone) }}
                </span>
              </div>
              <span v-else class="muted-cell">--</span>
            </template>

            <template v-else-if="column.key === 'status'">
              <a-tag :color="getStatusColor(asApproval(record).status)">
                {{ getStatusLabel(asApproval(record).status) }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'created_at'">
              <span class="tabular-nums">
                {{ formatDateTime(asApproval(record).created_at, appStore.timezone) }}
              </span>
            </template>

            <template v-else-if="column.key === 'actions'">
              <div class="row-actions">
                <a-button
                  type="link"
                  size="small"
                  @click="openDetailDrawer(asApproval(record))"
                >
                  <template #icon><EyeOutlined /></template>
                  {{ t('common.detail') }}
                </a-button>

                <span
                  v-if="asApproval(record).status === 'pending'"
                  v-permission="'approvals.manage'"
                  class="row-actions"
                >
                  <a-tooltip
                    :title="
                      isSelfApproval(asApproval(record))
                        ? t('approvals.messages.requesterSelfForbidden')
                        : t('approvals.actions.approve')
                    "
                  >
                    <span class="disabled-btn-wrap">
                      <a-button
                        type="link"
                        size="small"
                        :disabled="isSelfApproval(asApproval(record))"
                        @click="openDecisionModal(asApproval(record), 'approve')"
                      >
                        <template #icon><CheckOutlined /></template>
                        {{ isZh ? '批准' : 'Approve' }}
                      </a-button>
                    </span>
                  </a-tooltip>

                  <a-tooltip
                    :title="
                      isSelfApproval(asApproval(record))
                        ? t('approvals.messages.requesterSelfForbidden')
                        : t('approvals.actions.reject')
                    "
                  >
                    <span class="disabled-btn-wrap">
                      <a-button
                        type="link"
                        size="small"
                        danger
                        :disabled="isSelfApproval(asApproval(record))"
                        @click="openDecisionModal(asApproval(record), 'reject')"
                      >
                        <template #icon><CloseOutlined /></template>
                        {{ t('approvals.actions.reject') }}
                      </a-button>
                    </span>
                  </a-tooltip>
                </span>
              </div>
            </template>
          </template>
        </a-table>
      </div>
    </template>

    <!-- Right-side Detail & Before/After Diff Drawer -->
    <a-drawer
      v-model:open="detailDrawerOpen"
      :width="640"
      :title="
        detailItem
          ? `${t('approvals.drawer.title')} #${detailItem.id}`
          : t('approvals.drawer.title')
      "
      :destroy-on-close="false"
    >
      <a-spin :spinning="detailLoading">
        <div v-if="detailItem" class="drawer-stack">
          <p class="drawer-subtitle">{{ t('approvals.drawer.subtitle') }}</p>

          <a-alert
            v-if="detailItem.risk_reason"
            type="warning"
            show-icon
            :message="t('approvals.drawer.riskNotice')"
            :description="detailItem.risk_reason"
          />

          <a-alert
            v-if="detailItem.status === 'pending' && isSelfApproval(detailItem)"
            type="error"
            show-icon
            :message="t('approvals.drawer.selfApprovalBlocked')"
          />

          <div>
            <div class="section-heading">{{ t('approvals.drawer.requestInfo') }}</div>
            <a-descriptions bordered size="small" :column="2">
              <a-descriptions-item :label="t('approvals.columns.id')">
                <span class="mono-text tabular-nums">#{{ detailItem.id }}</span>
              </a-descriptions-item>

              <a-descriptions-item :label="t('approvals.columns.status')">
                <a-tag :color="getStatusColor(detailItem.status)">
                  {{ getStatusLabel(detailItem.status) }}
                </a-tag>
              </a-descriptions-item>

              <a-descriptions-item :label="t('approvals.columns.triggerType')">
                <a-tag :color="getTriggerTypeColor(detailItem.trigger_type)">
                  {{ getTriggerTypeLabel(detailItem.trigger_type) }}
                </a-tag>
              </a-descriptions-item>

              <a-descriptions-item :label="t('approvals.columns.actionType')">
                <span>{{ getActionTypeLabel(detailItem.action_type) }}</span>
              </a-descriptions-item>

              <a-descriptions-item :label="t('approvals.columns.targetSummary')" :span="2">
                <span class="target-summary-text">{{ detailItem.target_summary }}</span>
              </a-descriptions-item>

              <a-descriptions-item :label="t('approvals.columns.requester')">
                {{
                  detailItem.requester_name ||
                  (detailItem.requester_id ? `#${detailItem.requester_id}` : '--')
                }}
              </a-descriptions-item>

              <a-descriptions-item :label="t('approvals.columns.approver')">
                {{
                  detailItem.approver_name ||
                  (detailItem.approver_id ? `#${detailItem.approver_id}` : '--')
                }}
              </a-descriptions-item>

              <a-descriptions-item :label="t('approvals.columns.createdAt')">
                <span class="tabular-nums">
                  {{ formatDateTime(detailItem.created_at, appStore.timezone) }}
                </span>
              </a-descriptions-item>

              <a-descriptions-item :label="t('approvals.columns.decidedAt')">
                <span class="tabular-nums">
                  {{ formatDateTime(detailItem.decided_at, appStore.timezone) }}
                </span>
              </a-descriptions-item>

              <a-descriptions-item :label="t('approvals.columns.executedAt')" :span="2">
                <span class="tabular-nums">
                  {{ formatDateTime(detailItem.executed_at, appStore.timezone) }}
                </span>
              </a-descriptions-item>

              <a-descriptions-item
                v-if="detailItem.decision_note"
                :label="t('approvals.columns.decisionNote')"
                :span="2"
              >
                {{ detailItem.decision_note }}
              </a-descriptions-item>
            </a-descriptions>
          </div>

          <!-- Sensitive Op Before / After Diff -->
          <div v-if="detailItem.trigger_type === 'sensitive_op'" class="diff-section">
            <div class="section-heading">{{ t('approvals.drawer.beforeAfterTitle') }}</div>

            <div v-if="batchIds.length > 0" class="batch-ids-box">
              <span class="batch-ids-label">
                {{ isZh ? '涉及批量对象 ID' : 'Batch Target IDs' }} ({{ batchIds.length }}):
              </span>
              <div class="batch-ids-tags">
                <a-tag v-for="bid in batchIds" :key="bid" class="mono-text compact-tag">
                  #{{ bid }}
                </a-tag>
              </div>
            </div>

            <a-table
              v-if="sensitiveDiffRows.length > 0"
              size="small"
              bordered
              row-key="key"
              :columns="sensitiveDiffColumns"
              :data-source="sensitiveDiffRows"
              :pagination="false"
              :scroll="{ x: 560 }"
            >
              <template #bodyCell="{ column, record }">
                <template v-if="column.key === 'target'">
                  <span class="target-cell-text">{{ asDiffRow(record).target }}</span>
                </template>

                <template v-else-if="column.key === 'field'">
                  <span class="mono-text field-label">
                    {{ formatFieldLabel(asDiffRow(record).field) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'before'">
                  <span class="diff-before mono-text tabular-nums">
                    {{ formatCellValue(asDiffRow(record).before) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'after'">
                  <span class="diff-after-wrap mono-text tabular-nums">
                    <ArrowRightOutlined
                      v-if="asDiffRow(record).changed"
                      class="diff-arrow"
                    />
                    <span :class="{ 'diff-after-changed': asDiffRow(record).changed }">
                      {{ formatCellValue(asDiffRow(record).after) }}
                    </span>
                    <a-tag
                      v-if="asDiffRow(record).breached"
                      color="red"
                      class="compact-tag"
                    >
                      {{ isZh ? '超阈值' : 'Breach' }}
                    </a-tag>
                  </span>
                </template>
              </template>
            </a-table>

            <a-empty v-else :description="t('common.noData')" />
          </div>

          <!-- Rule Action Preview Items -->
          <div v-else-if="detailItem.trigger_type === 'rule_action' && ruleActionMeta" class="diff-section">
            <div class="section-heading">{{ t('approvals.drawer.previewItemsTitle') }}</div>

            <div class="rule-meta-grid">
              <div class="rule-meta-card">
                <span class="rule-meta-label">{{ t('automation.runs.ruleName') }}</span>
                <span class="rule-meta-value">
                  {{ ruleActionMeta.ruleName }}
                  <span v-if="ruleActionMeta.ruleId" class="mono-text muted-cell">
                    (#{{ ruleActionMeta.ruleId }})
                  </span>
                </span>
              </div>
              <div class="rule-meta-card rule-meta-card-right">
                <span class="rule-meta-label">{{ t('automation.runs.matchedCount') }}</span>
                <span class="rule-meta-value tabular-nums">
                  {{ ruleActionMeta.matchedCount }}
                </span>
              </div>
            </div>

            <a-table
              v-if="ruleActionMeta.previewItems.length > 0"
              size="small"
              bordered
              :row-key="
                (item: AutomationRulePreviewItem, idx?: number) =>
                  `${item.entity_type}-${item.entity_id}-${item.action}-${idx ?? 0}`
              "
              :columns="rulePreviewColumns"
              :data-source="ruleActionMeta.previewItems"
              :pagination="false"
              :scroll="{ x: 760 }"
            >
              <template #bodyCell="{ column, record }">
                <template v-if="column.key === 'entity_name'">
                  <div class="person-cell">
                    <span class="person-name">
                      {{
                        asPreviewItem(record).entity_name ||
                        asPreviewItem(record).label ||
                        `#${asPreviewItem(record).entity_id}`
                      }}
                    </span>
                    <span class="person-email mono-text">
                      #{{ asPreviewItem(record).entity_id }}
                      <template v-if="asPreviewItem(record).campaign_name">
                        · {{ asPreviewItem(record).campaign_name }}
                      </template>
                    </span>
                  </div>
                </template>

                <template v-else-if="column.key === 'action'">
                  <a-tag color="geekblue">
                    {{ getRuleActionLabel(asPreviewItem(record).action) }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'before_value'">
                  <span class="diff-before mono-text tabular-nums">
                    {{ formatCellValue(asPreviewItem(record).before_value ?? asPreviewItem(record).before) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'after_value'">
                  <span class="diff-after-wrap mono-text tabular-nums">
                    <ArrowRightOutlined class="diff-arrow" />
                    <span class="diff-after-changed">
                      {{ formatCellValue(asPreviewItem(record).after_value ?? asPreviewItem(record).after) }}
                    </span>
                  </span>
                </template>

                <template v-else-if="column.key === 'status'">
                  <div class="tags-wrap">
                    <a-tag :color="getPreviewStatusColor(asPreviewItem(record))">
                      {{ getPreviewStatusLabel(asPreviewItem(record)) }}
                    </a-tag>
                    <a-tag
                      v-if="asPreviewItem(record).cooldown_skipped"
                      color="orange"
                      class="compact-tag"
                    >
                      Cooldown
                    </a-tag>
                  </div>
                </template>

                <template v-else-if="column.key === 'reason'">
                  <span class="reason-text">
                    {{ asPreviewItem(record).error || asPreviewItem(record).reason || '--' }}
                  </span>
                </template>
              </template>
            </a-table>

            <a-empty v-else :description="t('automation.runs.noPreviewItems')" />
          </div>

          <!-- Execution Receipt -->
          <div v-if="executionResultEntries.length > 0" class="diff-section">
            <div class="section-heading">{{ t('approvals.drawer.executionResult') }}</div>
            <a-descriptions bordered size="small" :column="2">
              <a-descriptions-item
                v-for="entry in executionResultEntries"
                :key="entry.key"
                :label="entry.key"
              >
                <span class="mono-text tabular-nums">{{ entry.value }}</span>
              </a-descriptions-item>
            </a-descriptions>
          </div>
        </div>
      </a-spin>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="detailDrawerOpen = false">{{ t('common.close') }}</a-button>
          <template
            v-if="
              detailItem &&
              detailItem.status === 'pending' &&
              canManage &&
              !isSelfApproval(detailItem)
            "
          >
            <a-button
              danger
              @click="openDecisionModal(detailItem, 'reject')"
            >
              <template #icon><CloseCircleOutlined /></template>
              {{ t('approvals.actions.rejectRequest') }}
            </a-button>
            <a-button
              type="primary"
              @click="openDecisionModal(detailItem, 'approve')"
            >
              <template #icon><CheckCircleOutlined /></template>
              {{ t('approvals.actions.approveAndExecute') }}
            </a-button>
          </template>
        </div>
      </template>
    </a-drawer>

    <!-- Approve / Reject Decision Modal -->
    <a-modal
      v-model:open="decisionModalOpen"
      :title="
        decisionMode === 'approve'
          ? t('approvals.actions.approveAndExecute')
          : t('approvals.actions.rejectRequest')
      "
      :confirm-loading="deciding"
      :ok-text="
        decisionMode === 'approve'
          ? t('approvals.actions.approveAndExecute')
          : t('approvals.actions.rejectRequest')
      "
      :cancel-text="t('common.cancel')"
      :ok-button-props="{ danger: decisionMode === 'reject' }"
      @ok="handleSubmitDecision"
    >
      <div v-if="decisionTarget" class="modal-body-stack">
        <a-alert
          :type="decisionMode === 'approve' ? 'info' : 'warning'"
          show-icon
          :message="
            decisionMode === 'approve'
              ? t('approvals.drawer.approveConfirm')
              : t('approvals.drawer.rejectConfirm')
          "
        />

        <div class="modal-target-card">
          <div class="modal-target-line">
            <span class="mono-text tabular-nums">#{{ decisionTarget.id }}</span>
            <strong>{{ getActionTypeLabel(decisionTarget.action_type) }}</strong>
          </div>
          <div class="modal-target-summary">{{ decisionTarget.target_summary }}</div>
          <div v-if="decisionTarget.risk_reason" class="modal-target-risk">
            {{ decisionTarget.risk_reason }}
          </div>
        </div>

        <div class="modal-note-field">
          <label class="modal-note-label">{{ t('approvals.drawer.decisionNoteLabel') }}</label>
          <a-textarea
            v-model:value="decisionNote"
            :rows="3"
            :maxlength="500"
            show-count
            :placeholder="t('approvals.drawer.decisionNotePlaceholder')"
          />
        </div>
      </div>
    </a-modal>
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

.tabs-shell {
  padding: 8px 16px 12px;
}

.tab-label-wrap {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.filter-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding-top: 2px;
}

.filter-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.filter-select {
  width: 215px;
}

.filter-select-sm {
  width: 145px;
}

.filter-input {
  width: 245px;
}

.summary-pills {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.summary-pill {
  font-size: 12px;
  padding: 3px 9px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
}

.summary-pill strong {
  color: var(--text-primary);
}

.summary-pill-success strong {
  color: var(--status-success);
}

.summary-pill-danger strong {
  color: var(--status-danger);
}

.action-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.action-title {
  font-weight: 600;
  color: var(--text-primary);
}

.action-code {
  font-size: 11px;
  color: var(--text-muted);
}

.target-summary-text {
  color: var(--text-primary);
  font-weight: 500;
}

.risk-tag {
  max-width: 225px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  display: inline-flex;
  align-items: center;
  margin: 0;
}

.person-cell {
  display: flex;
  flex-direction: column;
  gap: 1px;
}

.person-name {
  font-weight: 600;
  color: var(--text-primary);
}

.person-email {
  font-size: 11px;
  color: var(--text-muted);
}

.muted-cell {
  color: var(--text-muted);
}

.row-actions {
  display: inline-flex;
  align-items: center;
  gap: 2px;
}

.disabled-btn-wrap {
  display: inline-flex;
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

.section-heading {
  margin-bottom: 8px;
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.diff-section {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.batch-ids-box {
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.batch-ids-label {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
}

.batch-ids-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.compact-tag {
  margin: 0;
  font-size: 11px;
}

.target-cell-text {
  font-weight: 600;
  color: var(--text-primary);
}

.field-label {
  font-size: 12px;
  color: var(--text-secondary);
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

.diff-after-changed {
  font-weight: 700;
  color: var(--accent-primary);
}

.rule-meta-grid {
  display: grid;
  grid-template-columns: 1fr 140px;
  gap: 10px;
}

.rule-meta-card {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.rule-meta-card-right {
  align-items: flex-end;
}

.rule-meta-label {
  font-size: 11px;
  color: var(--text-secondary);
}

.rule-meta-value {
  font-size: 14px;
  font-weight: 700;
  color: var(--text-primary);
}

.tags-wrap {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.reason-text {
  font-size: 12px;
  color: var(--text-secondary);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.modal-body-stack {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.modal-target-card {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.modal-target-line {
  display: flex;
  align-items: center;
  gap: 8px;
  color: var(--text-primary);
}

.modal-target-summary {
  font-size: 12px;
  color: var(--text-secondary);
}

.modal-target-risk {
  font-size: 11px;
  color: var(--status-warning);
}

.modal-note-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.modal-note-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}
</style>
