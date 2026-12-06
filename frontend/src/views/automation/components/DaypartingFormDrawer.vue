<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import { fetchCampaigns } from '@/api/ads';
import { createDaypartingSchedule, updateDaypartingSchedule } from '@/api/automation';
import { extractApiError } from '@/api/http';
import { useAuthStore } from '@/stores/auth';
import type { AdCampaignItem } from '@/types/phase2';
import {
  DAYPARTING_MODES,
  DAYPARTING_TIMEZONES,
  type DaypartingScheduleItem,
  type DaypartingSchedulePayload,
} from '@/types/phase4';
import { getCurrencySymbol } from '@/utils/decimal';
import DaypartingMatrixEditor from './DaypartingMatrixEditor.vue';

function defaultFlatMatrix(): number[][] {
  return Array.from({ length: 7 }, () => Array.from({ length: 24 }, () => 1.0));
}

const props = withDefaults(
  defineProps<{
    open: boolean;
    schedule?: DaypartingScheduleItem | null;
  }>(),
  {
    schedule: null,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  saved: [schedule: DaypartingScheduleItem];
}>();

const { t, te } = useI18n();
const authStore = useAuthStore();

const isEditMode = computed(() => props.schedule !== null);

const saving = ref(false);
const loadingCampaigns = ref(false);
const formRef = ref<FormInstance>();
const campaigns = ref<AdCampaignItem[]>([]);
const campaignsLoadedVersion = ref<number>(-1);

const formState = reactive<{
  name: string;
  campaign_id: number | undefined;
  timezone: string;
  mode: string;
  base_daily_budget: number | null;
  is_enabled: boolean;
  hourly_matrix: number[][];
}>({
  name: '',
  campaign_id: undefined,
  timezone: 'America/Los_Angeles',
  mode: 'bid_multiplier',
  base_daily_budget: null,
  is_enabled: true,
  hourly_matrix: defaultFlatMatrix(),
});

const selectedCampaign = computed<AdCampaignItem | undefined>(() =>
  campaigns.value.find((c) => c.id === formState.campaign_id),
);

const activeCurrency = computed<string>(() => selectedCampaign.value?.currency || 'USD');
const currencySymbol = computed<string>(() => getCurrencySymbol(activeCurrency.value));

const campaignOptions = computed(() => {
  const list = campaigns.value.map((cmp) => ({
    value: cmp.id,
    label: `${cmp.name} · ${cmp.ad_account_name || `#${cmp.ad_account_id}`} (${cmp.campaign_type})`,
  }));
  if (
    props.schedule &&
    props.schedule.campaign_id &&
    !list.some((opt) => opt.value === props.schedule?.campaign_id)
  ) {
    list.unshift({
      value: props.schedule.campaign_id,
      label: props.schedule.campaign_name || `#${props.schedule.campaign_id}`,
    });
  }
  return list;
});

const timezoneOptions = computed(() =>
  DAYPARTING_TIMEZONES.map((tz) => ({
    value: tz,
    label: t(`dayparting.timezones.${tz}`),
  })),
);

const modeOptions = computed(() =>
  DAYPARTING_MODES.map((m) => ({
    value: m,
    label: t(`dayparting.modes.${m}`),
  })),
);

const modeDescription = computed(() => {
  const key = `dayparting.modeDescriptions.${formState.mode}`;
  return te(key) ? t(key) : '';
});

const formRules = computed<Record<string, Rule[]>>(() => ({
  campaign_id: [{ required: true, message: t('dayparting.fields.campaign'), trigger: 'change' }],
  timezone: [{ required: true, message: t('dayparting.fields.timezone'), trigger: 'change' }],
  mode: [{ required: true, message: t('dayparting.fields.mode'), trigger: 'change' }],
  base_daily_budget:
    formState.mode === 'budget_pacing'
      ? [
          {
            required: true,
            validator: async (_rule: unknown, val: unknown) => {
              const num = typeof val === 'number' ? val : Number(val);
              if (!Number.isFinite(num) || num <= 0) {
                throw new Error(t('dayparting.fields.baseDailyBudget'));
              }
            },
            trigger: 'change',
          },
        ]
      : [],
}));

function normalizeIncomingMatrix(raw: DaypartingScheduleItem['hourly_matrix'] | undefined): number[][] {
  if (!raw) {
    return defaultFlatMatrix();
  }
  const weekdays = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
  return Array.from({ length: 7 }, (_unused, dayIdx) => {
    let row: Array<number | string> | undefined;
    if (Array.isArray(raw)) {
      row = Array.isArray(raw[dayIdx]) ? raw[dayIdx] : undefined;
    } else if (typeof raw === 'object') {
      const candidate = raw[weekdays[dayIdx]] ?? raw[String(dayIdx)] ?? raw[String(dayIdx + 1)];
      row = Array.isArray(candidate) ? candidate : undefined;
    }
    return Array.from({ length: 24 }, (_unusedH, hIdx) => {
      const n = Number(row?.[hIdx] ?? 1.0);
      if (!Number.isFinite(n)) {
        return 1.0;
      }
      return Math.round(Math.min(3.0, Math.max(0.1, n)) * 100) / 100;
    });
  });
}

async function loadCampaignsList(): Promise<void> {
  if (!authStore.hasPermission('ads.campaigns.view')) {
    return;
  }
  if (campaignsLoadedVersion.value === authStore.contextVersion && campaigns.value.length > 0) {
    return;
  }
  loadingCampaigns.value = true;
  try {
    const res = await fetchCampaigns({ per_page: 200 });
    campaigns.value = res.items;
    campaignsLoadedVersion.value = authStore.contextVersion;
    if (!props.schedule && !formState.campaign_id && campaigns.value.length > 0) {
      formState.campaign_id = campaigns.value[0].id;
    }
  } catch {
    // Keep existing list on non-critical load error
  } finally {
    loadingCampaigns.value = false;
  }
}

watch(
  [() => props.open, () => props.schedule],
  ([isOpen, schedule]) => {
    if (!isOpen) {
      return;
    }
    if (schedule) {
      formState.name = schedule.name ?? '';
      formState.campaign_id = schedule.campaign_id;
      formState.timezone = schedule.timezone || 'America/Los_Angeles';
      formState.mode = schedule.mode || 'bid_multiplier';
      formState.base_daily_budget =
        schedule.base_daily_budget !== null && schedule.base_daily_budget !== undefined
          ? Number(schedule.base_daily_budget)
          : null;
      formState.is_enabled = Boolean(schedule.is_enabled);
      formState.hourly_matrix = normalizeIncomingMatrix(schedule.hourly_matrix);
    } else {
      formState.name = '';
      formState.campaign_id = campaigns.value[0]?.id;
      formState.timezone = 'America/Los_Angeles';
      formState.mode = 'bid_multiplier';
      formState.base_daily_budget = null;
      formState.is_enabled = true;
      formState.hourly_matrix = defaultFlatMatrix();
    }
    formRef.value?.clearValidate();
    void loadCampaignsList();
  },
  { immediate: true },
);

watch(
  [() => formState.mode, () => formState.campaign_id],
  ([mode]) => {
    if (mode === 'budget_pacing' && formState.base_daily_budget === null && selectedCampaign.value) {
      const cmpBudget = Number(selectedCampaign.value.daily_budget);
      if (Number.isFinite(cmpBudget) && cmpBudget > 0) {
        formState.base_daily_budget = cmpBudget;
      }
    }
  },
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
  if (!formState.campaign_id) {
    return;
  }

  const payload: DaypartingSchedulePayload = {
    ad_account_id: selectedCampaign.value?.ad_account_id ?? props.schedule?.ad_account_id,
    campaign_id: formState.campaign_id,
    name: formState.name.trim() || null,
    timezone: formState.timezone,
    mode: formState.mode,
    hourly_matrix: formState.hourly_matrix,
    base_daily_budget:
      formState.mode === 'budget_pacing' && formState.base_daily_budget !== null
        ? formState.base_daily_budget
        : null,
    is_enabled: formState.is_enabled,
  };

  saving.value = true;
  try {
    const saved = props.schedule
      ? await updateDaypartingSchedule(props.schedule.id, payload)
      : await createDaypartingSchedule(payload);
    message.success(props.schedule ? t('common.updateSuccess') : t('common.createSuccess'));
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
    :title="isEditMode ? t('dayparting.edit') : t('dayparting.create')"
    :width="960"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
      <div class="form-grid-2">
        <a-form-item :label="t('dayparting.fields.name')" name="name">
          <a-input
            v-model:value="formState.name"
            :placeholder="t('dayparting.fields.namePlaceholder')"
          />
        </a-form-item>

        <a-form-item :label="t('dayparting.fields.campaign')" name="campaign_id">
          <a-select
            v-model:value="formState.campaign_id"
            :options="campaignOptions"
            :loading="loadingCampaigns"
            :disabled="isEditMode"
            show-search
            option-filter-prop="label"
          />
        </a-form-item>
      </div>

      <div class="form-grid-3">
        <a-form-item :label="t('dayparting.fields.timezone')" name="timezone">
          <a-select v-model:value="formState.timezone" :options="timezoneOptions" />
        </a-form-item>

        <a-form-item :label="t('dayparting.fields.mode')" name="mode">
          <a-select
            v-model:value="formState.mode"
            :options="modeOptions"
            :disabled="isEditMode"
          />
        </a-form-item>

        <a-form-item
          v-if="formState.mode === 'budget_pacing'"
          :label="t('dayparting.fields.baseDailyBudget')"
          name="base_daily_budget"
        >
          <a-input-number
            v-model:value="formState.base_daily_budget"
            :min="1"
            :step="10"
            :precision="2"
            :prefix="currencySymbol"
            :addon-after="activeCurrency"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item v-else :label="t('dayparting.fields.isEnabled')">
          <a-switch v-model:checked="formState.is_enabled" />
        </a-form-item>
      </div>

      <div v-if="formState.mode === 'budget_pacing'" class="enabled-inline-row">
        <span class="enabled-label">{{ t('dayparting.fields.isEnabled') }}:</span>
        <a-switch v-model:checked="formState.is_enabled" />
      </div>

      <a-alert
        v-if="modeDescription"
        type="info"
        show-icon
        class="mode-alert"
        :message="modeDescription"
      />

      <div class="matrix-wrapper">
        <DaypartingMatrixEditor v-model:value="formState.hourly_matrix" />
      </div>
    </a-form>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.cancel') }}</a-button>
        <a-button
          v-permission="'automation.dayparting.manage'"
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

.enabled-inline-row {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}

.enabled-label {
  font-size: 13px;
  color: var(--text-primary);
}

.mode-alert {
  margin-bottom: 14px;
}

.matrix-wrapper {
  padding: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 720px) {
  .form-grid-2,
  .form-grid-3 {
    grid-template-columns: 1fr;
  }
}
</style>
