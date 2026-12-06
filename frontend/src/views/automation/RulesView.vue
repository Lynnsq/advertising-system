<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message, notification } from 'ant-design-vue';
import type { TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  CheckOutlined,
  CloseOutlined,
  DeleteOutlined,
  EditOutlined,
  ExperimentOutlined,
  EyeOutlined,
  PlayCircleOutlined,
  PlusOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import {
  approveAutomationRuleRun,
  deleteAutomationRule,
  dryRunAutomationRule,
  executeAutomationRule,
  fetchAutomationRuleRuns,
  fetchAutomationRules,
  rejectAutomationRuleRun,
  updateAutomationRule,
} from '@/api/automation';
import { extractApiError } from '@/api/http';
import ProTable from '@/components/ProTable/ProTable.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { ProTableColumn, ProTablePaginationConfig } from '@/types/phase2';
import {
  AUTOMATION_ENTITY_TYPES,
  AUTOMATION_EXECUTION_MODES,
  AUTOMATION_RULE_RUN_STATUSES,
  type AutomationRuleItem,
  type AutomationRuleQuery,
  type AutomationRuleRunItem,
  type AutomationRuleRunQuery,
} from '@/types/phase4';
import { formatDateTime } from '@/utils/dayjs';
import RuleFormDrawer from './components/RuleFormDrawer.vue';
import RuleRunPreviewDrawer from './components/RuleRunPreviewDrawer.vue';

const { t, te } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('automation.rules.manage'));

const activeTab = ref<'rules' | 'runs'>('rules');

// Rules state
const rulesLoading = ref(false);
const rules = ref<AutomationRuleItem[]>([]);
const rulesTotal = ref(0);
const togglingRuleId = ref<number | null>(null);
const dryRunningRuleId = ref<number | null>(null);
const executingRuleId = ref<number | null>(null);
const deletingRuleId = ref<number | null>(null);

const ruleFilters = reactive<{
  keyword: string;
  entity_type: string | undefined;
  execution_mode: string | undefined;
  is_enabled: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  entity_type: undefined,
  execution_mode: undefined,
  is_enabled: undefined,
  page: 1,
  per_page: 20,
});

// Runs state
const runsLoading = ref(false);
const runsLoadedOnce = ref(false);
const runs = ref<AutomationRuleRunItem[]>([]);
const runsTotal = ref(0);
const decidingRunId = ref<number | null>(null);

const runFilters = reactive<{
  rule_id: number | undefined;
  run_mode: string | undefined;
  status: string | undefined;
  page: number;
  per_page: number;
}>({
  rule_id: undefined,
  run_mode: undefined,
  status: undefined,
  page: 1,
  per_page: 20,
});

// Drawers state
const formDrawerOpen = ref(false);
const editingRule = ref<AutomationRuleItem | null>(null);
const previewDrawerOpen = ref(false);
const previewRun = ref<AutomationRuleRunItem | null>(null);

const entityTypeOptions = computed(() =>
  AUTOMATION_ENTITY_TYPES.map((value) => ({
    value,
    label: t(`automation.entityTypes.${value}`),
  })),
);

const executionModeOptions = computed(() =>
  AUTOMATION_EXECUTION_MODES.map((value) => ({
    value,
    label: t(`automation.executionModes.${value}`),
  })),
);

const enabledOptions = computed(() => [
  { value: 'true', label: t('common.enabled') },
  { value: 'false', label: t('common.disabled') },
]);

const runStatusOptions = computed(() =>
  AUTOMATION_RULE_RUN_STATUSES.map((value) => ({
    value,
    label: t(`automation.runs.statuses.${value}`),
  })),
);

const ruleSelectOptions = computed(() =>
  rules.value.map((r) => ({
    value: r.id,
    label: `${r.name} (#${r.id})`,
  })),
);

const rulesPagination = computed<ProTablePaginationConfig>(() => ({
  current: ruleFilters.page,
  pageSize: ruleFilters.per_page,
  total: rulesTotal.value,
}));

const runsPagination = computed<ProTablePaginationConfig>(() => ({
  current: runFilters.page,
  pageSize: runFilters.per_page,
  total: runsTotal.value,
}));

const ruleColumns = computed<Array<ProTableColumn<AutomationRuleItem>>>(() => [
  {
    key: 'name',
    title: t('automation.rules.name'),
    dataIndex: 'name',
    width: 260,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'entity_type',
    title: t('automation.rules.entityType'),
    dataIndex: 'entity_type',
    width: 170,
  },
  {
    key: 'execution_mode',
    title: t('automation.rules.executionMode'),
    dataIndex: 'execution_mode',
    width: 175,
  },
  {
    key: 'conditions_count',
    title: t('automation.rules.conditionsCount'),
    width: 100,
    isNumeric: true,
  },
  {
    key: 'actions_count',
    title: t('automation.rules.actionsCount'),
    width: 100,
    isNumeric: true,
  },
  {
    key: 'cooldown_hours',
    title: t('automation.rules.cooldownHours'),
    dataIndex: 'cooldown_hours',
    width: 120,
    isNumeric: true,
  },
  {
    key: 'is_enabled',
    title: t('automation.rules.isEnabled'),
    dataIndex: 'is_enabled',
    width: 100,
  },
  {
    key: 'last_run_at',
    title: t('automation.rules.lastRunAt'),
    dataIndex: 'last_run_at',
    width: 170,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 280,
    fixed: 'right',
    hideable: false,
  },
]);

const runColumns = computed<Array<ProTableColumn<AutomationRuleRunItem>>>(() => [
  {
    key: 'id',
    title: t('automation.runs.runId'),
    dataIndex: 'id',
    width: 90,
    isNumeric: true,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'rule_name',
    title: t('automation.runs.ruleName'),
    width: 220,
    hideable: false,
  },
  {
    key: 'entity_type',
    title: t('automation.rules.entityType'),
    width: 155,
  },
  {
    key: 'run_mode',
    title: t('automation.runs.runMode'),
    dataIndex: 'run_mode',
    width: 155,
  },
  {
    key: 'status',
    title: t('automation.runs.status'),
    dataIndex: 'status',
    width: 150,
  },
  {
    key: 'matched_count',
    title: t('automation.runs.matchedCount'),
    dataIndex: 'matched_count',
    width: 95,
    isNumeric: true,
  },
  {
    key: 'executed_count',
    title: t('automation.runs.executedCount'),
    dataIndex: 'executed_count',
    width: 95,
    isNumeric: true,
  },
  {
    key: 'skipped_count',
    title: t('automation.runs.skippedCount'),
    dataIndex: 'skipped_count',
    width: 125,
    isNumeric: true,
  },
  {
    key: 'failed_count',
    title: t('automation.runs.failedCount'),
    dataIndex: 'failed_count',
    width: 90,
    isNumeric: true,
  },
  {
    key: 'triggered_by_name',
    title: t('automation.runs.triggeredBy'),
    dataIndex: 'triggered_by_name',
    width: 130,
  },
  {
    key: 'started_at',
    title: t('automation.runs.startedAt'),
    dataIndex: 'started_at',
    width: 165,
  },
  {
    key: 'finished_at',
    title: t('automation.runs.finishedAt'),
    dataIndex: 'finished_at',
    width: 165,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 245,
    fixed: 'right',
    hideable: false,
  },
]);

function asRule(record: unknown): AutomationRuleItem {
  return record as AutomationRuleItem;
}

function asRun(record: unknown): AutomationRuleRunItem {
  return record as AutomationRuleRunItem;
}

function resolveEntityTypeLabel(entityType: string | null | undefined): string {
  if (!entityType) {
    return '--';
  }
  const key = `automation.entityTypes.${entityType}`;
  return te(key) ? t(key) : entityType;
}

function resolveExecutionModeLabel(mode: string | undefined): string {
  if (!mode) {
    return '--';
  }
  const key = `automation.executionModes.${mode}`;
  return te(key) ? t(key) : mode;
}

function resolveExecutionModeColor(mode: string | undefined): string {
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

function resolveRunStatusLabel(status: string | undefined): string {
  if (!status) {
    return '--';
  }
  const key = `automation.runs.statuses.${status}`;
  return te(key) ? t(key) : status;
}

function resolveRunStatusColor(status: string | undefined): string {
  switch (status) {
    case 'completed':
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
    case 'queued':
    default:
      return 'default';
  }
}

function getConditionsCount(rule: AutomationRuleItem): number {
  if (Array.isArray(rule.conditions?.items)) {
    return rule.conditions.items.length;
  }
  if (Array.isArray(rule.conditions?.conditions)) {
    return rule.conditions.conditions.length;
  }
  return 0;
}

function getActionsCount(rule: AutomationRuleItem): number {
  return Array.isArray(rule.actions) ? rule.actions.length : 0;
}

function buildRuleQuery(): AutomationRuleQuery {
  return {
    page: ruleFilters.page,
    per_page: ruleFilters.per_page,
    keyword: ruleFilters.keyword.trim() || undefined,
    entity_type: ruleFilters.entity_type,
    execution_mode: ruleFilters.execution_mode,
    is_enabled:
      ruleFilters.is_enabled === 'true'
        ? true
        : ruleFilters.is_enabled === 'false'
          ? false
          : undefined,
  };
}

function buildRunQuery(): AutomationRuleRunQuery {
  return {
    page: runFilters.page,
    per_page: runFilters.per_page,
    rule_id: runFilters.rule_id,
    run_mode: runFilters.run_mode,
    status: runFilters.status,
  };
}

async function loadRules(): Promise<void> {
  if (requiresTenantSelection.value || rulesLoading.value) {
    return;
  }
  rulesLoading.value = true;
  try {
    const res = await fetchAutomationRules(buildRuleQuery());
    rules.value = res.items;
    rulesTotal.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    rulesLoading.value = false;
  }
}

async function loadRuns(): Promise<void> {
  if (requiresTenantSelection.value || runsLoading.value) {
    return;
  }
  runsLoading.value = true;
  try {
    const res = await fetchAutomationRuleRuns(buildRunQuery());
    runs.value = res.items;
    runsTotal.value = res.pagination.total;
    runsLoadedOnce.value = true;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    runsLoading.value = false;
  }
}

function handleRulesSearch(): void {
  ruleFilters.page = 1;
  void loadRules();
}

function handleRulesReset(): void {
  ruleFilters.keyword = '';
  ruleFilters.entity_type = undefined;
  ruleFilters.execution_mode = undefined;
  ruleFilters.is_enabled = undefined;
  ruleFilters.page = 1;
  void loadRules();
}

function handleRulesPageChange(page: number, pageSize: number): void {
  ruleFilters.page = page;
  ruleFilters.per_page = pageSize;
  void loadRules();
}

function handleRunsSearch(): void {
  runFilters.page = 1;
  void loadRuns();
}

function handleRunsReset(): void {
  runFilters.rule_id = undefined;
  runFilters.run_mode = undefined;
  runFilters.status = undefined;
  runFilters.page = 1;
  void loadRuns();
}

function handleRunsPageChange(page: number, pageSize: number): void {
  runFilters.page = page;
  runFilters.per_page = pageSize;
  void loadRuns();
}

function handleTableChangeNoop(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function openCreateDrawer(): void {
  editingRule.value = null;
  formDrawerOpen.value = true;
}

function openEditDrawer(rule: AutomationRuleItem): void {
  editingRule.value = rule;
  formDrawerOpen.value = true;
}

function openPreviewDrawer(run: AutomationRuleRunItem): void {
  previewRun.value = run;
  previewDrawerOpen.value = true;
}

async function handleToggleEnabled(rule: AutomationRuleItem, checked: boolean): Promise<void> {
  if (!canManage.value || togglingRuleId.value !== null) {
    return;
  }
  togglingRuleId.value = rule.id;
  const previous = rule.is_enabled;
  rule.is_enabled = checked;
  try {
    const updated = await updateAutomationRule(rule.id, { is_enabled: checked });
    const idx = rules.value.findIndex((item) => item.id === rule.id);
    if (idx !== -1) {
      rules.value[idx] = updated;
    }
    message.success(t('common.updateSuccess'));
  } catch (err: unknown) {
    rule.is_enabled = previous;
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    togglingRuleId.value = null;
  }
}

async function handleDryRun(rule: AutomationRuleItem): Promise<void> {
  if (!canManage.value || dryRunningRuleId.value !== null) {
    return;
  }
  dryRunningRuleId.value = rule.id;
  try {
    const run = await dryRunAutomationRule(rule.id);
    message.success(t('automation.rules.dryRunSuccess'));
    openPreviewDrawer(run);
    await Promise.all([loadRules(), loadRuns()]);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    dryRunningRuleId.value = null;
  }
}

async function handleExecute(rule: AutomationRuleItem): Promise<void> {
  if (!canManage.value || executingRuleId.value !== null) {
    return;
  }
  executingRuleId.value = rule.id;
  try {
    const run = await executeAutomationRule(rule.id);
    if (rule.execution_mode === 'approval' || run.status === 'pending_approval') {
      notification.info({
        message: rule.name,
        description: t('automation.rules.pendingApprovalNotice'),
      });
    } else if (rule.execution_mode === 'dry_run' || run.status === 'previewed') {
      message.success(t('automation.rules.dryRunSuccess'));
    } else {
      message.success(t('automation.rules.executeSuccess'));
    }
    openPreviewDrawer(run);
    await Promise.all([loadRules(), loadRuns()]);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    executingRuleId.value = null;
  }
}

async function handleDeleteRule(rule: AutomationRuleItem): Promise<void> {
  if (!canManage.value || deletingRuleId.value !== null) {
    return;
  }
  deletingRuleId.value = rule.id;
  try {
    await deleteAutomationRule(rule.id);
    message.success(t('common.deleteSuccess'));
    if (rules.value.length === 1 && ruleFilters.page > 1) {
      ruleFilters.page -= 1;
    }
    await loadRules();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingRuleId.value = null;
  }
}

async function handleQuickApprove(run: AutomationRuleRunItem): Promise<void> {
  if (!canManage.value || decidingRunId.value !== null) {
    return;
  }
  decidingRunId.value = run.id;
  try {
    const updated = await approveAutomationRuleRun(run.id);
    message.success(t('automation.runs.approveSuccess'));
    const idx = runs.value.findIndex((item) => item.id === run.id);
    if (idx !== -1) {
      runs.value[idx] = updated;
    }
    await loadRules();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    decidingRunId.value = null;
  }
}

async function handleQuickReject(run: AutomationRuleRunItem): Promise<void> {
  if (!canManage.value || decidingRunId.value !== null) {
    return;
  }
  decidingRunId.value = run.id;
  try {
    const updated = await rejectAutomationRuleRun(run.id);
    message.success(t('automation.runs.rejectSuccess'));
    const idx = runs.value.findIndex((item) => item.id === run.id);
    if (idx !== -1) {
      runs.value[idx] = updated;
    }
    await loadRules();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    decidingRunId.value = null;
  }
}

function handleRuleSaved(): void {
  void loadRules();
}

function handleRunDecided(updated: AutomationRuleRunItem): void {
  const idx = runs.value.findIndex((item) => item.id === updated.id);
  if (idx !== -1) {
    runs.value[idx] = updated;
  } else {
    void loadRuns();
  }
  void loadRules();
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

watch(activeTab, (tab) => {
  if (tab === 'runs' && !runsLoadedOnce.value && !requiresTenantSelection.value) {
    void loadRuns();
  }
});

onMounted(() => {
  void loadRules();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('automation.title') }}</h1>
        <p class="page-header-subtitle">{{ t('automation.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'automation.rules.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('automation.rules.create') }}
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
      <div class="b2b-card tabs-card">
        <a-tabs v-model:activeKey="activeTab" size="small">
          <a-tab-pane key="rules" :tab="t('automation.tabs.rules')">
            <ProTable
              table-key="automation-rules"
              :columns="ruleColumns"
              :data-source="rules"
              :loading="rulesLoading"
              :pagination="rulesPagination"
              :exportable="false"
              :selectable="false"
              :scroll-x="1480"
              @refresh="loadRules"
              @page-change="handleRulesPageChange"
              @change="handleTableChangeNoop"
            >
              <template #emptyText>
                <a-empty :description="t('automation.rules.empty')" />
              </template>

              <template #filters>
                <a-input
                  v-model:value="ruleFilters.keyword"
                  :placeholder="t('phase2.filters.keyword')"
                  allow-clear
                  size="small"
                  class="filter-input"
                  @press-enter="handleRulesSearch"
                />

                <a-select
                  v-model:value="ruleFilters.entity_type"
                  :options="entityTypeOptions"
                  :placeholder="t('automation.rules.entityType')"
                  allow-clear
                  size="small"
                  class="filter-select"
                  @change="handleRulesSearch"
                />

                <a-select
                  v-model:value="ruleFilters.execution_mode"
                  :options="executionModeOptions"
                  :placeholder="t('automation.rules.executionMode')"
                  allow-clear
                  size="small"
                  class="filter-select"
                  @change="handleRulesSearch"
                />

                <a-select
                  v-model:value="ruleFilters.is_enabled"
                  :options="enabledOptions"
                  :placeholder="t('automation.rules.isEnabled')"
                  allow-clear
                  size="small"
                  class="filter-select-sm"
                  @change="handleRulesSearch"
                />

                <a-button type="primary" size="small" @click="handleRulesSearch">
                  <template #icon><SearchOutlined /></template>
                  {{ t('common.search') }}
                </a-button>
                <a-button size="small" @click="handleRulesReset">
                  {{ t('common.reset') }}
                </a-button>
              </template>

              <template #bodyCell="{ column, record }">
                <template v-if="column.key === 'name'">
                  <div class="rule-name-cell">
                    <span class="rule-name-text">{{ asRule(record).name }}</span>
                    <div class="rule-subline">
                      <span class="cron-badge mono-text">{{ asRule(record).schedule_cron }}</span>
                      <span v-if="asRule(record).description" class="rule-desc">
                        {{ asRule(record).description }}
                      </span>
                    </div>
                  </div>
                </template>

                <template v-else-if="column.key === 'entity_type'">
                  <a-tag>{{ resolveEntityTypeLabel(asRule(record).entity_type) }}</a-tag>
                </template>

                <template v-else-if="column.key === 'execution_mode'">
                  <a-tag :color="resolveExecutionModeColor(asRule(record).execution_mode)">
                    {{ resolveExecutionModeLabel(asRule(record).execution_mode) }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'conditions_count'">
                  <span class="tabular-nums">{{ getConditionsCount(asRule(record)) }}</span>
                </template>

                <template v-else-if="column.key === 'actions_count'">
                  <span class="tabular-nums">{{ getActionsCount(asRule(record)) }}</span>
                </template>

                <template v-else-if="column.key === 'cooldown_hours'">
                  <span class="tabular-nums">{{ asRule(record).cooldown_hours }}h</span>
                </template>

                <template v-else-if="column.key === 'is_enabled'">
                  <a-switch
                    :checked="asRule(record).is_enabled"
                    size="small"
                    :disabled="!canManage"
                    :loading="togglingRuleId === asRule(record).id"
                    @change="(checked: unknown) => handleToggleEnabled(asRule(record), Boolean(checked))"
                  />
                </template>

                <template v-else-if="column.key === 'last_run_at'">
                  <span class="tabular-nums">
                    {{ formatDateTime(asRule(record).last_run_at, appStore.timezone) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'actions'">
                  <div class="row-actions">
                    <a-tooltip :title="t('automation.rules.dryRun')">
                      <a-button
                        v-permission="'automation.rules.manage'"
                        type="link"
                        size="small"
                        :loading="dryRunningRuleId === asRule(record).id"
                        @click="handleDryRun(asRule(record))"
                      >
                        <template #icon><ExperimentOutlined /></template>
                        {{ t('automation.rules.dryRun') }}
                      </a-button>
                    </a-tooltip>

                    <a-tooltip :title="t('automation.rules.execute')">
                      <a-button
                        v-permission="'automation.rules.manage'"
                        type="link"
                        size="small"
                        :loading="executingRuleId === asRule(record).id"
                        @click="handleExecute(asRule(record))"
                      >
                        <template #icon><PlayCircleOutlined /></template>
                        {{ t('automation.rules.execute') }}
                      </a-button>
                    </a-tooltip>

                    <a-tooltip :title="t('common.edit')">
                      <a-button
                        v-permission="'automation.rules.manage'"
                        type="link"
                        size="small"
                        @click="openEditDrawer(asRule(record))"
                      >
                        <template #icon><EditOutlined /></template>
                      </a-button>
                    </a-tooltip>

                    <span v-permission="'automation.rules.manage'">
                      <a-popconfirm
                        :title="t('automation.rules.deleteConfirm', { name: asRule(record).name })"
                        :ok-text="t('common.confirm')"
                        :cancel-text="t('common.cancel')"
                        @confirm="handleDeleteRule(asRule(record))"
                      >
                        <a-button
                          type="link"
                          size="small"
                          danger
                          :loading="deletingRuleId === asRule(record).id"
                        >
                          <template #icon><DeleteOutlined /></template>
                        </a-button>
                      </a-popconfirm>
                    </span>
                  </div>
                </template>
              </template>
            </ProTable>
          </a-tab-pane>

          <a-tab-pane key="runs" :tab="t('automation.tabs.runs')">
            <ProTable
              table-key="automation-rule-runs"
              :columns="runColumns"
              :data-source="runs"
              :loading="runsLoading"
              :pagination="runsPagination"
              :exportable="false"
              :selectable="false"
              :scroll-x="1750"
              @refresh="loadRuns"
              @page-change="handleRunsPageChange"
              @change="handleTableChangeNoop"
            >
              <template #filters>
                <a-select
                  v-model:value="runFilters.rule_id"
                  :options="ruleSelectOptions"
                  :placeholder="t('automation.runs.ruleName')"
                  allow-clear
                  show-search
                  option-filter-prop="label"
                  size="small"
                  class="filter-select-lg"
                  @change="handleRunsSearch"
                />

                <a-select
                  v-model:value="runFilters.run_mode"
                  :options="executionModeOptions"
                  :placeholder="t('automation.runs.runMode')"
                  allow-clear
                  size="small"
                  class="filter-select"
                  @change="handleRunsSearch"
                />

                <a-select
                  v-model:value="runFilters.status"
                  :options="runStatusOptions"
                  :placeholder="t('automation.runs.status')"
                  allow-clear
                  size="small"
                  class="filter-select"
                  @change="handleRunsSearch"
                />

                <a-button type="primary" size="small" @click="handleRunsSearch">
                  <template #icon><SearchOutlined /></template>
                  {{ t('common.search') }}
                </a-button>
                <a-button size="small" @click="handleRunsReset">
                  {{ t('common.reset') }}
                </a-button>
              </template>

              <template #bodyCell="{ column, record }">
                <template v-if="column.key === 'id'">
                  <span class="mono-text tabular-nums">#{{ asRun(record).id }}</span>
                </template>

                <template v-else-if="column.key === 'rule_name'">
                  <span class="rule-name-text">
                    {{
                      asRun(record).rule_name ||
                      asRun(record).rule?.name ||
                      `#${asRun(record).rule_id}`
                    }}
                  </span>
                </template>

                <template v-else-if="column.key === 'entity_type'">
                  <a-tag>
                    {{
                      resolveEntityTypeLabel(
                        asRun(record).entity_type || asRun(record).rule?.entity_type,
                      )
                    }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'run_mode'">
                  <a-tag :color="resolveExecutionModeColor(asRun(record).run_mode)">
                    {{ resolveExecutionModeLabel(asRun(record).run_mode) }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'status'">
                  <a-tag :color="resolveRunStatusColor(asRun(record).status)">
                    {{ resolveRunStatusLabel(asRun(record).status) }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'matched_count'">
                  <span class="tabular-nums">{{ asRun(record).matched_count ?? 0 }}</span>
                </template>

                <template v-else-if="column.key === 'executed_count'">
                  <span class="tabular-nums">{{ asRun(record).executed_count ?? 0 }}</span>
                </template>

                <template v-else-if="column.key === 'skipped_count'">
                  <span class="tabular-nums">{{ asRun(record).skipped_count ?? 0 }}</span>
                </template>

                <template v-else-if="column.key === 'failed_count'">
                  <span class="tabular-nums" :class="{ 'text-danger': (asRun(record).failed_count ?? 0) > 0 }">
                    {{ asRun(record).failed_count ?? 0 }}
                  </span>
                </template>

                <template v-else-if="column.key === 'triggered_by_name'">
                  <span>
                    {{
                      asRun(record).triggered_by_name ||
                      (asRun(record).triggered_by_user_id
                        ? `#${asRun(record).triggered_by_user_id}`
                        : 'Scheduler')
                    }}
                  </span>
                </template>

                <template v-else-if="column.key === 'started_at'">
                  <span class="tabular-nums">
                    {{ formatDateTime(asRun(record).started_at, appStore.timezone) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'finished_at'">
                  <span class="tabular-nums">
                    {{ formatDateTime(asRun(record).finished_at, appStore.timezone) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'actions'">
                  <div class="row-actions">
                    <a-button type="link" size="small" @click="openPreviewDrawer(asRun(record))">
                      <template #icon><EyeOutlined /></template>
                      {{ t('automation.runs.inspectPreview') }}
                    </a-button>

                    <template v-if="asRun(record).status === 'pending_approval'">
                      <span v-permission="'automation.rules.manage'" class="row-actions">
                        <a-popconfirm
                          :title="t('automation.runs.approveConfirm')"
                          :ok-text="t('common.confirm')"
                          :cancel-text="t('common.cancel')"
                          @confirm="handleQuickApprove(asRun(record))"
                        >
                          <a-tooltip :title="t('automation.runs.approve')">
                            <a-button
                              type="link"
                              size="small"
                              :loading="decidingRunId === asRun(record).id"
                            >
                              <template #icon><CheckOutlined /></template>
                            </a-button>
                          </a-tooltip>
                        </a-popconfirm>

                        <a-popconfirm
                          :title="t('automation.runs.rejectConfirm')"
                          :ok-text="t('common.confirm')"
                          :cancel-text="t('common.cancel')"
                          @confirm="handleQuickReject(asRun(record))"
                        >
                          <a-tooltip :title="t('automation.runs.reject')">
                            <a-button
                              type="link"
                              size="small"
                              danger
                              :loading="decidingRunId === asRun(record).id"
                            >
                              <template #icon><CloseOutlined /></template>
                            </a-button>
                          </a-tooltip>
                        </a-popconfirm>
                      </span>
                    </template>
                  </div>
                </template>
              </template>
            </ProTable>
          </a-tab-pane>
        </a-tabs>
      </div>
    </template>

    <RuleFormDrawer
      v-model:open="formDrawerOpen"
      :rule="editingRule"
      @saved="handleRuleSaved"
    />

    <RuleRunPreviewDrawer
      v-model:open="previewDrawerOpen"
      :run="previewRun"
      @decided="handleRunDecided"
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

.tabs-card {
  padding: 12px 16px;
}

.filter-input {
  width: 190px;
}

.filter-select {
  width: 165px;
}

.filter-select-lg {
  width: 220px;
}

.filter-select-sm {
  width: 120px;
}

.rule-name-cell {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.rule-name-text {
  font-weight: 600;
  color: var(--text-primary);
}

.rule-subline {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.cron-badge {
  font-size: 11px;
  padding: 0 5px;
  border-radius: 4px;
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
}

.rule-desc {
  font-size: 11px;
  color: var(--text-muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 160px;
}

.text-danger {
  color: var(--status-danger);
  font-weight: 600;
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}
</style>
