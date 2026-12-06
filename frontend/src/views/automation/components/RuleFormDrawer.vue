<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import { DeleteOutlined, PlusOutlined } from '@ant-design/icons-vue';
import { fetchCampaigns } from '@/api/ads';
import { createAutomationRule, updateAutomationRule } from '@/api/automation';
import { extractApiError } from '@/api/http';
import { fetchAdAccounts, fetchStores } from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem, StoreItem } from '@/types/phase1';
import type { AdCampaignItem, AttributionWindow } from '@/types/phase2';
import {
  AUTOMATION_ACTION_TYPES,
  AUTOMATION_CONDITION_METRICS,
  AUTOMATION_ENTITY_TYPES,
  AUTOMATION_EXECUTION_MODES,
  type AutomationActionItem,
  type AutomationConditionItem,
  type AutomationRuleItem,
  type AutomationRulePayload,
  type AutomationScopeFilter,
} from '@/types/phase4';

interface EditableConditionRow {
  uid: number;
  metric: string;
  operator: string;
  value: number | null;
}

interface EditableActionRow {
  uid: number;
  type: string;
  value: number | null;
  min_value: number | null;
  max_value: number | null;
  match_type: string;
  level: string;
}

const CANONICAL_OPERATORS = ['gt', 'gte', 'lt', 'lte', 'eq', 'neq'] as const;

const OPERATOR_ALIAS_MAP: Record<string, string> = {
  '>': 'gt',
  '>=': 'gte',
  '<': 'lt',
  '<=': 'lte',
  '==': 'eq',
  '=': 'eq',
  '!=': 'neq',
};

const CRON_PRESETS = [
  { cron: '0 * * * *', key: 'hourly' },
  { cron: '0 */2 * * *', key: 'every2h' },
  { cron: '0 */4 * * *', key: 'every4h' },
  { cron: '0 8 * * *', key: 'dailyMorning' },
  { cron: '0 0 * * *', key: 'dailyMidnight' },
] as const;

const SCOPE_STATUSES = ['enabled', 'paused', 'scheduled', 'ended', 'proposal'] as const;

const props = withDefaults(
  defineProps<{
    open: boolean;
    rule?: AutomationRuleItem | null;
  }>(),
  {
    rule: null,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  saved: [rule: AutomationRuleItem];
}>();

const { t, te } = useI18n();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const isEditMode = computed(() => props.rule !== null);

const saving = ref(false);
const loadingRefs = ref(false);
const formRef = ref<FormInstance>();
let nextRowUid = 1;

const adAccounts = ref<AdAccountItem[]>([]);
const campaigns = ref<AdCampaignItem[]>([]);
const stores = ref<StoreItem[]>([]);
const refsLoadedVersion = ref<number>(-1);

const formState = reactive<{
  name: string;
  description: string;
  entity_type: string;
  execution_mode: string;
  schedule_cron: string;
  cooldown_hours: number;
  is_enabled: boolean;
  scope_ad_account_ids: number[];
  scope_campaign_ids: number[];
  scope_store_ids: number[];
  scope_statuses: string[];
  logic: 'and' | 'or';
  lookback_days: number;
  attribution_window: AttributionWindow;
  conditions: EditableConditionRow[];
  actions: EditableActionRow[];
}>({
  name: '',
  description: '',
  entity_type: 'keyword',
  execution_mode: 'dry_run',
  schedule_cron: '0 * * * *',
  cooldown_hours: 24,
  is_enabled: true,
  scope_ad_account_ids: [],
  scope_campaign_ids: [],
  scope_store_ids: [],
  scope_statuses: [],
  logic: 'and',
  lookback_days: 7,
  attribution_window: '14d',
  conditions: [],
  actions: [],
});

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

const metricOptions = computed(() =>
  AUTOMATION_CONDITION_METRICS.map((value) => ({
    value,
    label: t(`automation.metrics.${value}`),
  })),
);

const operatorOptions = computed(() =>
  CANONICAL_OPERATORS.map((value) => ({
    value,
    label: t(`automation.operators.${value}`),
  })),
);

const actionTypeOptions = computed(() =>
  AUTOMATION_ACTION_TYPES.map((value) => ({
    value,
    label: t(`automation.actions.types.${value}`),
  })),
);

const attributionWindowOptions = computed(() => [
  { value: '3d', label: t('ads.common.window3d') },
  { value: '14d', label: t('ads.common.window14d') },
  { value: '30d', label: t('ads.common.window30d') },
]);

const negativeMatchTypeOptions = computed(() => [
  { value: 'negative_exact', label: t('ads.negativeKeywords.matchTypes.negative_exact') },
  { value: 'negative_phrase', label: t('ads.negativeKeywords.matchTypes.negative_phrase') },
]);

const negativeLevelOptions = computed(() => [
  { value: 'campaign', label: t('automation.actions.levels.campaign') },
  { value: 'ad_group', label: t('automation.actions.levels.ad_group') },
]);

const scopeStatusOptions = computed(() =>
  SCOPE_STATUSES.map((value) => ({
    value,
    label: t(`ads.common.statuses.${value}`),
  })),
);

const adAccountOptions = computed(() => {
  const map = new Map<number, string>();
  for (const acc of adAccounts.value) {
    map.set(acc.id, `${acc.name} (${acc.external_id})`);
  }
  for (const id of formState.scope_ad_account_ids) {
    if (!map.has(id)) {
      map.set(id, `#${id}`);
    }
  }
  return Array.from(map.entries()).map(([value, label]) => ({ value, label }));
});

const campaignOptions = computed(() => {
  const accountSet = new Set(formState.scope_ad_account_ids);
  const map = new Map<number, string>();
  for (const cmp of campaigns.value) {
    if (accountSet.size === 0 || accountSet.has(cmp.ad_account_id)) {
      map.set(cmp.id, `${cmp.name} (${cmp.external_id})`);
    }
  }
  for (const id of formState.scope_campaign_ids) {
    if (!map.has(id)) {
      const found = campaigns.value.find((c) => c.id === id);
      map.set(id, found ? `${found.name} (${found.external_id})` : `#${id}`);
    }
  }
  return Array.from(map.entries()).map(([value, label]) => ({ value, label }));
});

const storeOptions = computed(() => {
  const map = new Map<number, string>();
  for (const store of stores.value) {
    map.set(store.id, `${store.name} (${store.code})`);
  }
  for (const id of formState.scope_store_ids) {
    if (!map.has(id)) {
      map.set(id, `#${id}`);
    }
  }
  return Array.from(map.entries()).map(([value, label]) => ({ value, label }));
});

const modeAlertType = computed<'info' | 'warning' | 'success'>(() => {
  if (formState.execution_mode === 'approval') {
    return 'warning';
  }
  if (formState.execution_mode === 'auto') {
    return 'info';
  }
  return 'success';
});

const modeDescriptionText = computed(() => {
  const key = `automation.modeDescriptions.${formState.execution_mode}`;
  return te(key) ? t(key) : '';
});

const formRules = computed<Record<string, Rule[]>>(() => ({
  name: [{ required: true, message: t('automation.rules.namePlaceholder'), trigger: 'blur' }],
  entity_type: [{ required: true, message: t('automation.rules.entityType'), trigger: 'change' }],
  execution_mode: [
    { required: true, message: t('automation.rules.executionMode'), trigger: 'change' },
  ],
  schedule_cron: [
    { required: true, message: t('automation.rules.scheduleCronPlaceholder'), trigger: 'blur' },
  ],
}));

function makeConditionRow(seed?: Partial<AutomationConditionItem>): EditableConditionRow {
  const rawOp = String(seed?.operator ?? 'gt');
  const normalizedOp = OPERATOR_ALIAS_MAP[rawOp] ?? rawOp;
  const numVal =
    seed?.value !== undefined && seed?.value !== null && seed?.value !== ''
      ? Number(seed.value)
      : 30;
  return {
    uid: nextRowUid++,
    metric: String(seed?.metric ?? 'acos'),
    operator: normalizedOp,
    value: Number.isFinite(numVal) ? numVal : 0,
  };
}

function makeActionRow(seed?: Partial<AutomationActionItem>): EditableActionRow {
  const parseOptionalNum = (val: string | number | null | undefined): number | null => {
    if (val === null || val === undefined || val === '') {
      return null;
    }
    const parsed = Number(val);
    return Number.isFinite(parsed) ? parsed : null;
  };
  const type = String(seed?.type ?? 'adjust_bid_pct');
  return {
    uid: nextRowUid++,
    type,
    value: parseOptionalNum(seed?.value) ?? (isNumericAction(type) ? -10 : null),
    min_value: parseOptionalNum(seed?.min_value),
    max_value: parseOptionalNum(seed?.max_value),
    match_type: String(seed?.match_type ?? 'negative_exact'),
    level: String(seed?.level ?? 'campaign'),
  };
}

function isNumericAction(type: string): boolean {
  return ['adjust_bid_pct', 'set_bid', 'adjust_budget_pct', 'set_budget'].includes(type);
}

function isNegativeKeywordAction(type: string): boolean {
  return type === 'add_negative_keyword';
}

function normalizeNumberArray(raw: unknown): number[] {
  if (!Array.isArray(raw)) {
    return [];
  }
  return raw.map((item) => Number(item)).filter((n) => Number.isInteger(n) && n > 0);
}

function normalizeStringArray(raw: unknown): string[] {
  if (!Array.isArray(raw)) {
    return [];
  }
  return raw.filter((item): item is string => typeof item === 'string' && item.trim() !== '');
}

function hydrateForm(rule: AutomationRuleItem | null): void {
  if (!rule) {
    formState.name = '';
    formState.description = '';
    formState.entity_type = 'keyword';
    formState.execution_mode = 'dry_run';
    formState.schedule_cron = '0 * * * *';
    formState.cooldown_hours = 24;
    formState.is_enabled = true;
    formState.scope_ad_account_ids = [];
    formState.scope_campaign_ids = [];
    formState.scope_store_ids = [];
    formState.scope_statuses = [];
    formState.logic = 'and';
    formState.lookback_days = 7;
    formState.attribution_window = '14d';
    formState.conditions = [makeConditionRow()];
    formState.actions = [makeActionRow()];
    return;
  }

  formState.name = rule.name;
  formState.description = rule.description ?? '';
  formState.entity_type = rule.entity_type || 'keyword';
  formState.execution_mode = rule.execution_mode || 'dry_run';
  formState.schedule_cron = rule.schedule_cron || '0 * * * *';
  formState.cooldown_hours = Number.isFinite(rule.cooldown_hours) ? rule.cooldown_hours : 24;
  formState.is_enabled = Boolean(rule.is_enabled);

  const scope = rule.scope_filter ?? {};
  formState.scope_ad_account_ids = normalizeNumberArray(scope.ad_account_ids);
  formState.scope_campaign_ids = normalizeNumberArray(scope.campaign_ids);
  formState.scope_store_ids = normalizeNumberArray(scope.store_ids);
  formState.scope_statuses = normalizeStringArray(scope.statuses);

  const condCfg = rule.conditions;
  const rawLogic = String(condCfg?.logic ?? condCfg?.match ?? 'and').toLowerCase();
  formState.logic = rawLogic === 'or' || rawLogic === 'any' ? 'or' : 'and';
  formState.lookback_days =
    typeof condCfg?.lookback_days === 'number' && condCfg.lookback_days > 0
      ? condCfg.lookback_days
      : 7;
  const rawAttr = condCfg?.attribution_window;
  formState.attribution_window =
    rawAttr === '3d' || rawAttr === '14d' || rawAttr === '30d' ? rawAttr : '14d';

  const condItems = Array.isArray(condCfg?.items)
    ? condCfg.items
    : Array.isArray(condCfg?.conditions)
      ? condCfg.conditions
      : [];
  formState.conditions =
    condItems.length > 0 ? condItems.map((c) => makeConditionRow(c)) : [makeConditionRow()];

  const actItems = Array.isArray(rule.actions) ? rule.actions : [];
  formState.actions =
    actItems.length > 0 ? actItems.map((a) => makeActionRow(a)) : [makeActionRow()];
}

async function loadReferenceData(): Promise<void> {
  if (refsLoadedVersion.value === authStore.contextVersion && adAccounts.value.length > 0) {
    return;
  }
  loadingRefs.value = true;
  try {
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
    if (authStore.hasPermission('settings.stores.view')) {
      tasks.push(
        fetchStores({ per_page: 200 })
          .then((res) => {
            stores.value = res.items;
          })
          .catch(() => undefined),
      );
    }
    await Promise.all(tasks);
    refsLoadedVersion.value = authStore.contextVersion;
  } finally {
    loadingRefs.value = false;
  }
}

watch(
  [() => props.open, () => props.rule],
  ([isOpen, rule]) => {
    if (!isOpen) {
      return;
    }
    hydrateForm(rule);
    formRef.value?.clearValidate();
    void loadReferenceData();
  },
  { immediate: true },
);

function addConditionRow(): void {
  formState.conditions.push(makeConditionRow({ metric: 'spend', operator: 'gte', value: 20 }));
}

function removeConditionRow(uid: number): void {
  if (formState.conditions.length <= 1) {
    message.warning(t('automation.conditions.minOneRequired'));
    return;
  }
  formState.conditions = formState.conditions.filter((row) => row.uid !== uid);
}

function addActionRow(): void {
  formState.actions.push(makeActionRow());
}

function removeActionRow(uid: number): void {
  if (formState.actions.length <= 1) {
    message.warning(t('automation.actions.minOneRequired'));
    return;
  }
  formState.actions = formState.actions.filter((row) => row.uid !== uid);
}

function handleActionTypeChange(row: EditableActionRow, nextType: unknown): void {
  const typeStr = String(nextType ?? 'pause');
  row.type = typeStr;
  if (isNumericAction(typeStr) && (row.value === null || row.value === undefined)) {
    row.value = typeStr.endsWith('_pct') ? -10 : 1;
  }
  if (isNegativeKeywordAction(typeStr)) {
    row.match_type = row.match_type || 'negative_exact';
    row.level = row.level || 'campaign';
  }
}

function buildScopeFilter(): AutomationScopeFilter | null {
  const existingExtra: Record<string, unknown> = {};
  if (props.rule?.scope_filter) {
    for (const [key, val] of Object.entries(props.rule.scope_filter)) {
      if (!['ad_account_ids', 'campaign_ids', 'store_ids', 'statuses'].includes(key)) {
        existingExtra[key] = val;
      }
    }
  }

  const next: AutomationScopeFilter = { ...existingExtra };
  if (formState.scope_ad_account_ids.length > 0) {
    next.ad_account_ids = [...formState.scope_ad_account_ids];
  }
  if (formState.scope_campaign_ids.length > 0) {
    next.campaign_ids = [...formState.scope_campaign_ids];
  }
  if (formState.scope_store_ids.length > 0) {
    next.store_ids = [...formState.scope_store_ids];
  }
  if (formState.scope_statuses.length > 0) {
    next.statuses = [...formState.scope_statuses];
  }
  return Object.keys(next).length > 0 ? next : null;
}

function validateDynamicBuilders(): boolean {
  if (formState.conditions.length === 0) {
    message.error(t('automation.conditions.minOneRequired'));
    return false;
  }
  for (const cond of formState.conditions) {
    if (!cond.metric || !cond.operator || cond.value === null || !Number.isFinite(cond.value)) {
      message.error(t('automation.conditions.valuePlaceholder'));
      return false;
    }
  }
  if (formState.actions.length === 0) {
    message.error(t('automation.actions.minOneRequired'));
    return false;
  }
  for (const act of formState.actions) {
    if (!act.type) {
      message.error(t('automation.actions.minOneRequired'));
      return false;
    }
    if (isNumericAction(act.type) && (act.value === null || !Number.isFinite(act.value))) {
      message.error(
        isZh.value ? '请为数值型执行动作填写有效参数值' : 'Please enter a valid numeric adjustment value',
      );
      return false;
    }
  }
  return true;
}

async function handleSubmit(): Promise<void> {
  if (saving.value) {
    return;
  }
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }
  if (!validateDynamicBuilders()) {
    return;
  }

  const payload: AutomationRulePayload = {
    name: formState.name.trim(),
    description: formState.description.trim() || null,
    entity_type: formState.entity_type,
    execution_mode: formState.execution_mode,
    schedule_cron: formState.schedule_cron.trim() || '0 * * * *',
    cooldown_hours: Math.max(0, Math.trunc(formState.cooldown_hours ?? 24)),
    is_enabled: formState.is_enabled,
    scope_filter: buildScopeFilter(),
    conditions: {
      logic: formState.logic,
      lookback_days: Math.max(1, Math.trunc(formState.lookback_days ?? 7)),
      attribution_window: formState.attribution_window,
      items: formState.conditions.map((c) => ({
        metric: c.metric,
        operator: c.operator,
        value: Number(c.value),
      })),
    },
    actions: formState.actions.map((a): AutomationActionItem => {
      if (isNegativeKeywordAction(a.type)) {
        return {
          type: a.type,
          match_type: a.match_type || 'negative_exact',
          level: a.level || 'campaign',
        };
      }
      if (isNumericAction(a.type)) {
        const item: AutomationActionItem = {
          type: a.type,
          value: Number(a.value),
        };
        if (a.min_value !== null && Number.isFinite(a.min_value)) {
          item.min_value = Number(a.min_value);
        }
        if (a.max_value !== null && Number.isFinite(a.max_value)) {
          item.max_value = Number(a.max_value);
        }
        return item;
      }
      return { type: a.type };
    }),
  };

  saving.value = true;
  try {
    const saved = props.rule
      ? await updateAutomationRule(props.rule.id, payload)
      : await createAutomationRule(payload);
    message.success(props.rule ? t('common.updateSuccess') : t('common.createSuccess'));
    emit('saved', saved);
    emit('update:open', false);
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    const firstFieldErr = apiErr.errors ? Object.values(apiErr.errors)[0]?.[0] : undefined;
    message.error(firstFieldErr || apiErr.message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <a-drawer
    :open="open"
    :title="isEditMode ? t('automation.rules.edit') : t('automation.rules.create')"
    :width="720"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
      <div class="drawer-section">
        <a-form-item :label="t('automation.rules.name')" name="name">
          <a-input
            v-model:value="formState.name"
            :placeholder="t('automation.rules.namePlaceholder')"
          />
        </a-form-item>

        <a-form-item :label="t('automation.rules.description')" name="description">
          <a-textarea
            v-model:value="formState.description"
            :rows="2"
            :placeholder="t('automation.rules.descriptionPlaceholder')"
          />
        </a-form-item>

        <div class="form-grid-2">
          <a-form-item :label="t('automation.rules.entityType')" name="entity_type">
            <a-select v-model:value="formState.entity_type" :options="entityTypeOptions" />
          </a-form-item>

          <a-form-item :label="t('automation.rules.executionMode')" name="execution_mode">
            <a-select v-model:value="formState.execution_mode" :options="executionModeOptions" />
          </a-form-item>
        </div>

        <a-alert
          v-if="modeDescriptionText"
          :type="modeAlertType"
          show-icon
          class="section-alert"
          :message="modeDescriptionText"
        />

        <div class="form-grid-3">
          <a-form-item :label="t('automation.rules.scheduleCron')" name="schedule_cron">
            <a-input
              v-model:value="formState.schedule_cron"
              class="mono-text"
              :placeholder="t('automation.rules.scheduleCronPlaceholder')"
            />
          </a-form-item>

          <a-form-item :label="t('automation.rules.cooldownHours')" name="cooldown_hours">
            <a-input-number
              v-model:value="formState.cooldown_hours"
              :min="0"
              :max="720"
              :precision="0"
              class="full-width-num tabular-nums"
            />
          </a-form-item>

          <a-form-item :label="t('automation.rules.isEnabled')">
            <a-switch v-model:checked="formState.is_enabled" />
          </a-form-item>
        </div>

        <div class="cron-presets-row">
          <span class="presets-label">{{ t('automation.rules.cronPresetsLabel') }}:</span>
          <div class="presets-pills">
            <button
              v-for="preset in CRON_PRESETS"
              :key="preset.cron"
              type="button"
              class="preset-pill mono-text"
              :class="{ active: formState.schedule_cron.trim() === preset.cron }"
              @click="formState.schedule_cron = preset.cron"
            >
              {{ t(`automation.cronPresets.${preset.key}`) }}
            </button>
          </div>
        </div>

        <a-alert
          type="info"
          show-icon
          class="section-alert"
          :message="
            t('automation.rules.cooldownNotice', {
              hours: formState.cooldown_hours ?? 0,
            })
          "
        />
      </div>

      <!-- Scope Filter Section -->
      <div class="builder-card">
        <div class="builder-header">
          <div>
            <h3 class="builder-title">{{ t('automation.scope.title') }}</h3>
            <p class="builder-subtitle">{{ t('automation.scope.subtitle') }}</p>
          </div>
          <a-tag v-if="loadingRefs" color="processing">{{ t('common.loading') }}</a-tag>
          <a-tag
            v-else-if="
              formState.scope_ad_account_ids.length === 0 &&
              formState.scope_campaign_ids.length === 0 &&
              formState.scope_store_ids.length === 0 &&
              formState.scope_statuses.length === 0
            "
          >
            {{ t('automation.scope.allAuthorized') }}
          </a-tag>
        </div>

        <div class="form-grid-2">
          <a-form-item :label="t('automation.scope.adAccounts')">
            <a-select
              v-model:value="formState.scope_ad_account_ids"
              mode="multiple"
              allow-clear
              show-search
              option-filter-prop="label"
              :options="adAccountOptions"
              :placeholder="t('automation.scope.allAuthorized')"
            />
          </a-form-item>

          <a-form-item :label="t('automation.scope.campaigns')">
            <a-select
              v-model:value="formState.scope_campaign_ids"
              mode="multiple"
              allow-clear
              show-search
              option-filter-prop="label"
              :options="campaignOptions"
              :placeholder="t('automation.scope.allAuthorized')"
            />
          </a-form-item>

          <a-form-item :label="t('automation.scope.stores')">
            <a-select
              v-model:value="formState.scope_store_ids"
              mode="multiple"
              allow-clear
              show-search
              option-filter-prop="label"
              :options="storeOptions"
              :placeholder="t('automation.scope.allAuthorized')"
            />
          </a-form-item>

          <a-form-item :label="t('automation.scope.statuses')">
            <a-select
              v-model:value="formState.scope_statuses"
              mode="multiple"
              allow-clear
              :options="scopeStatusOptions"
              :placeholder="t('automation.scope.allAuthorized')"
            />
          </a-form-item>
        </div>
      </div>

      <!-- Conditions Builder -->
      <div class="builder-card">
        <div class="builder-header">
          <div>
            <h3 class="builder-title">{{ t('automation.conditions.title') }}</h3>
            <p class="builder-subtitle">{{ t('automation.conditions.subtitle') }}</p>
          </div>
          <a-button type="dashed" size="small" @click="addConditionRow">
            <template #icon><PlusOutlined /></template>
            {{ t('automation.conditions.addCondition') }}
          </a-button>
        </div>

        <div class="form-grid-3">
          <a-form-item :label="t('automation.conditions.logic')">
            <a-select
              v-model:value="formState.logic"
              :options="[
                { value: 'and', label: t('automation.conditions.logicAnd') },
                { value: 'or', label: t('automation.conditions.logicOr') },
              ]"
            />
          </a-form-item>

          <a-form-item :label="t('automation.conditions.lookbackDays')">
            <a-input-number
              v-model:value="formState.lookback_days"
              :min="1"
              :max="90"
              :precision="0"
              :addon-after="t('automation.conditions.lookbackDaysUnit')"
              class="full-width-num tabular-nums"
            />
          </a-form-item>

          <a-form-item :label="t('automation.conditions.attributionWindow')">
            <a-select
              v-model:value="formState.attribution_window"
              :options="attributionWindowOptions"
            />
          </a-form-item>
        </div>

        <div class="dynamic-rows">
          <div
            v-for="(cond, index) in formState.conditions"
            :key="cond.uid"
            class="dynamic-row condition-row"
          >
            <span class="row-index mono-text tabular-nums">#{{ index + 1 }}</span>

            <a-select
              v-model:value="cond.metric"
              :options="metricOptions"
              :placeholder="t('automation.conditions.metric')"
              size="small"
            />

            <a-select
              v-model:value="cond.operator"
              :options="operatorOptions"
              :placeholder="t('automation.conditions.operator')"
              size="small"
            />

            <a-input-number
              v-model:value="cond.value"
              :step="0.5"
              :precision="2"
              :placeholder="t('automation.conditions.valuePlaceholder')"
              size="small"
              class="full-width-num tabular-nums"
            />

            <a-button
              type="text"
              danger
              size="small"
              :disabled="formState.conditions.length <= 1"
              :title="t('automation.conditions.removeCondition')"
              @click="removeConditionRow(cond.uid)"
            >
              <template #icon><DeleteOutlined /></template>
            </a-button>
          </div>
        </div>
      </div>

      <!-- Actions Builder -->
      <div class="builder-card">
        <div class="builder-header">
          <div>
            <h3 class="builder-title">{{ t('automation.actions.title') }}</h3>
            <p class="builder-subtitle">{{ t('automation.actions.subtitle') }}</p>
          </div>
          <a-button type="dashed" size="small" @click="addActionRow">
            <template #icon><PlusOutlined /></template>
            {{ t('automation.actions.addAction') }}
          </a-button>
        </div>

        <div class="dynamic-rows">
          <div
            v-for="(act, index) in formState.actions"
            :key="act.uid"
            class="action-row-card"
          >
            <div class="action-row-head">
              <div class="action-type-wrap">
                <span class="row-index mono-text tabular-nums">#{{ index + 1 }}</span>
                <a-select
                  :value="act.type"
                  :options="actionTypeOptions"
                  size="small"
                  class="action-type-select"
                  @update:value="(val: unknown) => handleActionTypeChange(act, val)"
                />
              </div>

              <a-button
                type="text"
                danger
                size="small"
                :disabled="formState.actions.length <= 1"
                @click="removeActionRow(act.uid)"
              >
                <template #icon><DeleteOutlined /></template>
                {{ t('automation.actions.removeAction') }}
              </a-button>
            </div>

            <div v-if="isNumericAction(act.type)" class="form-grid-3 action-params-grid">
              <div>
                <div class="mini-field-label">{{ t('automation.actions.value') }}</div>
                <a-input-number
                  v-model:value="act.value"
                  :step="act.type.endsWith('_pct') ? 5 : 0.1"
                  :precision="2"
                  :addon-after="act.type.endsWith('_pct') ? '%' : undefined"
                  :placeholder="t('automation.actions.valuePlaceholder')"
                  size="small"
                  class="full-width-num tabular-nums"
                />
              </div>

              <div>
                <div class="mini-field-label">{{ t('automation.actions.minValue') }}</div>
                <a-input-number
                  v-model:value="act.min_value"
                  :min="0"
                  :step="0.5"
                  :precision="2"
                  size="small"
                  class="full-width-num tabular-nums"
                />
              </div>

              <div>
                <div class="mini-field-label">{{ t('automation.actions.maxValue') }}</div>
                <a-input-number
                  v-model:value="act.max_value"
                  :min="0"
                  :step="0.5"
                  :precision="2"
                  size="small"
                  class="full-width-num tabular-nums"
                />
              </div>
            </div>

            <div v-else-if="isNegativeKeywordAction(act.type)" class="form-grid-2 action-params-grid">
              <div>
                <div class="mini-field-label">{{ t('automation.actions.matchType') }}</div>
                <a-select
                  v-model:value="act.match_type"
                  :options="negativeMatchTypeOptions"
                  size="small"
                  class="full-width"
                />
              </div>

              <div>
                <div class="mini-field-label">{{ t('automation.actions.level') }}</div>
                <a-select
                  v-model:value="act.level"
                  :options="negativeLevelOptions"
                  size="small"
                  class="full-width"
                />
              </div>
            </div>
          </div>
        </div>
      </div>
    </a-form>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.cancel') }}</a-button>
        <a-button
          v-permission="'automation.rules.manage'"
          type="primary"
          :loading="saving"
          @click="handleSubmit"
        >
          {{ t('common.save') }}
        </a-button>
      </div>
    </template>
  </a-drawer>
</template>

<style scoped>
.drawer-section {
  display: flex;
  flex-direction: column;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.form-grid-3 {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}

.full-width {
  width: 100%;
}

.full-width-num {
  width: 100%;
}

.full-width-num :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.section-alert {
  margin-bottom: 14px;
}

.cron-presets-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}

.presets-label {
  font-size: 12px;
  color: var(--text-secondary);
}

.presets-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.preset-pill {
  padding: 2px 8px;
  font-size: 11px;
  border-radius: 999px;
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
  cursor: pointer;
  transition: all 0.15s ease;
}

.preset-pill:hover {
  border-color: var(--accent-primary);
  color: var(--accent-primary);
}

.preset-pill.active {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
  color: var(--accent-primary);
  font-weight: 600;
}

.builder-card {
  margin-top: 14px;
  padding: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.builder-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
}

.builder-title {
  margin: 0;
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.builder-subtitle {
  margin: 2px 0 0;
  font-size: 11px;
  color: var(--text-secondary);
}

.dynamic-rows {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.dynamic-row {
  display: grid;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
}

.condition-row {
  grid-template-columns: 30px minmax(140px, 1.4fr) minmax(120px, 1.1fr) minmax(110px, 1fr) 32px;
}

.row-index {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-muted);
}

.action-row-card {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.action-row-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.action-type-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
  flex: 1;
}

.action-type-select {
  min-width: 240px;
  max-width: 340px;
}

.action-params-grid {
  padding-top: 2px;
}

.mini-field-label {
  font-size: 11px;
  color: var(--text-secondary);
  margin-bottom: 4px;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 680px) {
  .form-grid-2,
  .form-grid-3,
  .condition-row {
    grid-template-columns: 1fr;
  }
}
</style>
