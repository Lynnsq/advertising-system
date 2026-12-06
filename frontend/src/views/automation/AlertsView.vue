<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message, notification } from 'ant-design-vue';
import type { TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  BankOutlined,
  BellOutlined,
  DeleteOutlined,
  EditOutlined,
  EyeOutlined,
  KeyOutlined,
  PlayCircleOutlined,
  PlusOutlined,
  SearchOutlined,
  SendOutlined,
} from '@ant-design/icons-vue';
import {
  deleteAlertRule,
  evaluateAlertRules,
  fetchAlertLog,
  fetchAlertLogs,
  fetchAlertRules,
  testDingTalkWebhook,
  updateAlertRule,
} from '@/api/automation';
import { extractApiError } from '@/api/http';
import { fetchAdAccounts } from '@/api/settings';
import ProTable from '@/components/ProTable/ProTable.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem } from '@/types/phase1';
import type { ProTableColumn, ProTablePaginationConfig } from '@/types/phase2';
import {
  ALERT_DELIVERY_MODES,
  ALERT_DELIVERY_STATUSES,
  ALERT_METRIC_TYPES,
  ALERT_SEVERITIES,
  type AlertLogItem,
  type AlertLogQuery,
  type AlertRuleItem,
  type AlertRuleQuery,
  type EvaluateAlertsPayload,
  type EvaluateAlertsResult,
  type TestDingTalkPayload,
  type TestDingTalkResult,
} from '@/types/phase4';
import { formatDateTime } from '@/utils/dayjs';
import { formatDecimal } from '@/utils/decimal';
import AlertRuleFormDrawer from './components/AlertRuleFormDrawer.vue';

const { t, te } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('alerts.rules.manage'));
const canViewLogs = computed(() => authStore.hasPermission('alerts.logs.view'));

const activeTab = ref<'rules' | 'logs'>('rules');
const adAccounts = ref<AdAccountItem[]>([]);

// Alert Rules state
const rulesLoading = ref(false);
const rules = ref<AlertRuleItem[]>([]);
const rulesTotal = ref(0);
const togglingRuleId = ref<number | null>(null);
const deletingRuleId = ref<number | null>(null);

const ruleFilters = reactive<{
  keyword: string;
  ad_account_id: number | undefined;
  metric_type: string | undefined;
  severity: string | undefined;
  delivery_mode: string | undefined;
  is_enabled: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  ad_account_id: undefined,
  metric_type: undefined,
  severity: undefined,
  delivery_mode: undefined,
  is_enabled: undefined,
  page: 1,
  per_page: 20,
});

// Alert Logs state
const logsLoading = ref(false);
const logsLoadedOnce = ref(false);
const logs = ref<AlertLogItem[]>([]);
const logsTotal = ref(0);

const logFilters = reactive<{
  keyword: string;
  metric_type: string | undefined;
  severity: string | undefined;
  delivery_status: string | undefined;
  delivery_mode: string | undefined;
  circuit_breaker_applied: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  metric_type: undefined,
  severity: undefined,
  delivery_status: undefined,
  delivery_mode: undefined,
  circuit_breaker_applied: undefined,
  page: 1,
  per_page: 20,
});

// Rule Form Drawer
const ruleFormDrawerOpen = ref(false);
const editingRule = ref<AlertRuleItem | null>(null);

// Test DingTalk Drawer
const testDrawerOpen = ref(false);
const testingDingTalk = ref(false);
const testResult = ref<TestDingTalkResult | null>(null);
const testForm = reactive<{
  alert_rule_id: number | undefined;
  delivery_mode: string;
  webhook_url: string;
  webhook_secret: string;
  title: string;
  message: string;
}>({
  alert_rule_id: undefined,
  delivery_mode: 'mock',
  webhook_url: '',
  webhook_secret: '',
  title: '',
  message: '',
});

// Evaluate Alerts Drawer
const evaluateDrawerOpen = ref(false);
const evaluatingAlerts = ref(false);
const evaluateResult = ref<EvaluateAlertsResult | null>(null);
const evaluateForm = reactive<{
  alert_rule_id: number | undefined;
  ad_account_id: number | undefined;
  metric_type: string | undefined;
  dry_run: boolean;
  force: boolean;
  sim_burn_rate: number | null;
  sim_cpc_spike: number | null;
  sim_cvr_drop: number | null;
  sim_api_failure: number | null;
}>({
  alert_rule_id: undefined,
  ad_account_id: undefined,
  metric_type: undefined,
  dry_run: true,
  force: false,
  sim_burn_rate: null,
  sim_cpc_spike: null,
  sim_cvr_drop: null,
  sim_api_failure: null,
});

// Receipt Drawer
const receiptDrawerOpen = ref(false);
const receiptLoading = ref(false);
const detailLog = ref<AlertLogItem | null>(null);

const accountOptions = computed(() =>
  adAccounts.value.map((acc) => ({
    value: acc.id,
    label: `${acc.name} (${acc.external_id})`,
  })),
);

const metricTypeOptions = computed(() =>
  ALERT_METRIC_TYPES.map((value) => ({
    value,
    label: t(`alerts.metricTypes.${value}`),
  })),
);

const severityOptions = computed(() =>
  ALERT_SEVERITIES.map((value) => ({
    value,
    label: t(`alerts.severities.${value}`),
  })),
);

const deliveryModeOptions = computed(() =>
  ALERT_DELIVERY_MODES.map((value) => ({
    value,
    label: t(`alerts.deliveryModes.${value}`),
  })),
);

const deliveryStatusOptions = computed(() =>
  ALERT_DELIVERY_STATUSES.map((value) => ({
    value,
    label: t(`alerts.deliveryStatuses.${value}`),
  })),
);

const enabledOptions = computed(() => [
  { value: 'true', label: t('common.enabled') },
  { value: 'false', label: t('common.disabled') },
]);

const yesNoOptions = computed(() => [
  { value: 'true', label: t('common.yes') },
  { value: 'false', label: t('common.no') },
]);

const ruleSelectOptions = computed(() =>
  rules.value.map((r) => ({
    value: r.id,
    label: `${r.name} (#${r.id} · ${r.delivery_mode})`,
  })),
);

const rulesPagination = computed<ProTablePaginationConfig>(() => ({
  current: ruleFilters.page,
  pageSize: ruleFilters.per_page,
  total: rulesTotal.value,
}));

const logsPagination = computed<ProTablePaginationConfig>(() => ({
  current: logFilters.page,
  pageSize: logFilters.per_page,
  total: logsTotal.value,
}));

const ruleColumns = computed<Array<ProTableColumn<AlertRuleItem>>>(() => [
  {
    key: 'name',
    title: t('alerts.rules.name'),
    dataIndex: 'name',
    width: 230,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'ad_account_name',
    title: t('alerts.rules.adAccount'),
    dataIndex: 'ad_account_name',
    width: 195,
  },
  {
    key: 'metric_type',
    title: t('alerts.rules.metricType'),
    dataIndex: 'metric_type',
    width: 190,
  },
  {
    key: 'severity',
    title: t('alerts.rules.severity'),
    dataIndex: 'severity',
    width: 120,
  },
  {
    key: 'threshold_value',
    title: t('alerts.rules.thresholdValue'),
    dataIndex: 'threshold_value',
    width: 120,
    isNumeric: true,
  },
  {
    key: 'comparison_window_hours',
    title: t('alerts.rules.comparisonWindowHours'),
    dataIndex: 'comparison_window_hours',
    width: 125,
    isNumeric: true,
  },
  {
    key: 'auto_circuit_break',
    title: t('alerts.rules.autoCircuitBreak'),
    dataIndex: 'auto_circuit_break',
    width: 145,
  },
  {
    key: 'delivery_mode',
    title: t('alerts.rules.deliveryMode'),
    dataIndex: 'delivery_mode',
    width: 150,
  },
  {
    key: 'masked_webhook_url',
    title: t('alerts.rules.webhookUrl'),
    width: 245,
  },
  {
    key: 'cooldown_minutes',
    title: t('alerts.rules.cooldownMinutes'),
    dataIndex: 'cooldown_minutes',
    width: 125,
    isNumeric: true,
  },
  {
    key: 'is_enabled',
    title: t('alerts.rules.isEnabled'),
    dataIndex: 'is_enabled',
    width: 100,
  },
  {
    key: 'last_triggered_at',
    title: t('alerts.rules.lastTriggeredAt'),
    dataIndex: 'last_triggered_at',
    width: 165,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 220,
    fixed: 'right',
    hideable: false,
  },
]);

const logColumns = computed<Array<ProTableColumn<AlertLogItem>>>(() => [
  {
    key: 'triggered_at',
    title: t('alerts.logs.triggeredAt'),
    dataIndex: 'triggered_at',
    width: 165,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'alert_rule_name',
    title: t('alerts.logs.ruleName'),
    dataIndex: 'alert_rule_name',
    width: 190,
  },
  {
    key: 'target',
    title: `${t('alerts.logs.adAccount')} / ${t('alerts.logs.campaign')}`,
    width: 210,
  },
  {
    key: 'metric_type',
    title: t('alerts.logs.metricType'),
    dataIndex: 'metric_type',
    width: 185,
  },
  {
    key: 'severity',
    title: t('alerts.logs.severity'),
    dataIndex: 'severity',
    width: 115,
  },
  {
    key: 'title',
    title: t('alerts.logs.alertTitle'),
    dataIndex: 'title',
    width: 240,
  },
  {
    key: 'circuit_breaker_applied',
    title: t('alerts.logs.circuitBreakerApplied'),
    dataIndex: 'circuit_breaker_applied',
    width: 135,
  },
  {
    key: 'delivery_mode',
    title: t('alerts.logs.deliveryMode'),
    dataIndex: 'delivery_mode',
    width: 125,
  },
  {
    key: 'delivery_status',
    title: t('alerts.logs.deliveryStatus'),
    dataIndex: 'delivery_status',
    width: 145,
  },
  {
    key: 'http_status',
    title: t('alerts.logs.httpStatus'),
    dataIndex: 'http_status',
    width: 100,
    isNumeric: true,
  },
  {
    key: 'webhook_target_masked',
    title: t('alerts.logs.webhookTarget'),
    dataIndex: 'webhook_target_masked',
    width: 210,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 150,
    fixed: 'right',
    hideable: false,
  },
]);

function asRule(record: unknown): AlertRuleItem {
  return record as AlertRuleItem;
}

function asLog(record: unknown): AlertLogItem {
  return record as AlertLogItem;
}

function resolveMetricLabel(metricType: string | undefined): string {
  if (!metricType) {
    return '--';
  }
  const key = `alerts.metricTypes.${metricType}`;
  return te(key) ? t(key) : metricType;
}

function resolveSeverityLabel(severity: string | undefined): string {
  if (!severity) {
    return '--';
  }
  const key = `alerts.severities.${severity}`;
  return te(key) ? t(key) : severity;
}

function resolveSeverityColor(severity: string | undefined): string {
  switch (severity) {
    case 'critical':
      return 'error';
    case 'warning':
      return 'warning';
    case 'info':
      return 'blue';
    default:
      return 'default';
  }
}

function resolveDeliveryModeLabel(mode: string | undefined): string {
  if (!mode) {
    return '--';
  }
  const key = `alerts.deliveryModes.${mode}`;
  return te(key) ? t(key) : mode;
}

function resolveDeliveryStatusLabel(status: string | undefined): string {
  if (!status) {
    return '--';
  }
  const key = `alerts.deliveryStatuses.${status}`;
  return te(key) ? t(key) : status;
}

function resolveDeliveryStatusColor(status: string | undefined): string {
  switch (status) {
    case 'sent':
      return 'success';
    case 'mock_sent':
      return 'cyan';
    case 'pending':
      return 'processing';
    case 'failed':
      return 'error';
    default:
      return 'default';
  }
}

function formatJson(obj: Record<string, unknown> | null | undefined): string {
  if (!obj || Object.keys(obj).length === 0) {
    return t('common.none');
  }
  try {
    return JSON.stringify(obj, null, 2);
  } catch {
    return String(obj);
  }
}

function snapshotEntries(
  obj: Record<string, unknown> | null | undefined,
): Array<{ key: string; value: string }> {
  if (!obj || typeof obj !== 'object') {
    return [];
  }
  return Object.entries(obj).map(([key, val]) => ({
    key,
    value:
      val === null || val === undefined
        ? '--'
        : typeof val === 'object'
          ? JSON.stringify(val)
          : String(val),
  }));
}

function buildRuleQuery(): AlertRuleQuery {
  return {
    page: ruleFilters.page,
    per_page: ruleFilters.per_page,
    keyword: ruleFilters.keyword.trim() || undefined,
    ad_account_id: ruleFilters.ad_account_id,
    metric_type: ruleFilters.metric_type,
    severity: ruleFilters.severity,
    delivery_mode: ruleFilters.delivery_mode,
    is_enabled:
      ruleFilters.is_enabled === 'true'
        ? true
        : ruleFilters.is_enabled === 'false'
          ? false
          : undefined,
  };
}

function buildLogQuery(): AlertLogQuery {
  return {
    page: logFilters.page,
    per_page: logFilters.per_page,
    keyword: logFilters.keyword.trim() || undefined,
    metric_type: logFilters.metric_type,
    severity: logFilters.severity,
    delivery_status: logFilters.delivery_status,
    delivery_mode: logFilters.delivery_mode,
    circuit_breaker_applied:
      logFilters.circuit_breaker_applied === 'true'
        ? true
        : logFilters.circuit_breaker_applied === 'false'
          ? false
          : undefined,
  };
}

async function loadAdAccounts(): Promise<void> {
  if (requiresTenantSelection.value || !authStore.hasPermission('settings.ad_accounts.view')) {
    return;
  }
  try {
    const res = await fetchAdAccounts({ per_page: 200 });
    adAccounts.value = res.items;
  } catch {
    // Non-critical reference list
  }
}

async function loadRules(): Promise<void> {
  if (requiresTenantSelection.value || rulesLoading.value) {
    return;
  }
  rulesLoading.value = true;
  try {
    const res = await fetchAlertRules(buildRuleQuery());
    rules.value = res.items;
    rulesTotal.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    rulesLoading.value = false;
  }
}

async function loadLogs(): Promise<void> {
  if (requiresTenantSelection.value || !canViewLogs.value || logsLoading.value) {
    return;
  }
  logsLoading.value = true;
  try {
    const res = await fetchAlertLogs(buildLogQuery());
    logs.value = res.items;
    logsTotal.value = res.pagination.total;
    logsLoadedOnce.value = true;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    logsLoading.value = false;
  }
}

function handleRulesSearch(): void {
  ruleFilters.page = 1;
  void loadRules();
}

function handleRulesReset(): void {
  ruleFilters.keyword = '';
  ruleFilters.ad_account_id = undefined;
  ruleFilters.metric_type = undefined;
  ruleFilters.severity = undefined;
  ruleFilters.delivery_mode = undefined;
  ruleFilters.is_enabled = undefined;
  ruleFilters.page = 1;
  void loadRules();
}

function handleRulesPageChange(page: number, pageSize: number): void {
  ruleFilters.page = page;
  ruleFilters.per_page = pageSize;
  void loadRules();
}

function handleLogsSearch(): void {
  logFilters.page = 1;
  void loadLogs();
}

function handleLogsReset(): void {
  logFilters.keyword = '';
  logFilters.metric_type = undefined;
  logFilters.severity = undefined;
  logFilters.delivery_status = undefined;
  logFilters.delivery_mode = undefined;
  logFilters.circuit_breaker_applied = undefined;
  logFilters.page = 1;
  void loadLogs();
}

function handleLogsPageChange(page: number, pageSize: number): void {
  logFilters.page = page;
  logFilters.per_page = pageSize;
  void loadLogs();
}

function handleTableChangeNoop(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function openCreateRuleDrawer(): void {
  editingRule.value = null;
  ruleFormDrawerOpen.value = true;
}

function openEditRuleDrawer(rule: AlertRuleItem): void {
  editingRule.value = rule;
  ruleFormDrawerOpen.value = true;
}

function openTestDingTalkDrawer(rule?: AlertRuleItem): void {
  testResult.value = null;
  testForm.alert_rule_id = rule?.id;
  testForm.delivery_mode = rule?.delivery_mode || 'mock';
  testForm.webhook_url = '';
  testForm.webhook_secret = '';
  testForm.title = rule ? `[Test] ${rule.name}` : 'AdOps DingTalk Connectivity Check';
  testForm.message = rule
    ? `Connectivity test for alert rule #${rule.id} (${rule.metric_type})`
    : 'Testing DingTalk Robot Webhook delivery from AdOps Automation Workbench.';
  testDrawerOpen.value = true;
}

function openEvaluateDrawer(): void {
  evaluateResult.value = null;
  evaluateForm.alert_rule_id = undefined;
  evaluateForm.ad_account_id = undefined;
  evaluateForm.metric_type = undefined;
  evaluateForm.dry_run = true;
  evaluateForm.force = false;
  evaluateForm.sim_burn_rate = null;
  evaluateForm.sim_cpc_spike = null;
  evaluateForm.sim_cvr_drop = null;
  evaluateForm.sim_api_failure = null;
  evaluateDrawerOpen.value = true;
}

async function openReceiptDrawer(log: AlertLogItem): Promise<void> {
  detailLog.value = log;
  receiptDrawerOpen.value = true;
  if (!log.id) {
    return;
  }
  receiptLoading.value = true;
  try {
    const fresh = await fetchAlertLog(log.id);
    if (detailLog.value?.id === log.id) {
      detailLog.value = fresh;
    }
  } catch {
    // Keep table snapshot if detail fetch fails
  } finally {
    receiptLoading.value = false;
  }
}

async function handleToggleEnabled(rule: AlertRuleItem, checked: boolean): Promise<void> {
  if (!canManage.value || togglingRuleId.value !== null) {
    return;
  }
  togglingRuleId.value = rule.id;
  const previous = rule.is_enabled;
  rule.is_enabled = checked;
  try {
    const updated = await updateAlertRule(rule.id, { is_enabled: checked });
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

async function handleDeleteRule(rule: AlertRuleItem): Promise<void> {
  if (!canManage.value || deletingRuleId.value !== null) {
    return;
  }
  deletingRuleId.value = rule.id;
  try {
    await deleteAlertRule(rule.id);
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

async function handleSendTestDingTalk(): Promise<void> {
  if (testingDingTalk.value) {
    return;
  }
  const payload: TestDingTalkPayload = {
    alert_rule_id: testForm.alert_rule_id ?? null,
    delivery_mode: testForm.delivery_mode,
    title: testForm.title.trim() || null,
    message: testForm.message.trim() || null,
  };
  if (testForm.webhook_url.trim() !== '') {
    payload.webhook_url = testForm.webhook_url.trim();
  }
  if (testForm.webhook_secret.trim() !== '') {
    payload.webhook_secret = testForm.webhook_secret.trim();
  }

  testingDingTalk.value = true;
  try {
    const res = await testDingTalkWebhook(payload);
    testResult.value = res;
    if (res.success) {
      message.success(t('alerts.testModal.success'));
    } else {
      message.error(res.error_message || t('alerts.testModal.failed'));
    }
    if (canViewLogs.value && logsLoadedOnce.value) {
      void loadLogs();
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('alerts.testModal.failed'));
  } finally {
    testingDingTalk.value = false;
  }
}

async function handleRunEvaluate(): Promise<void> {
  if (evaluatingAlerts.value) {
    return;
  }
  const sim: Record<string, number> = {};
  if (evaluateForm.sim_burn_rate !== null && Number.isFinite(evaluateForm.sim_burn_rate)) {
    sim.burn_rate = evaluateForm.sim_burn_rate;
  }
  if (evaluateForm.sim_cpc_spike !== null && Number.isFinite(evaluateForm.sim_cpc_spike)) {
    sim.cpc_spike = evaluateForm.sim_cpc_spike;
  }
  if (evaluateForm.sim_cvr_drop !== null && Number.isFinite(evaluateForm.sim_cvr_drop)) {
    sim.cvr_drop = evaluateForm.sim_cvr_drop;
  }
  if (evaluateForm.sim_api_failure !== null && Number.isFinite(evaluateForm.sim_api_failure)) {
    sim.api_failure = evaluateForm.sim_api_failure;
  }

  const payload: EvaluateAlertsPayload = {
    alert_rule_id: evaluateForm.alert_rule_id,
    ad_account_id: evaluateForm.ad_account_id,
    metric_type: evaluateForm.metric_type,
    dry_run: evaluateForm.dry_run,
    force: evaluateForm.force,
    ...(Object.keys(sim).length > 0 ? { simulated_metrics: sim } : {}),
  };

  evaluatingAlerts.value = true;
  try {
    const res = await evaluateAlertRules(payload);
    evaluateResult.value = res;
    notification.success({
      message: t('alerts.evaluate.summary'),
      description: t('alerts.evaluate.success', {
        evaluated: res.evaluated_rules,
        triggered: res.triggered_count,
      }),
    });
    void loadRules();
    if (canViewLogs.value && logsLoadedOnce.value) {
      void loadLogs();
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    evaluatingAlerts.value = false;
  }
}

function handleRuleSaved(): void {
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
  if (tab === 'logs' && canViewLogs.value && !logsLoadedOnce.value && !requiresTenantSelection.value) {
    void loadLogs();
  }
});

onMounted(async () => {
  await loadAdAccounts();
  await loadRules();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('alerts.title') }}</h1>
        <p class="page-header-subtitle">{{ t('alerts.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'alerts.rules.manage'"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openTestDingTalkDrawer()"
        >
          <template #icon><SendOutlined /></template>
          {{ t('alerts.actions.testDingTalk') }}
        </a-button>

        <a-button
          v-permission="'alerts.rules.manage'"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openEvaluateDrawer"
        >
          <template #icon><PlayCircleOutlined /></template>
          {{ t('alerts.actions.evaluateNow') }}
        </a-button>

        <a-button
          v-permission="'alerts.rules.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateRuleDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('alerts.rules.create') }}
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
          <a-tab-pane key="rules" :tab="t('alerts.tabs.rules')">
            <ProTable
              table-key="automation-alert-rules"
              :columns="ruleColumns"
              :data-source="rules"
              :loading="rulesLoading"
              :pagination="rulesPagination"
              :exportable="false"
              :selectable="false"
              :scroll-x="1960"
              @refresh="loadRules"
              @page-change="handleRulesPageChange"
              @change="handleTableChangeNoop"
            >
              <template #emptyText>
                <a-empty :description="t('alerts.rules.empty')" />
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
                  v-model:value="ruleFilters.ad_account_id"
                  :options="accountOptions"
                  :placeholder="t('alerts.rules.adAccount')"
                  allow-clear
                  show-search
                  option-filter-prop="label"
                  size="small"
                  class="filter-select-lg"
                  @change="handleRulesSearch"
                />

                <a-select
                  v-model:value="ruleFilters.metric_type"
                  :options="metricTypeOptions"
                  :placeholder="t('alerts.rules.metricType')"
                  allow-clear
                  size="small"
                  class="filter-select"
                  @change="handleRulesSearch"
                />

                <a-select
                  v-model:value="ruleFilters.severity"
                  :options="severityOptions"
                  :placeholder="t('alerts.rules.severity')"
                  allow-clear
                  size="small"
                  class="filter-select-sm"
                  @change="handleRulesSearch"
                />

                <a-select
                  v-model:value="ruleFilters.delivery_mode"
                  :options="deliveryModeOptions"
                  :placeholder="t('alerts.rules.deliveryMode')"
                  allow-clear
                  size="small"
                  class="filter-select"
                  @change="handleRulesSearch"
                />

                <a-select
                  v-model:value="ruleFilters.is_enabled"
                  :options="enabledOptions"
                  :placeholder="t('alerts.rules.isEnabled')"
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
                  <span class="rule-name-text">{{ asRule(record).name }}</span>
                </template>

                <template v-else-if="column.key === 'ad_account_name'">
                  <span>
                    {{ asRule(record).ad_account_name || t('alerts.rules.allAccounts') }}
                  </span>
                </template>

                <template v-else-if="column.key === 'metric_type'">
                  <a-tag>{{ resolveMetricLabel(asRule(record).metric_type) }}</a-tag>
                </template>

                <template v-else-if="column.key === 'severity'">
                  <a-tag :color="resolveSeverityColor(asRule(record).severity)">
                    {{ resolveSeverityLabel(asRule(record).severity) }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'threshold_value'">
                  <span class="tabular-nums threshold-val">
                    {{ formatDecimal(asRule(record).threshold_value, 2, true) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'comparison_window_hours'">
                  <span class="tabular-nums">
                    {{ asRule(record).comparison_window_hours }}{{ t('alerts.rules.hoursUnit') }}
                  </span>
                </template>

                <template v-else-if="column.key === 'auto_circuit_break'">
                  <a-tag :color="asRule(record).auto_circuit_break ? 'error' : 'default'">
                    {{ asRule(record).auto_circuit_break ? t('common.yes') : t('common.no') }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'delivery_mode'">
                  <a-tag :color="asRule(record).delivery_mode === 'real' ? 'green' : 'default'">
                    {{ resolveDeliveryModeLabel(asRule(record).delivery_mode) }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'masked_webhook_url'">
                  <div class="webhook-cell">
                    <span
                      v-if="asRule(record).masked_webhook_url || asRule(record).webhook_url_masked"
                      class="mono-text webhook-masked-text"
                      :title="
                        asRule(record).masked_webhook_url ||
                        asRule(record).webhook_url_masked ||
                        undefined
                      "
                    >
                      {{ asRule(record).masked_webhook_url || asRule(record).webhook_url_masked }}
                    </span>
                    <span v-else class="muted-text">
                      {{ t('alerts.rules.webhookNotConfiguredTag') }}
                    </span>
                    <a-tag
                      v-if="asRule(record).has_webhook_secret"
                      color="green"
                      class="mini-tag"
                    >
                      <template #icon><KeyOutlined /></template>
                      Secret
                    </a-tag>
                  </div>
                </template>

                <template v-else-if="column.key === 'cooldown_minutes'">
                  <span class="tabular-nums">
                    {{ asRule(record).cooldown_minutes }}m
                  </span>
                </template>

                <template v-else-if="column.key === 'is_enabled'">
                  <a-switch
                    :checked="asRule(record).is_enabled"
                    size="small"
                    :disabled="!canManage"
                    :loading="togglingRuleId === asRule(record).id"
                    @change="
                      (checked: unknown) => handleToggleEnabled(asRule(record), Boolean(checked))
                    "
                  />
                </template>

                <template v-else-if="column.key === 'last_triggered_at'">
                  <span class="tabular-nums">
                    {{ formatDateTime(asRule(record).last_triggered_at, appStore.timezone) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'actions'">
                  <div class="row-actions">
                    <a-tooltip :title="t('alerts.actions.testDingTalk')">
                      <a-button
                        v-permission="'alerts.rules.manage'"
                        type="link"
                        size="small"
                        @click="openTestDingTalkDrawer(asRule(record))"
                      >
                        <template #icon><BellOutlined /></template>
                        {{ t('alerts.actions.testDingTalk') }}
                      </a-button>
                    </a-tooltip>

                    <a-tooltip :title="t('common.edit')">
                      <a-button
                        v-permission="'alerts.rules.manage'"
                        type="link"
                        size="small"
                        @click="openEditRuleDrawer(asRule(record))"
                      >
                        <template #icon><EditOutlined /></template>
                      </a-button>
                    </a-tooltip>

                    <span v-permission="'alerts.rules.manage'">
                      <a-popconfirm
                        :title="t('common.confirmDelete', { name: asRule(record).name })"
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

          <a-tab-pane v-if="canViewLogs" key="logs" :tab="t('alerts.tabs.logs')">
            <ProTable
              table-key="automation-alert-logs"
              :columns="logColumns"
              :data-source="logs"
              :loading="logsLoading"
              :pagination="logsPagination"
              :exportable="false"
              :selectable="false"
              :scroll-x="1940"
              @refresh="loadLogs"
              @page-change="handleLogsPageChange"
              @change="handleTableChangeNoop"
            >
              <template #emptyText>
                <a-empty :description="t('alerts.logs.empty')" />
              </template>

              <template #filters>
                <a-input
                  v-model:value="logFilters.keyword"
                  :placeholder="t('phase2.filters.keyword')"
                  allow-clear
                  size="small"
                  class="filter-input"
                  @press-enter="handleLogsSearch"
                />

                <a-select
                  v-model:value="logFilters.metric_type"
                  :options="metricTypeOptions"
                  :placeholder="t('alerts.logs.metricType')"
                  allow-clear
                  size="small"
                  class="filter-select"
                  @change="handleLogsSearch"
                />

                <a-select
                  v-model:value="logFilters.severity"
                  :options="severityOptions"
                  :placeholder="t('alerts.logs.severity')"
                  allow-clear
                  size="small"
                  class="filter-select-sm"
                  @change="handleLogsSearch"
                />

                <a-select
                  v-model:value="logFilters.delivery_status"
                  :options="deliveryStatusOptions"
                  :placeholder="t('alerts.logs.deliveryStatus')"
                  allow-clear
                  size="small"
                  class="filter-select"
                  @change="handleLogsSearch"
                />

                <a-select
                  v-model:value="logFilters.delivery_mode"
                  :options="deliveryModeOptions"
                  :placeholder="t('alerts.logs.deliveryMode')"
                  allow-clear
                  size="small"
                  class="filter-select"
                  @change="handleLogsSearch"
                />

                <a-select
                  v-model:value="logFilters.circuit_breaker_applied"
                  :options="yesNoOptions"
                  :placeholder="t('alerts.logs.circuitBreakerApplied')"
                  allow-clear
                  size="small"
                  class="filter-select-sm"
                  @change="handleLogsSearch"
                />

                <a-button type="primary" size="small" @click="handleLogsSearch">
                  <template #icon><SearchOutlined /></template>
                  {{ t('common.search') }}
                </a-button>
                <a-button size="small" @click="handleLogsReset">
                  {{ t('common.reset') }}
                </a-button>
              </template>

              <template #bodyCell="{ column, record }">
                <template v-if="column.key === 'triggered_at'">
                  <span class="tabular-nums">
                    {{ formatDateTime(asLog(record).triggered_at, appStore.timezone) }}
                  </span>
                </template>

                <template v-else-if="column.key === 'alert_rule_name'">
                  <span class="rule-name-text">
                    {{
                      asLog(record).alert_rule_name ||
                      (asLog(record).alert_rule_id ? `#${asLog(record).alert_rule_id}` : '--')
                    }}
                  </span>
                </template>

                <template v-else-if="column.key === 'target'">
                  <div class="target-cell">
                    <span>
                      {{
                        asLog(record).ad_account_name ||
                        (asLog(record).ad_account_id
                          ? `#${asLog(record).ad_account_id}`
                          : t('alerts.rules.allAccounts'))
                      }}
                    </span>
                    <span v-if="asLog(record).campaign_name" class="target-sub">
                      {{ asLog(record).campaign_name }}
                    </span>
                  </div>
                </template>

                <template v-else-if="column.key === 'metric_type'">
                  <a-tag>{{ resolveMetricLabel(asLog(record).metric_type) }}</a-tag>
                </template>

                <template v-else-if="column.key === 'severity'">
                  <a-tag :color="resolveSeverityColor(asLog(record).severity)">
                    {{ resolveSeverityLabel(asLog(record).severity) }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'title'">
                  <div class="target-cell">
                    <span class="rule-name-text">{{ asLog(record).title }}</span>
                    <span class="log-message-sub" :title="asLog(record).message">
                      {{ asLog(record).message }}
                    </span>
                  </div>
                </template>

                <template v-else-if="column.key === 'circuit_breaker_applied'">
                  <a-tag v-if="asLog(record).circuit_breaker_applied" color="error">
                    {{ t('alerts.logs.circuitBreakerTag') }}
                  </a-tag>
                  <span v-else class="muted-text">--</span>
                </template>

                <template v-else-if="column.key === 'delivery_mode'">
                  <a-tag :color="asLog(record).delivery_mode === 'real' ? 'green' : 'default'">
                    {{ resolveDeliveryModeLabel(asLog(record).delivery_mode) }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'delivery_status'">
                  <a-tag :color="resolveDeliveryStatusColor(asLog(record).delivery_status)">
                    {{ resolveDeliveryStatusLabel(asLog(record).delivery_status) }}
                  </a-tag>
                </template>

                <template v-else-if="column.key === 'http_status'">
                  <span class="mono-text tabular-nums">
                    {{ asLog(record).http_status ?? '--' }}
                  </span>
                </template>

                <template v-else-if="column.key === 'webhook_target_masked'">
                  <span class="mono-text webhook-masked-text">
                    {{ asLog(record).webhook_target_masked || '--' }}
                  </span>
                </template>

                <template v-else-if="column.key === 'actions'">
                  <a-button
                    v-permission="'alerts.logs.view'"
                    type="link"
                    size="small"
                    @click="openReceiptDrawer(asLog(record))"
                  >
                    <template #icon><EyeOutlined /></template>
                    {{ t('alerts.logs.inspectReceipt') }}
                  </a-button>
                </template>
              </template>
            </ProTable>
          </a-tab-pane>
        </a-tabs>
      </div>
    </template>

    <!-- Alert Rule Form Drawer -->
    <AlertRuleFormDrawer
      v-model:open="ruleFormDrawerOpen"
      :rule="editingRule"
      @saved="handleRuleSaved"
    />

    <!-- Test DingTalk Drawer -->
    <a-drawer
      v-model:open="testDrawerOpen"
      :title="t('alerts.testModal.title')"
      :width="580"
      :destroy-on-close="true"
    >
      <div class="drawer-stack">
        <p class="drawer-subtitle">{{ t('alerts.testModal.subtitle') }}</p>

        <a-form layout="vertical">
          <a-form-item :label="t('alerts.testModal.ruleSelect')">
            <a-select
              v-model:value="testForm.alert_rule_id"
              :options="ruleSelectOptions"
              :placeholder="t('alerts.testModal.customWebhookOption')"
              allow-clear
              show-search
              option-filter-prop="label"
            />
          </a-form-item>

          <a-form-item :label="t('alerts.testModal.deliveryMode')">
            <a-select v-model:value="testForm.delivery_mode" :options="deliveryModeOptions" />
          </a-form-item>

          <a-form-item :label="t('alerts.testModal.webhookUrl')">
            <a-input
              v-model:value="testForm.webhook_url"
              :placeholder="t('alerts.rules.webhookUrlPlaceholder')"
              autocomplete="off"
              class="mono-text"
            />
          </a-form-item>

          <a-form-item :label="t('alerts.testModal.webhookSecret')">
            <a-input-password
              v-model:value="testForm.webhook_secret"
              :placeholder="t('alerts.rules.webhookSecretPlaceholder')"
              autocomplete="new-password"
              class="mono-text"
            />
          </a-form-item>

          <a-form-item :label="t('alerts.testModal.messageTitle')">
            <a-input
              v-model:value="testForm.title"
              :placeholder="t('alerts.testModal.messageTitlePlaceholder')"
            />
          </a-form-item>

          <a-form-item :label="t('alerts.testModal.messageBody')">
            <a-textarea
              v-model:value="testForm.message"
              :rows="3"
              :placeholder="t('alerts.testModal.messageBodyPlaceholder')"
            />
          </a-form-item>
        </a-form>

        <div class="drawer-action-row">
          <a-button
            v-permission="'alerts.rules.manage'"
            type="primary"
            :loading="testingDingTalk"
            @click="handleSendTestDingTalk"
          >
            <template #icon><SendOutlined /></template>
            {{
              testingDingTalk ? t('alerts.testModal.sending') : t('alerts.testModal.sendTest')
            }}
          </a-button>
        </div>

        <div v-if="testResult" class="receipt-card">
          <a-alert
            :type="testResult.success ? 'success' : 'error'"
            show-icon
            :message="
              testResult.success ? t('alerts.testModal.success') : t('alerts.testModal.failed')
            "
            :description="testResult.error_message || undefined"
          />

          <a-descriptions bordered size="small" :column="2">
            <a-descriptions-item :label="t('alerts.logs.deliveryMode')">
              <a-tag>{{ resolveDeliveryModeLabel(testResult.delivery_mode) }}</a-tag>
            </a-descriptions-item>
            <a-descriptions-item :label="t('alerts.logs.deliveryStatus')">
              <a-tag :color="resolveDeliveryStatusColor(testResult.delivery_status)">
                {{ resolveDeliveryStatusLabel(testResult.delivery_status) }}
              </a-tag>
            </a-descriptions-item>
            <a-descriptions-item :label="t('alerts.logs.httpStatus')">
              <span class="mono-text tabular-nums">{{ testResult.http_status ?? '--' }}</span>
            </a-descriptions-item>
            <a-descriptions-item :label="t('alerts.logs.sentAt')">
              <span class="tabular-nums">
                {{ formatDateTime(testResult.sent_at, appStore.timezone) }}
              </span>
            </a-descriptions-item>
            <a-descriptions-item :label="t('alerts.logs.webhookTarget')" :span="2">
              <span class="mono-text">{{ testResult.webhook_target_masked || '--' }}</span>
            </a-descriptions-item>
          </a-descriptions>

          <div class="json-block">
            <div class="json-block-title">{{ t('alerts.logs.responseReceipt') }}</div>
            <pre class="json-pre mono-text">{{ formatJson(testResult.response_receipt) }}</pre>
          </div>
        </div>
      </div>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="testDrawerOpen = false">{{ t('common.close') }}</a-button>
        </div>
      </template>
    </a-drawer>

    <!-- Evaluate Alerts Drawer -->
    <a-drawer
      v-model:open="evaluateDrawerOpen"
      :title="t('alerts.evaluate.title')"
      :width="640"
      :destroy-on-close="true"
    >
      <div class="drawer-stack">
        <p class="drawer-subtitle">{{ t('alerts.evaluate.subtitle') }}</p>

        <a-form layout="vertical">
          <div class="form-grid-2">
            <a-form-item :label="t('alerts.testModal.ruleSelect')">
              <a-select
                v-model:value="evaluateForm.alert_rule_id"
                :options="ruleSelectOptions"
                :placeholder="t('common.all')"
                allow-clear
                show-search
                option-filter-prop="label"
              />
            </a-form-item>

            <a-form-item :label="t('alerts.rules.adAccount')">
              <a-select
                v-model:value="evaluateForm.ad_account_id"
                :options="accountOptions"
                :placeholder="t('alerts.rules.allAccounts')"
                allow-clear
                show-search
                option-filter-prop="label"
              />
            </a-form-item>
          </div>

          <a-form-item :label="t('alerts.rules.metricType')">
            <a-select
              v-model:value="evaluateForm.metric_type"
              :options="metricTypeOptions"
              :placeholder="t('common.all')"
              allow-clear
            />
          </a-form-item>

          <div class="sim-metrics-card">
            <div class="sim-metrics-title">
              {{
                isZh
                  ? '可选：注入模拟指标阈值进行触发验证 (Simulated Metrics)'
                  : 'Optional: Inject Simulated Metrics for Threshold Verification'
              }}
            </div>
            <div class="form-grid-2">
              <div>
                <div class="mini-label">{{ t('alerts.metricTypes.burn_rate') }}</div>
                <a-input-number
                  v-model:value="evaluateForm.sim_burn_rate"
                  :min="0"
                  :step="5"
                  :precision="2"
                  size="small"
                  class="full-width-num tabular-nums"
                />
              </div>
              <div>
                <div class="mini-label">{{ t('alerts.metricTypes.cpc_spike') }}</div>
                <a-input-number
                  v-model:value="evaluateForm.sim_cpc_spike"
                  :min="0"
                  :step="5"
                  :precision="2"
                  size="small"
                  class="full-width-num tabular-nums"
                />
              </div>
              <div>
                <div class="mini-label">{{ t('alerts.metricTypes.cvr_drop') }}</div>
                <a-input-number
                  v-model:value="evaluateForm.sim_cvr_drop"
                  :min="0"
                  :step="5"
                  :precision="2"
                  size="small"
                  class="full-width-num tabular-nums"
                />
              </div>
              <div>
                <div class="mini-label">{{ t('alerts.metricTypes.api_failure') }}</div>
                <a-input-number
                  v-model:value="evaluateForm.sim_api_failure"
                  :min="0"
                  :step="1"
                  :precision="0"
                  size="small"
                  class="full-width-num tabular-nums"
                />
              </div>
            </div>
          </div>

          <div class="eval-checks">
            <a-checkbox v-model:checked="evaluateForm.dry_run">
              {{ t('alerts.evaluate.dryRun') }}
            </a-checkbox>
            <a-checkbox v-model:checked="evaluateForm.force">
              {{ t('alerts.evaluate.force') }}
            </a-checkbox>
          </div>
        </a-form>

        <div class="drawer-action-row">
          <a-button
            v-permission="'alerts.rules.manage'"
            type="primary"
            :loading="evaluatingAlerts"
            @click="handleRunEvaluate"
          >
            <template #icon><PlayCircleOutlined /></template>
            {{ t('alerts.evaluate.run') }}
          </a-button>
        </div>

        <div v-if="evaluateResult" class="receipt-card">
          <div class="eval-stats-grid">
            <div class="eval-stat-box">
              <span class="eval-stat-label">{{ isZh ? '扫描规则数' : 'Evaluated Rules' }}</span>
              <span class="eval-stat-val tabular-nums">{{ evaluateResult.evaluated_rules }}</span>
            </div>
            <div class="eval-stat-box is-warning">
              <span class="eval-stat-label">{{ isZh ? '触发告警数' : 'Triggered Alerts' }}</span>
              <span class="eval-stat-val tabular-nums">{{ evaluateResult.triggered_count }}</span>
            </div>
            <div class="eval-stat-box is-danger">
              <span class="eval-stat-label">{{ t('alerts.logs.circuitBreakerApplied') }}</span>
              <span class="eval-stat-val tabular-nums">
                {{ evaluateResult.circuit_breaker_count ?? 0 }}
              </span>
            </div>
            <div class="eval-stat-box">
              <span class="eval-stat-label">{{ isZh ? '冷却跳过' : 'Cooldown Skipped' }}</span>
              <span class="eval-stat-val tabular-nums">
                {{ evaluateResult.skipped_cooldown_count ?? 0 }}
              </span>
            </div>
          </div>

          <div v-if="evaluateResult.logs.length > 0" class="triggered-logs-list">
            <div
              v-for="(logItem, idx) in evaluateResult.logs"
              :key="logItem.id || idx"
              class="triggered-log-row"
            >
              <div class="triggered-log-main">
                <div class="triggered-log-top">
                  <a-tag :color="resolveSeverityColor(logItem.severity)">
                    {{ resolveSeverityLabel(logItem.severity) }}
                  </a-tag>
                  <span class="rule-name-text">{{ logItem.title }}</span>
                  <a-tag v-if="logItem.circuit_breaker_applied" color="error">
                    {{ t('alerts.logs.circuitBreakerTag') }}
                  </a-tag>
                </div>
                <span class="triggered-log-msg">{{ logItem.message }}</span>
              </div>

              <a-button type="link" size="small" @click="openReceiptDrawer(logItem)">
                {{ t('alerts.logs.inspectReceipt') }}
              </a-button>
            </div>
          </div>
          <a-empty v-else :description="t('alerts.logs.empty')" />
        </div>
      </div>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="evaluateDrawerOpen = false">{{ t('common.close') }}</a-button>
        </div>
      </template>
    </a-drawer>

    <!-- Alert Log Receipt Drawer -->
    <a-drawer
      v-model:open="receiptDrawerOpen"
      :title="
        detailLog
          ? `${t('alerts.logs.receiptTitle')} #${detailLog.id}`
          : t('alerts.logs.receiptTitle')
      "
      :width="640"
      :destroy-on-close="true"
    >
      <a-spin :spinning="receiptLoading">
        <div v-if="detailLog" class="drawer-stack">
          <a-alert
            v-if="detailLog.error_message"
            type="error"
            show-icon
            :message="t('alerts.logs.errorMessage')"
            :description="detailLog.error_message"
          />

          <a-descriptions bordered size="small" :column="2">
            <a-descriptions-item :label="t('alerts.logs.ruleName')">
              {{
                detailLog.alert_rule_name ||
                (detailLog.alert_rule_id ? `#${detailLog.alert_rule_id}` : '--')
              }}
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.metricType')">
              <a-tag>{{ resolveMetricLabel(detailLog.metric_type) }}</a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.severity')">
              <a-tag :color="resolveSeverityColor(detailLog.severity)">
                {{ resolveSeverityLabel(detailLog.severity) }}
              </a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.circuitBreakerApplied')">
              <a-tag :color="detailLog.circuit_breaker_applied ? 'error' : 'default'">
                {{ detailLog.circuit_breaker_applied ? t('common.yes') : t('common.no') }}
              </a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.adAccount')">
              {{ detailLog.ad_account_name || t('alerts.rules.allAccounts') }}
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.campaign')">
              {{ detailLog.campaign_name || '--' }}
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.deliveryMode')">
              <a-tag>{{ resolveDeliveryModeLabel(detailLog.delivery_mode) }}</a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.deliveryStatus')">
              <a-tag :color="resolveDeliveryStatusColor(detailLog.delivery_status)">
                {{ resolveDeliveryStatusLabel(detailLog.delivery_status) }}
              </a-tag>
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.httpStatus')">
              <span class="mono-text tabular-nums">{{ detailLog.http_status ?? '--' }}</span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.triggeredAt')">
              <span class="tabular-nums">
                {{ formatDateTime(detailLog.triggered_at, appStore.timezone) }}
              </span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.sentAt')">
              <span class="tabular-nums">
                {{ formatDateTime(detailLog.sent_at, appStore.timezone) }}
              </span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.webhookTarget')">
              <span class="mono-text">{{ detailLog.webhook_target_masked || '--' }}</span>
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.alertTitle')" :span="2">
              {{ detailLog.title }}
            </a-descriptions-item>

            <a-descriptions-item :label="t('alerts.logs.message')" :span="2">
              {{ detailLog.message }}
            </a-descriptions-item>
          </a-descriptions>

          <div class="json-block">
            <div class="json-block-title">{{ t('alerts.logs.metricSnapshot') }}</div>
            <div
              v-if="snapshotEntries(detailLog.metric_snapshot).length > 0"
              class="kv-list"
            >
              <div
                v-for="entry in snapshotEntries(detailLog.metric_snapshot)"
                :key="entry.key"
                class="kv-row"
              >
                <span class="kv-key mono-text">{{ entry.key }}</span>
                <span class="kv-val mono-text tabular-nums">{{ entry.value }}</span>
              </div>
            </div>
            <pre v-else class="json-pre mono-text">{{ t('common.none') }}</pre>
          </div>

          <div class="json-block">
            <div class="json-block-title">{{ t('alerts.logs.responseReceipt') }}</div>
            <div
              v-if="snapshotEntries(detailLog.response_receipt).length > 0"
              class="kv-list"
            >
              <div
                v-for="entry in snapshotEntries(detailLog.response_receipt)"
                :key="entry.key"
                class="kv-row"
              >
                <span class="kv-key mono-text">{{ entry.key }}</span>
                <span class="kv-val mono-text tabular-nums">{{ entry.value }}</span>
              </div>
            </div>
            <pre class="json-pre mono-text">{{ formatJson(detailLog.response_receipt) }}</pre>
          </div>
        </div>
      </a-spin>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="receiptDrawerOpen = false">{{ t('common.close') }}</a-button>
        </div>
      </template>
    </a-drawer>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  flex-wrap: wrap;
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
  width: 185px;
}

.filter-select-lg {
  width: 215px;
}

.filter-select {
  width: 165px;
}

.filter-select-sm {
  width: 120px;
}

.rule-name-text {
  font-weight: 600;
  color: var(--text-primary);
}

.threshold-val {
  font-weight: 600;
  color: var(--text-primary);
}

.webhook-cell {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.webhook-masked-text {
  font-size: 11px;
  color: var(--text-secondary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 165px;
}

.mini-tag {
  margin: 0;
  font-size: 10px;
}

.target-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.target-sub,
.log-message-sub {
  font-size: 11px;
  color: var(--text-muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 215px;
}

.muted-text {
  color: var(--text-muted);
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}

.drawer-stack {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.drawer-subtitle {
  margin: 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.full-width-num {
  width: 100%;
}

.full-width-num :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.sim-metrics-card {
  padding: 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-bottom: 12px;
}

.sim-metrics-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.mini-label {
  font-size: 11px;
  color: var(--text-secondary);
  margin-bottom: 4px;
}

.eval-checks {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
}

.drawer-action-row {
  display: flex;
  justify-content: flex-end;
}

.receipt-card {
  padding: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.eval-stats-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 8px;
}

.eval-stat-box {
  padding: 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
}

.eval-stat-box.is-warning {
  border-color: var(--status-warning);
  background-color: var(--status-warning-soft);
}

.eval-stat-box.is-danger {
  border-color: var(--status-danger);
  background-color: var(--status-danger-soft);
}

.eval-stat-label {
  width: 100%;
  font-size: 11px;
  color: var(--text-secondary);
}

.eval-stat-val {
  font-size: 16px;
  font-weight: 700;
  color: var(--text-primary);
}

.triggered-logs-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.triggered-log-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
}

.triggered-log-main {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.triggered-log-top {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.triggered-log-msg {
  font-size: 11px;
  color: var(--text-secondary);
}

.json-block {
  padding: 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.json-block-title {
  font-size: 12px;
  font-weight: 700;
  color: var(--text-primary);
}

.kv-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.kv-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 4px 8px;
  border-radius: 4px;
  background-color: var(--bg-surface);
  border: 1px solid var(--border-subtle);
  font-size: 12px;
}

.kv-key {
  color: var(--text-secondary);
}

.kv-val {
  color: var(--text-primary);
  font-weight: 600;
  text-align: right;
}

.json-pre {
  margin: 0;
  font-size: 11px;
  line-height: 1.45;
  color: var(--text-secondary);
  white-space: pre-wrap;
  word-break: break-word;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
}

@media (max-width: 640px) {
  .form-grid-2,
  .eval-stats-grid {
    grid-template-columns: 1fr;
  }
}
</style>
