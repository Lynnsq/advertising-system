<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import { ReloadOutlined, SaveOutlined } from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import { fetchTenantSettings, updateTenantSettings } from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { TenantItem, TenantSettingsUpdatePayload } from '@/types/phase1';
import { TIMEZONE_OPTIONS } from '@/utils/dayjs';

const CURRENCY_OPTIONS = ['USD', 'CAD', 'MXN', 'EUR', 'GBP', 'CNY'] as const;

const KNOWN_SETTING_KEYS = new Set([
  'dingtalk_webhook_url',
  'dingtalk_secret',
  'circuit_breaker_multiplier',
  'circuit_breaker_daily_spend_pct',
  'approval_enabled',
  'approval_budget_threshold',
  'approval_budget_increase_amount',
  'approval_budget_increase_pct',
  'approval_batch_pause_threshold',
  'max_effective_bid_warning',
  'max_effective_cpc_multiplier_warn',
]);

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const saving = ref(false);
const formRef = ref<FormInstance>();
const rawSettings = ref<Record<string, unknown>>({});
const initialMaskedWebhook = ref('');
const initialMaskedDingtalkSecret = ref('');

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);

const canManage = computed(() => authStore.hasPermission('settings.tenant.manage'));

const formState = reactive<{
  code: string;
  name: string;
  default_currency: string;
  default_timezone: string;
  dingtalk_webhook_url: string;
  dingtalk_secret: string;
  circuit_breaker_multiplier: number | null;
  approval_enabled: boolean;
  approval_budget_threshold: number | null;
  approval_budget_increase_amount: number | null;
  approval_budget_increase_pct: number | null;
  approval_batch_pause_threshold: number | null;
  max_effective_bid_warning: number | null;
}>({
  code: '',
  name: '',
  default_currency: 'USD',
  default_timezone: 'America/Los_Angeles',
  dingtalk_webhook_url: '',
  dingtalk_secret: '',
  circuit_breaker_multiplier: null,
  approval_enabled: true,
  approval_budget_threshold: null,
  approval_budget_increase_amount: null,
  approval_budget_increase_pct: null,
  approval_batch_pause_threshold: null,
  max_effective_bid_warning: null,
});

const currencyOptions = computed(() =>
  CURRENCY_OPTIONS.map((code) => ({
    value: code,
    label: code,
  })),
);

const timezoneOptions = computed(() =>
  TIMEZONE_OPTIONS.map((item) => ({
    value: item.value,
    label: appStore.locale === 'zh-CN' ? item.labelZh : item.labelEn,
  })),
);

const extraSettingsEntries = computed(() =>
  Object.entries(rawSettings.value)
    .filter(([key]) => !KNOWN_SETTING_KEYS.has(key))
    .map(([key, value]) => ({
      key,
      value: typeof value === 'string' ? value : JSON.stringify(value),
    })),
);

const formRules = computed<Record<string, Rule[]>>(() => ({
  name: [{ required: true, message: t('settings.tenant.tenantName'), trigger: 'blur' }],
  default_currency: [
    { required: true, message: t('settings.tenant.defaultCurrency'), trigger: 'change' },
  ],
  default_timezone: [
    { required: true, message: t('settings.tenant.defaultTimezone'), trigger: 'change' },
  ],
}));

function toFiniteNumber(val: unknown): number | null {
  if (typeof val === 'number' && Number.isFinite(val)) {
    return val;
  }
  if (typeof val === 'string' && val.trim() !== '') {
    const parsed = Number(val);
    return Number.isFinite(parsed) ? parsed : null;
  }
  return null;
}

function toBoolean(val: unknown, fallback = true): boolean {
  if (typeof val === 'boolean') {
    return val;
  }
  if (typeof val === 'number') {
    return val !== 0;
  }
  if (typeof val === 'string') {
    const normalized = val.trim().toLowerCase();
    if (normalized === 'true' || normalized === '1') {
      return true;
    }
    if (normalized === 'false' || normalized === '0') {
      return false;
    }
  }
  return fallback;
}

function hydrateFromTenant(tenant: TenantItem): void {
  const settings = tenant.settings && typeof tenant.settings === 'object' ? tenant.settings : {};
  rawSettings.value = { ...settings };

  formState.code = tenant.code;
  formState.name = tenant.name;
  formState.default_currency = tenant.default_currency;
  formState.default_timezone = tenant.default_timezone;

  const webhook =
    typeof settings.dingtalk_webhook_url === 'string' ? settings.dingtalk_webhook_url : '';
  initialMaskedWebhook.value = webhook;
  formState.dingtalk_webhook_url = webhook;

  const secret = typeof settings.dingtalk_secret === 'string' ? settings.dingtalk_secret : '';
  initialMaskedDingtalkSecret.value = secret;
  formState.dingtalk_secret = secret;

  formState.circuit_breaker_multiplier =
    toFiniteNumber(settings.circuit_breaker_multiplier) ??
    toFiniteNumber(settings.circuit_breaker_daily_spend_pct);

  formState.approval_enabled = toBoolean(settings.approval_enabled, true);
  formState.approval_budget_threshold = toFiniteNumber(settings.approval_budget_threshold);
  formState.approval_budget_increase_amount = toFiniteNumber(
    settings.approval_budget_increase_amount,
  );
  formState.approval_budget_increase_pct = toFiniteNumber(settings.approval_budget_increase_pct);
  formState.approval_batch_pause_threshold = toFiniteNumber(
    settings.approval_batch_pause_threshold,
  );

  formState.max_effective_bid_warning =
    toFiniteNumber(settings.max_effective_bid_warning) ??
    toFiniteNumber(settings.max_effective_cpc_multiplier_warn);
}

async function loadTenantSettings(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const tenant = await fetchTenantSettings();
    hydrateFromTenant(tenant);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function setNullableNumberSetting(
  target: Record<string, unknown>,
  key: string,
  value: number | null,
): void {
  if (value !== null) {
    target[key] = value;
  } else if (key in rawSettings.value) {
    target[key] = null;
  } else {
    delete target[key];
  }
}

function buildSettingsPayload(): Record<string, unknown> {
  const nextSettings: Record<string, unknown> = { ...rawSettings.value };

  const webhookInput = formState.dingtalk_webhook_url.trim();
  if (
    webhookInput !== '' &&
    webhookInput !== initialMaskedWebhook.value &&
    !webhookInput.includes('****')
  ) {
    nextSettings.dingtalk_webhook_url = webhookInput;
  } else if (initialMaskedWebhook.value !== '') {
    // Preserve existing masked token placeholder so backend retains encrypted secret without overwriting
    nextSettings.dingtalk_webhook_url = initialMaskedWebhook.value;
  } else {
    delete nextSettings.dingtalk_webhook_url;
  }

  const secretInput = formState.dingtalk_secret.trim();
  if (
    secretInput !== '' &&
    secretInput !== initialMaskedDingtalkSecret.value &&
    !secretInput.includes('****')
  ) {
    nextSettings.dingtalk_secret = secretInput;
  } else if (initialMaskedDingtalkSecret.value !== '') {
    nextSettings.dingtalk_secret = initialMaskedDingtalkSecret.value;
  } else {
    delete nextSettings.dingtalk_secret;
  }

  if (formState.circuit_breaker_multiplier !== null) {
    nextSettings.circuit_breaker_multiplier = formState.circuit_breaker_multiplier;
    if (
      'circuit_breaker_daily_spend_pct' in rawSettings.value &&
      !('circuit_breaker_multiplier' in rawSettings.value)
    ) {
      nextSettings.circuit_breaker_daily_spend_pct = formState.circuit_breaker_multiplier;
    }
  } else {
    delete nextSettings.circuit_breaker_multiplier;
  }

  nextSettings.approval_enabled = Boolean(formState.approval_enabled);
  setNullableNumberSetting(
    nextSettings,
    'approval_budget_threshold',
    formState.approval_budget_threshold,
  );
  setNullableNumberSetting(
    nextSettings,
    'approval_budget_increase_amount',
    formState.approval_budget_increase_amount,
  );
  setNullableNumberSetting(
    nextSettings,
    'approval_budget_increase_pct',
    formState.approval_budget_increase_pct,
  );
  setNullableNumberSetting(
    nextSettings,
    'approval_batch_pause_threshold',
    formState.approval_batch_pause_threshold !== null
      ? Math.max(1, Math.trunc(formState.approval_batch_pause_threshold))
      : null,
  );

  if (formState.max_effective_bid_warning !== null) {
    nextSettings.max_effective_bid_warning = formState.max_effective_bid_warning;
    if (
      'max_effective_cpc_multiplier_warn' in rawSettings.value &&
      !('max_effective_bid_warning' in rawSettings.value)
    ) {
      nextSettings.max_effective_cpc_multiplier_warn = formState.max_effective_bid_warning;
    }
  } else {
    delete nextSettings.max_effective_bid_warning;
  }

  return nextSettings;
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

  saving.value = true;
  try {
    const payload: TenantSettingsUpdatePayload = {
      name: formState.name.trim(),
      default_currency: formState.default_currency,
      default_timezone: formState.default_timezone,
      settings: buildSettingsPayload(),
    };

    const updated = await updateTenantSettings(payload);
    hydrateFromTenant(updated);
    message.success(t('common.saveSuccess'));
    await authStore.fetchMe(router).catch(() => undefined);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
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
  () => [authStore.contextVersion, requiresTenantSelection.value] as const,
  ([, needsTenant]) => {
    if (!needsTenant) {
      void loadTenantSettings();
    }
  },
);

onMounted(() => {
  if (!requiresTenantSelection.value) {
    void loadTenantSettings();
  }
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('settings.tenant.title') }}</h1>
        <p class="page-header-subtitle">{{ t('settings.tenant.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button
          size="small"
          :disabled="requiresTenantSelection"
          :loading="loading"
          @click="loadTenantSettings"
        >
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
      </div>
    </div>

    <div v-if="requiresTenantSelection" class="b2b-card tenant-required-card">
      <a-alert
        type="info"
        show-icon
        :message="t('layout.tenantSwitcher')"
        :description="
          appStore.locale === 'zh-CN'
            ? '当前处于平台全局视角，请先选择一个租户工作区以查看或修改租户设置。'
            : 'You are in Platform Scope. Select a tenant workspace below to configure its settings.'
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
          {{ tenant.name }} ({{ tenant.code }})
        </a-button>
      </div>
    </div>

    <a-spin v-else :spinning="loading">
      <a-form
        ref="formRef"
        layout="vertical"
        :model="formState"
        :rules="formRules"
        class="settings-form-layout"
      >
        <div class="settings-cards-grid">
          <div class="b2b-card settings-card">
            <h2 class="section-title">{{ t('settings.tenant.basicInfo') }}</h2>

            <a-form-item :label="t('settings.tenant.tenantCode')">
              <a-input :value="formState.code" disabled class="mono-text" />
            </a-form-item>

            <a-form-item :label="t('settings.tenant.tenantName')" name="name">
              <a-input v-model:value="formState.name" :disabled="!canManage" />
            </a-form-item>

            <div class="form-grid-2">
              <a-form-item :label="t('settings.tenant.defaultCurrency')" name="default_currency">
                <a-select
                  v-model:value="formState.default_currency"
                  :options="currencyOptions"
                  :disabled="!canManage"
                  show-search
                />
              </a-form-item>

              <a-form-item :label="t('settings.tenant.defaultTimezone')" name="default_timezone">
                <a-select
                  v-model:value="formState.default_timezone"
                  :options="timezoneOptions"
                  :disabled="!canManage"
                />
              </a-form-item>
            </div>
          </div>

          <div class="b2b-card settings-card">
            <h2 class="section-title">{{ t('settings.tenant.riskAndApproval') }}</h2>

            <a-form-item
              :label="t('settings.tenant.dingtalkWebhookUrl')"
              name="dingtalk_webhook_url"
              :extra="t('settings.tenant.dingtalkPlaceholder')"
            >
              <a-input
                v-model:value="formState.dingtalk_webhook_url"
                :placeholder="t('settings.tenant.dingtalkPlaceholder')"
                :disabled="!canManage"
                class="mono-text"
              />
            </a-form-item>

            <a-form-item
              :label="
                appStore.locale === 'zh-CN'
                  ? '钉钉签名密钥 (DingTalk Secret)'
                  : 'DingTalk Signing Secret'
              "
              name="dingtalk_secret"
            >
              <a-input
                v-model:value="formState.dingtalk_secret"
                :placeholder="t('settings.tenant.dingtalkPlaceholder')"
                :disabled="!canManage"
                class="mono-text"
              />
            </a-form-item>

            <div class="form-grid-2">
              <a-form-item
                :label="t('settings.tenant.circuitBreakerMultiplier')"
                name="circuit_breaker_multiplier"
              >
                <a-input-number
                  v-model:value="formState.circuit_breaker_multiplier"
                  :min="0"
                  :step="0.1"
                  :disabled="!canManage"
                  class="tabular-nums"
                  style="width: 100%"
                />
              </a-form-item>

              <a-form-item
                :label="t('settings.tenant.maxEffectiveBidWarning')"
                name="max_effective_bid_warning"
              >
                <a-input-number
                  v-model:value="formState.max_effective_bid_warning"
                  :min="0"
                  :step="0.1"
                  :disabled="!canManage"
                  class="tabular-nums"
                  style="width: 100%"
                />
              </a-form-item>
            </div>

            <div class="approval-policy-box">
              <div class="approval-policy-header">
                <div class="approval-policy-title">{{ t('approvalSettings.sectionTitle') }}</div>
                <div class="approval-policy-subtitle">
                  {{ t('approvalSettings.sectionSubtitle') }}
                </div>
              </div>

              <a-form-item
                :label="t('approvalSettings.approvalEnabled')"
                name="approval_enabled"
                :extra="t('approvalSettings.approvalEnabledHint')"
              >
                <a-switch
                  v-model:checked="formState.approval_enabled"
                  :disabled="!canManage"
                />
              </a-form-item>

              <div class="form-grid-2">
                <a-form-item
                  :label="t('approvalSettings.budgetThreshold')"
                  name="approval_budget_threshold"
                >
                  <a-input-number
                    v-model:value="formState.approval_budget_threshold"
                    :min="0"
                    :step="50"
                    :precision="2"
                    placeholder="1000.00"
                    :disabled="!canManage"
                    class="tabular-nums"
                    style="width: 100%"
                  />
                </a-form-item>

                <a-form-item
                  :label="t('approvalSettings.budgetIncreaseAmount')"
                  name="approval_budget_increase_amount"
                >
                  <a-input-number
                    v-model:value="formState.approval_budget_increase_amount"
                    :min="0"
                    :step="50"
                    :precision="2"
                    placeholder="200.00"
                    :disabled="!canManage"
                    class="tabular-nums"
                    style="width: 100%"
                  />
                </a-form-item>

                <a-form-item
                  :label="t('approvalSettings.budgetIncreasePct')"
                  name="approval_budget_increase_pct"
                >
                  <a-input-number
                    v-model:value="formState.approval_budget_increase_pct"
                    :min="0"
                    :step="5"
                    :precision="2"
                    placeholder="50.00"
                    :disabled="!canManage"
                    class="tabular-nums"
                    style="width: 100%"
                  />
                </a-form-item>

                <a-form-item
                  :label="t('approvalSettings.batchPauseThreshold')"
                  name="approval_batch_pause_threshold"
                >
                  <a-input-number
                    v-model:value="formState.approval_batch_pause_threshold"
                    :min="1"
                    :step="1"
                    :precision="0"
                    placeholder="2"
                    :disabled="!canManage"
                    class="tabular-nums"
                    style="width: 100%"
                  />
                </a-form-item>
              </div>
            </div>

            <div v-if="extraSettingsEntries.length > 0" class="extra-settings-box">
              <div class="extra-settings-title">
                {{
                  appStore.locale === 'zh-CN'
                    ? '其他已配置参数（保存时自动保留）'
                    : 'Additional Configured Keys (Preserved on Save)'
                }}
              </div>
              <div class="extra-tags">
                <a-tag
                  v-for="item in extraSettingsEntries"
                  :key="item.key"
                  class="mono-text extra-tag"
                >
                  {{ item.key }}: {{ item.value }}
                </a-tag>
              </div>
            </div>
          </div>
        </div>

        <div class="b2b-card save-bar">
          <a-button
            v-permission="'settings.tenant.manage'"
            type="primary"
            :loading="saving"
            @click="handleSave"
          >
            <template #icon><SaveOutlined /></template>
            {{ t('settings.tenant.saveSettings') }}
          </a-button>
        </div>
      </a-form>
    </a-spin>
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

.settings-form-layout {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.settings-cards-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}

.settings-card {
  padding: 18px;
}

.section-title {
  margin: 0 0 14px;
  padding-bottom: 10px;
  border-bottom: 1px solid var(--border-subtle);
  font-size: 14px;
  font-weight: 700;
  color: var(--text-primary);
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.approval-policy-box {
  margin-bottom: 12px;
  padding: 12px 14px 4px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.approval-policy-header {
  margin-bottom: 10px;
}

.approval-policy-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.approval-policy-subtitle {
  margin-top: 2px;
  font-size: 11px;
  color: var(--text-secondary);
}

.extra-settings-box {
  margin-top: 4px;
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.extra-settings-title {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
  margin-bottom: 6px;
}

.extra-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.extra-tag {
  margin: 0;
  font-size: 11px;
}

.save-bar {
  padding: 12px 18px;
  display: flex;
  justify-content: flex-end;
}

@media (max-width: 1024px) {
  .settings-cards-grid {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 680px) {
  .form-grid-2 {
    grid-template-columns: 1fr;
  }
}
</style>
