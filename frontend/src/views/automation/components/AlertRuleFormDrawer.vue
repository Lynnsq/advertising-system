<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import { createAlertRule, updateAlertRule } from '@/api/automation';
import { extractApiError } from '@/api/http';
import { fetchAdAccounts } from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem } from '@/types/phase1';
import {
  ALERT_DELIVERY_MODES,
  ALERT_METRIC_TYPES,
  ALERT_SEVERITIES,
  type AlertRuleItem,
  type AlertRulePayload,
} from '@/types/phase4';

const props = withDefaults(
  defineProps<{
    open: boolean;
    rule?: AlertRuleItem | null;
  }>(),
  {
    rule: null,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  saved: [rule: AlertRuleItem];
}>();

const { t, te } = useI18n();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const isEditMode = computed(() => props.rule !== null);

const saving = ref(false);
const loadingAccounts = ref(false);
const formRef = ref<FormInstance>();
const adAccounts = ref<AdAccountItem[]>([]);
const accountsLoadedVersion = ref<number>(-1);

const formState = reactive<{
  name: string;
  ad_account_id: number | undefined;
  metric_type: string;
  severity: string;
  threshold_value: number | null;
  comparison_window_hours: number;
  auto_circuit_break: boolean;
  delivery_mode: string;
  webhook_url: string;
  webhook_secret: string;
  clear_webhook: boolean;
  cooldown_minutes: number;
  is_enabled: boolean;
}>({
  name: '',
  ad_account_id: undefined,
  metric_type: 'burn_rate',
  severity: 'warning',
  threshold_value: 80,
  comparison_window_hours: 24,
  auto_circuit_break: false,
  delivery_mode: 'mock',
  webhook_url: '',
  webhook_secret: '',
  clear_webhook: false,
  cooldown_minutes: 60,
  is_enabled: true,
});

const accountOptions = computed(() => {
  const list = adAccounts.value.map((acc) => ({
    value: acc.id,
    label: `${acc.name} (${acc.external_id} · ${acc.marketplace})`,
  }));
  if (
    props.rule?.ad_account_id &&
    !list.some((opt) => opt.value === props.rule?.ad_account_id)
  ) {
    list.unshift({
      value: props.rule.ad_account_id,
      label: props.rule.ad_account_name || `#${props.rule.ad_account_id}`,
    });
  }
  return list;
});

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

const metricHint = computed(() => {
  const key = `alerts.metricHints.${formState.metric_type}`;
  return te(key) ? t(key) : t('alerts.rules.thresholdHint');
});

const existingMaskedWebhook = computed<string | null>(
  () => props.rule?.masked_webhook_url || props.rule?.webhook_url_masked || null,
);

const hasStoredWebhookOrSecret = computed<boolean>(() =>
  Boolean(
    existingMaskedWebhook.value ||
      props.rule?.has_webhook_url ||
      props.rule?.has_webhook_secret,
  ),
);

const formRules = computed<Record<string, Rule[]>>(() => ({
  name: [{ required: true, message: t('alerts.rules.namePlaceholder'), trigger: 'blur' }],
  metric_type: [{ required: true, message: t('alerts.rules.metricType'), trigger: 'change' }],
  severity: [{ required: true, message: t('alerts.rules.severity'), trigger: 'change' }],
  threshold_value: [
    {
      required: true,
      validator: async (_rule: unknown, val: unknown) => {
        const num = typeof val === 'number' ? val : Number(val);
        if (!Number.isFinite(num) || num <= 0) {
          throw new Error(t('alerts.rules.thresholdHint'));
        }
      },
      trigger: 'change',
    },
  ],
}));

async function loadAdAccounts(): Promise<void> {
  if (!authStore.hasPermission('settings.ad_accounts.view')) {
    return;
  }
  if (accountsLoadedVersion.value === authStore.contextVersion && adAccounts.value.length > 0) {
    return;
  }
  loadingAccounts.value = true;
  try {
    const res = await fetchAdAccounts({ per_page: 200 });
    adAccounts.value = res.items;
    accountsLoadedVersion.value = authStore.contextVersion;
  } catch {
    // Non-critical reference list
  } finally {
    loadingAccounts.value = false;
  }
}

watch(
  [() => props.open, () => props.rule],
  ([isOpen, rule]) => {
    if (!isOpen) {
      return;
    }
    if (rule) {
      formState.name = rule.name;
      formState.ad_account_id = rule.ad_account_id ?? undefined;
      formState.metric_type = rule.metric_type;
      formState.severity = rule.severity || 'warning';
      const parsedThreshold = Number(rule.threshold_value);
      formState.threshold_value = Number.isFinite(parsedThreshold) ? parsedThreshold : 0;
      formState.comparison_window_hours = rule.comparison_window_hours || 24;
      formState.auto_circuit_break = Boolean(rule.auto_circuit_break);
      formState.delivery_mode = rule.delivery_mode || 'mock';
      formState.webhook_url = '';
      formState.webhook_secret = '';
      formState.clear_webhook = false;
      formState.cooldown_minutes = Number.isFinite(rule.cooldown_minutes)
        ? rule.cooldown_minutes
        : 60;
      formState.is_enabled = Boolean(rule.is_enabled);
    } else {
      formState.name = '';
      formState.ad_account_id = undefined;
      formState.metric_type = 'burn_rate';
      formState.severity = 'warning';
      formState.threshold_value = 80;
      formState.comparison_window_hours = 24;
      formState.auto_circuit_break = false;
      formState.delivery_mode = 'mock';
      formState.webhook_url = '';
      formState.webhook_secret = '';
      formState.clear_webhook = false;
      formState.cooldown_minutes = 60;
      formState.is_enabled = true;
    }
    formRef.value?.clearValidate();
    void loadAdAccounts();
  },
  { immediate: true },
);

async function handleSubmit(): Promise<void> {
  if (saving.value) {
    return;
  }
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }
  if (formState.threshold_value === null) {
    return;
  }

  const payload: AlertRulePayload = {
    ad_account_id: formState.ad_account_id ?? null,
    name: formState.name.trim(),
    metric_type: formState.metric_type,
    severity: formState.severity,
    threshold_value: formState.threshold_value,
    comparison_window_hours: Math.max(1, Math.trunc(formState.comparison_window_hours || 24)),
    auto_circuit_break: formState.auto_circuit_break,
    channel: 'dingtalk',
    delivery_mode: formState.delivery_mode,
    cooldown_minutes: Math.max(0, Math.trunc(formState.cooldown_minutes ?? 60)),
    is_enabled: formState.is_enabled,
  };

  if (isEditMode.value && formState.clear_webhook) {
    payload.clear_webhook = true;
  } else {
    const trimmedUrl = formState.webhook_url.trim();
    const trimmedSecret = formState.webhook_secret.trim();
    if (trimmedUrl !== '') {
      payload.webhook_url = trimmedUrl;
    }
    if (trimmedSecret !== '') {
      payload.webhook_secret = trimmedSecret;
    }
  }

  saving.value = true;
  try {
    const saved = props.rule
      ? await updateAlertRule(props.rule.id, payload)
      : await createAlertRule(payload);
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
    :title="isEditMode ? t('alerts.rules.edit') : t('alerts.rules.create')"
    :width="640"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
      <a-form-item :label="t('alerts.rules.name')" name="name">
        <a-input
          v-model:value="formState.name"
          :placeholder="t('alerts.rules.namePlaceholder')"
        />
      </a-form-item>

      <a-form-item :label="t('alerts.rules.adAccount')" name="ad_account_id">
        <a-select
          v-model:value="formState.ad_account_id"
          :options="accountOptions"
          :loading="loadingAccounts"
          :placeholder="t('alerts.rules.allAccounts')"
          allow-clear
          show-search
          option-filter-prop="label"
        />
      </a-form-item>

      <div class="form-grid-2">
        <a-form-item :label="t('alerts.rules.metricType')" name="metric_type">
          <a-select v-model:value="formState.metric_type" :options="metricTypeOptions" />
        </a-form-item>

        <a-form-item :label="t('alerts.rules.severity')" name="severity">
          <a-select v-model:value="formState.severity" :options="severityOptions" />
        </a-form-item>
      </div>

      <a-alert type="info" show-icon class="section-alert" :message="metricHint" />

      <div class="form-grid-3">
        <a-form-item
          :label="t('alerts.rules.thresholdValue')"
          name="threshold_value"
          :extra="t('alerts.rules.thresholdHint')"
        >
          <a-input-number
            v-model:value="formState.threshold_value"
            :min="0"
            :step="1"
            :precision="2"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item
          :label="t('alerts.rules.comparisonWindowHours')"
          name="comparison_window_hours"
        >
          <a-input-number
            v-model:value="formState.comparison_window_hours"
            :min="1"
            :max="168"
            :precision="0"
            :addon-after="t('alerts.rules.hoursUnit')"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item :label="t('alerts.rules.cooldownMinutes')" name="cooldown_minutes">
          <a-input-number
            v-model:value="formState.cooldown_minutes"
            :min="0"
            :max="10080"
            :precision="0"
            :addon-after="t('alerts.rules.minutesUnit')"
            class="full-width-num tabular-nums"
          />
        </a-form-item>
      </div>

      <div class="form-grid-2">
        <a-form-item :label="t('alerts.rules.deliveryMode')" name="delivery_mode">
          <a-select v-model:value="formState.delivery_mode" :options="deliveryModeOptions" />
        </a-form-item>

        <a-form-item :label="t('alerts.rules.isEnabled')">
          <a-switch v-model:checked="formState.is_enabled" />
        </a-form-item>
      </div>

      <div class="circuit-box">
        <div class="circuit-row">
          <div>
            <div class="circuit-title">{{ t('alerts.rules.autoCircuitBreak') }}</div>
            <div class="circuit-desc">{{ t('alerts.rules.autoCircuitBreakHint') }}</div>
          </div>
          <a-switch v-model:checked="formState.auto_circuit_break" />
        </div>
      </div>

      <!-- Webhook & Secret Section -->
      <div class="webhook-card">
        <div class="webhook-header">
          <span class="webhook-title">{{ t('alerts.rules.channel') }}: DingTalk</span>
          <a-tag
            v-if="isEditMode"
            :color="hasStoredWebhookOrSecret ? 'green' : 'default'"
          >
            {{
              hasStoredWebhookOrSecret
                ? t('alerts.rules.webhookConfiguredTag')
                : t('alerts.rules.webhookNotConfiguredTag')
            }}
          </a-tag>
        </div>

        <a-alert
          type="info"
          show-icon
          :message="t('alerts.rules.webhookEncryptedHint')"
        />

        <div v-if="isEditMode && existingMaskedWebhook" class="masked-preview-box">
          <span class="masked-label">
            {{ isZh ? '当前脱敏 Webhook:' : 'Current Masked Webhook:' }}
          </span>
          <span class="mono-text masked-value">{{ existingMaskedWebhook }}</span>
        </div>

        <a-form-item :label="t('alerts.rules.webhookUrl')" name="webhook_url">
          <a-input
            v-model:value="formState.webhook_url"
            :disabled="formState.clear_webhook"
            :placeholder="existingMaskedWebhook || t('alerts.rules.webhookUrlPlaceholder')"
            autocomplete="off"
            class="mono-text"
          />
        </a-form-item>

        <a-form-item :label="t('alerts.rules.webhookSecret')" name="webhook_secret">
          <a-input-password
            v-model:value="formState.webhook_secret"
            :disabled="formState.clear_webhook"
            :placeholder="t('alerts.rules.webhookSecretPlaceholder')"
            autocomplete="new-password"
            class="mono-text"
          />
        </a-form-item>

        <a-checkbox
          v-if="isEditMode && hasStoredWebhookOrSecret"
          v-model:checked="formState.clear_webhook"
        >
          {{ t('alerts.rules.clearWebhook') }}
        </a-checkbox>
      </div>
    </a-form>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.cancel') }}</a-button>
        <a-button
          v-permission="'alerts.rules.manage'"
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

.circuit-box {
  margin-bottom: 14px;
  padding: 12px 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.circuit-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.circuit-title {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.circuit-desc {
  margin-top: 2px;
  font-size: 11px;
  color: var(--text-secondary);
}

.webhook-card {
  padding: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.webhook-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.webhook-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.masked-preview-box {
  padding: 8px 10px;
  border-radius: 4px;
  border: 1px dashed var(--border-strong);
  background-color: var(--bg-surface);
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.masked-label {
  font-size: 11px;
  color: var(--text-muted);
}

.masked-value {
  font-size: 12px;
  color: var(--text-primary);
  word-break: break-all;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 640px) {
  .form-grid-2,
  .form-grid-3 {
    grid-template-columns: 1fr;
  }
}
</style>
