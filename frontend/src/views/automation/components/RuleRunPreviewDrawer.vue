<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message, type TableColumnsType } from 'ant-design-vue';
import {
  ArrowRightOutlined,
  CheckCircleOutlined,
  CloseCircleOutlined,
} from '@ant-design/icons-vue';
import {
  approveAutomationRuleRun,
  fetchAutomationRuleRun,
  rejectAutomationRuleRun,
} from '@/api/automation';
import { extractApiError } from '@/api/http';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AutomationRulePreviewItem, AutomationRuleRunItem } from '@/types/phase4';
import { formatDateTime } from '@/utils/dayjs';

const props = withDefaults(
  defineProps<{
    open: boolean;
    run?: AutomationRuleRunItem | null;
  }>(),
  {
    run: null,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  decided: [run: AutomationRuleRunItem];
}>();

const { t, te } = useI18n();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const canManage = computed(() => authStore.hasPermission('automation.rules.manage'));

const loading = ref(false);
const deciding = ref<'approve' | 'reject' | null>(null);
const activeRun = ref<AutomationRuleRunItem | null>(null);
const decisionNote = ref('');

const previewItems = computed<AutomationRulePreviewItem[]>(() =>
  Array.isArray(activeRun.value?.preview_items) ? activeRun.value.preview_items : [],
);

const canDecide = computed<boolean>(
  () =>
    canManage.value &&
    activeRun.value !== null &&
    activeRun.value.status === 'pending_approval',
);

const previewColumns = computed<TableColumnsType<AutomationRulePreviewItem>>(() => [
  {
    key: 'entity_name',
    title: t('automation.runs.entityName'),
    width: 190,
    fixed: 'left',
  },
  {
    key: 'action',
    title: t('automation.runs.actionLabel'),
    width: 150,
  },
  {
    key: 'before_value',
    title: t('automation.runs.beforeValue'),
    width: 120,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    key: 'after_value',
    title: t('automation.runs.afterValue'),
    width: 135,
    align: 'right',
    className: 'num-col tabular-nums',
  },
  {
    key: 'metrics',
    title: isZh.value ? '指标快照' : 'Metrics Snapshot',
    width: 190,
  },
  {
    key: 'status',
    title: t('automation.runs.status'),
    width: 130,
  },
  {
    key: 'reason',
    title: t('automation.runs.diffReason'),
    width: 210,
  },
]);

function asPreviewItem(record: unknown): AutomationRulePreviewItem {
  return record as AutomationRulePreviewItem;
}

function resolveRunStatusColor(status: string | undefined): string {
  switch (status) {
    case 'completed':
    case 'executed':
      return 'success';
    case 'previewed':
      return 'cyan';
    case 'pending_approval':
      return 'warning';
    case 'partial_failed':
      return 'orange';
    case 'failed':
      return 'error';
    case 'running':
      return 'processing';
    case 'rejected':
    case 'skipped':
    case 'queued':
    default:
      return 'default';
  }
}

function resolveRunStatusLabel(status: string | undefined): string {
  if (!status) {
    return '--';
  }
  const key = `automation.runs.statuses.${status}`;
  return te(key) ? t(key) : status;
}

function resolvePreviewItemStatusColor(item: AutomationRulePreviewItem): string {
  if (item.cooldown_skipped || item.skipped || item.status === 'skipped') {
    return 'warning';
  }
  return resolveRunStatusColor(item.status);
}

function resolvePreviewItemStatusLabel(item: AutomationRulePreviewItem): string {
  if (item.status === 'executed') {
    return t('automation.runs.statuses.completed');
  }
  if (item.status === 'skipped' || item.skipped) {
    return isZh.value ? '已跳过' : 'Skipped';
  }
  return resolveRunStatusLabel(item.status);
}

function resolveModeLabel(mode: string | undefined): string {
  if (!mode) {
    return '--';
  }
  const key = `automation.executionModes.${mode}`;
  return te(key) ? t(key) : mode;
}

function resolveModeColor(mode: string | undefined): string {
  switch (mode) {
    case 'auto':
      return 'blue';
    case 'approval':
      return 'orange';
    case 'dry_run':
      return 'cyan';
    default:
      return 'default';
  }
}

function resolveEntityTypeLabel(entityType: string | null | undefined): string {
  if (!entityType) {
    return '--';
  }
  const key = `automation.entityTypes.${entityType}`;
  return te(key) ? t(key) : entityType;
}

function resolveActionLabel(action: string | undefined): string {
  if (!action) {
    return '--';
  }
  const key = `automation.actions.types.${action}`;
  return te(key) ? t(key) : action;
}

function formatDiffValue(
  primary: string | number | boolean | null | undefined,
  fallbackObj?: Record<string, unknown> | string | number | null,
): string {
  const target = primary !== undefined && primary !== null ? primary : fallbackObj;
  if (target === null || target === undefined || target === '') {
    return '--';
  }
  if (typeof target === 'string' || typeof target === 'number' || typeof target === 'boolean') {
    return String(target);
  }
  try {
    return Object.entries(target)
      .map(([k, v]) => `${k}: ${String(v ?? '--')}`)
      .join(', ');
  } catch {
    return String(target);
  }
}

function metricEntries(
  metrics: Record<string, string | number | null> | undefined,
): Array<{ key: string; value: string }> {
  if (!metrics || typeof metrics !== 'object') {
    return [];
  }
  return Object.entries(metrics)
    .filter(([, val]) => val !== null && val !== undefined && val !== '')
    .slice(0, 5)
    .map(([key, val]) => ({
      key,
      value: String(val),
    }));
}

async function refreshRunDetail(runId: number): Promise<void> {
  loading.value = true;
  try {
    const fresh = await fetchAutomationRuleRun(runId);
    if (activeRun.value?.id === runId) {
      activeRun.value = fresh;
    }
  } catch {
    // Keep initial run snapshot if detail fetch fails
  } finally {
    loading.value = false;
  }
}

watch(
  [() => props.open, () => props.run],
  ([isOpen, run]) => {
    if (!isOpen) {
      return;
    }
    decisionNote.value = '';
    activeRun.value = run ? { ...run } : null;
    if (run?.id) {
      void refreshRunDetail(run.id);
    }
  },
  { immediate: true },
);

async function handleApprove(): Promise<void> {
  if (!activeRun.value || deciding.value !== null) {
    return;
  }
  deciding.value = 'approve';
  try {
    const updated = await approveAutomationRuleRun(activeRun.value.id, {
      decision_note: decisionNote.value.trim() || null,
    });
    activeRun.value = updated;
    message.success(t('automation.runs.approveSuccess'));
    emit('decided', updated);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deciding.value = null;
  }
}

async function handleReject(): Promise<void> {
  if (!activeRun.value || deciding.value !== null) {
    return;
  }
  deciding.value = 'reject';
  try {
    const updated = await rejectAutomationRuleRun(activeRun.value.id, {
      decision_note: decisionNote.value.trim() || null,
    });
    activeRun.value = updated;
    message.success(t('automation.runs.rejectSuccess'));
    emit('decided', updated);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deciding.value = null;
  }
}
</script>

<template>
  <a-drawer
    :open="open"
    :title="
      activeRun
        ? `${t('automation.runs.previewTitle')} #${activeRun.id}`
        : t('automation.runs.previewTitle')
    "
    :width="820"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <a-spin :spinning="loading">
      <div v-if="activeRun" class="preview-stack">
        <p class="drawer-subtitle">{{ t('automation.runs.previewSubtitle') }}</p>

        <a-alert
          v-if="activeRun.error_message"
          type="error"
          show-icon
          :message="t('automation.runs.errorMessage')"
          :description="activeRun.error_message"
        />

        <a-alert
          v-if="(activeRun.skipped_count ?? 0) > 0"
          type="warning"
          show-icon
          :message="
            t('automation.runs.cooldownSkippedNotice', {
              count: activeRun.skipped_count,
            })
          "
        />

        <!-- Summary Stats Cards -->
        <div class="stats-grid">
          <div class="stat-card">
            <span class="stat-label">{{ t('automation.runs.matchedCount') }}</span>
            <span class="stat-value tabular-nums">{{ activeRun.matched_count ?? 0 }}</span>
          </div>
          <div class="stat-card stat-success">
            <span class="stat-label">{{ t('automation.runs.executedCount') }}</span>
            <span class="stat-value tabular-nums">{{ activeRun.executed_count ?? 0 }}</span>
          </div>
          <div class="stat-card stat-warning">
            <span class="stat-label">{{ t('automation.runs.skippedCount') }}</span>
            <span class="stat-value tabular-nums">{{ activeRun.skipped_count ?? 0 }}</span>
          </div>
          <div class="stat-card stat-danger">
            <span class="stat-label">{{ t('automation.runs.failedCount') }}</span>
            <span class="stat-value tabular-nums">{{ activeRun.failed_count ?? 0 }}</span>
          </div>
        </div>

        <!-- Run Metadata -->
        <a-descriptions bordered size="small" :column="2">
          <a-descriptions-item :label="t('automation.runs.ruleName')">
            {{ activeRun.rule_name || activeRun.rule?.name || `#${activeRun.rule_id}` }}
          </a-descriptions-item>

          <a-descriptions-item :label="t('automation.rules.entityType')">
            <a-tag>{{ resolveEntityTypeLabel(activeRun.entity_type || activeRun.rule?.entity_type) }}</a-tag>
          </a-descriptions-item>

          <a-descriptions-item :label="t('automation.runs.runMode')">
            <a-tag :color="resolveModeColor(activeRun.run_mode)">
              {{ resolveModeLabel(activeRun.run_mode) }}
            </a-tag>
          </a-descriptions-item>

          <a-descriptions-item :label="t('automation.runs.status')">
            <a-tag :color="resolveRunStatusColor(activeRun.status)">
              {{ resolveRunStatusLabel(activeRun.status) }}
            </a-tag>
          </a-descriptions-item>

          <a-descriptions-item :label="t('automation.runs.triggeredBy')">
            {{
              activeRun.triggered_by_name ||
              (activeRun.triggered_by_user_id ? `#${activeRun.triggered_by_user_id}` : 'Scheduler')
            }}
          </a-descriptions-item>

          <a-descriptions-item :label="t('automation.runs.startedAt')">
            <span class="tabular-nums">
              {{ formatDateTime(activeRun.started_at, appStore.timezone) }}
            </span>
          </a-descriptions-item>

          <a-descriptions-item :label="t('automation.runs.finishedAt')">
            <span class="tabular-nums">
              {{ formatDateTime(activeRun.finished_at, appStore.timezone) }}
            </span>
          </a-descriptions-item>

          <a-descriptions-item
            v-if="activeRun.decided_by_name || activeRun.decided_at"
            :label="t('automation.runs.decidedBy')"
          >
            <span>{{ activeRun.decided_by_name || `#${activeRun.decided_by_user_id}` }}</span>
            <span v-if="activeRun.decided_at" class="decided-time tabular-nums">
              · {{ formatDateTime(activeRun.decided_at, appStore.timezone) }}
            </span>
          </a-descriptions-item>

          <a-descriptions-item
            v-if="activeRun.decision_note"
            :label="t('automation.runs.decisionNote')"
            :span="2"
          >
            {{ activeRun.decision_note }}
          </a-descriptions-item>
        </a-descriptions>

        <!-- Preview Items Diff Table -->
        <div class="table-section">
          <div class="section-heading">{{ t('automation.runs.beforeAfterDiff') }}</div>
          <a-table
            v-if="previewItems.length > 0"
            size="small"
            bordered
            :row-key="(record: AutomationRulePreviewItem) => `${record.entity_type}-${record.entity_id}-${record.action}`"
            :columns="previewColumns"
            :data-source="previewItems"
            :pagination="false"
            :scroll="{ x: 960 }"
          >
            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'entity_name'">
                <div class="entity-cell">
                  <span class="entity-name">
                    {{
                      asPreviewItem(record).entity_name ||
                      asPreviewItem(record).label ||
                      `#${asPreviewItem(record).entity_id}`
                    }}
                  </span>
                  <span class="entity-meta mono-text">
                    {{ resolveEntityTypeLabel(asPreviewItem(record).entity_type) }} #{{
                      asPreviewItem(record).entity_id
                    }}
                    <template v-if="asPreviewItem(record).campaign_name">
                      · {{ asPreviewItem(record).campaign_name }}
                    </template>
                  </span>
                </div>
              </template>

              <template v-else-if="column.key === 'action'">
                <a-tag color="geekblue">
                  {{ resolveActionLabel(asPreviewItem(record).action) }}
                </a-tag>
              </template>

              <template v-else-if="column.key === 'before_value'">
                <span class="diff-before mono-text tabular-nums">
                  {{ formatDiffValue(asPreviewItem(record).before_value, asPreviewItem(record).before) }}
                </span>
              </template>

              <template v-else-if="column.key === 'after_value'">
                <span class="diff-after-wrap mono-text tabular-nums">
                  <ArrowRightOutlined class="diff-arrow" />
                  <span class="diff-after">
                    {{ formatDiffValue(asPreviewItem(record).after_value, asPreviewItem(record).after) }}
                  </span>
                </span>
              </template>

              <template v-else-if="column.key === 'metrics'">
                <div v-if="metricEntries(asPreviewItem(record).metrics).length > 0" class="metrics-tags">
                  <span
                    v-for="entry in metricEntries(asPreviewItem(record).metrics)"
                    :key="entry.key"
                    class="metric-pill tabular-nums"
                  >
                    {{ entry.key }}: <strong>{{ entry.value }}</strong>
                  </span>
                </div>
                <span v-else class="muted-text">--</span>
              </template>

              <template v-else-if="column.key === 'status'">
                <div class="status-cell">
                  <a-tag :color="resolvePreviewItemStatusColor(asPreviewItem(record))">
                    {{ resolvePreviewItemStatusLabel(asPreviewItem(record)) }}
                  </a-tag>
                  <a-tag v-if="asPreviewItem(record).cooldown_skipped" color="orange" class="mini-tag">
                    Cooldown
                  </a-tag>
                </div>
              </template>

              <template v-else-if="column.key === 'reason'">
                <span v-if="asPreviewItem(record).error" class="error-text">
                  {{ asPreviewItem(record).error }}
                </span>
                <span v-else-if="asPreviewItem(record).reason" class="reason-text">
                  {{ asPreviewItem(record).reason }}
                </span>
                <span v-else class="muted-text">--</span>
              </template>
            </template>
          </a-table>

          <a-empty v-else :description="t('automation.runs.noPreviewItems')" />
        </div>

        <!-- Inline Approval / Reject Panel -->
        <div
          v-if="canDecide"
          v-permission="'automation.rules.manage'"
          class="approval-panel"
        >
          <div class="approval-title">{{ t('automation.runs.approveTitle') }}</div>
          <a-textarea
            v-model:value="decisionNote"
            :rows="2"
            :placeholder="t('automation.runs.decisionNotePlaceholder')"
          />
          <div class="approval-actions">
            <a-popconfirm
              :title="t('automation.runs.rejectConfirm')"
              :ok-text="t('common.confirm')"
              :cancel-text="t('common.cancel')"
              @confirm="handleReject"
            >
              <a-button danger :loading="deciding === 'reject'" :disabled="deciding !== null">
                <template #icon><CloseCircleOutlined /></template>
                {{ t('automation.runs.reject') }}
              </a-button>
            </a-popconfirm>

            <a-popconfirm
              :title="t('automation.runs.approveConfirm')"
              :ok-text="t('common.confirm')"
              :cancel-text="t('common.cancel')"
              @confirm="handleApprove"
            >
              <a-button
                type="primary"
                :loading="deciding === 'approve'"
                :disabled="deciding !== null"
              >
                <template #icon><CheckCircleOutlined /></template>
                {{ t('automation.runs.approve') }}
              </a-button>
            </a-popconfirm>
          </div>
        </div>
      </div>
    </a-spin>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.close') }}</a-button>
      </div>
    </template>
  </a-drawer>
</template>

<style scoped>
.preview-stack {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.drawer-subtitle {
  margin: 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.stats-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
}

.stat-card {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
}

.stat-card.stat-success {
  border-color: var(--status-success);
  background-color: var(--status-success-soft);
}

.stat-card.stat-warning {
  border-color: var(--status-warning);
  background-color: var(--status-warning-soft);
}

.stat-card.stat-danger {
  border-color: var(--status-danger);
  background-color: var(--status-danger-soft);
}

.stat-label {
  width: 100%;
  font-size: 11px;
  color: var(--text-secondary);
}

.stat-value {
  font-size: 18px;
  font-weight: 700;
  color: var(--text-primary);
  text-align: right;
}

.decided-time {
  font-size: 11px;
  color: var(--text-muted);
}

.table-section {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.section-heading {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.entity-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.entity-name {
  font-weight: 600;
  color: var(--text-primary);
}

.entity-meta {
  font-size: 11px;
  color: var(--text-muted);
}

.diff-before {
  color: var(--text-secondary);
}

.diff-after-wrap {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
}

.diff-arrow {
  font-size: 11px;
  color: var(--text-muted);
}

.diff-after {
  font-weight: 700;
  color: var(--accent-primary);
}

.metrics-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.metric-pill {
  font-size: 11px;
  padding: 1px 6px;
  border-radius: 4px;
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
}

.metric-pill strong {
  color: var(--text-primary);
}

.status-cell {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}

.mini-tag {
  margin: 0;
  font-size: 10px;
}

.error-text {
  font-size: 12px;
  color: var(--status-danger);
}

.reason-text {
  font-size: 12px;
  color: var(--text-secondary);
}

.muted-text {
  color: var(--text-muted);
}

.approval-panel {
  padding: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--status-warning);
  background-color: var(--status-warning-soft);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.approval-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.approval-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
}

@media (max-width: 680px) {
  .stats-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
