<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import { cloneCampaign } from '@/api/ads';
import { extractApiError } from '@/api/http';
import type { AdAccountItem } from '@/types/phase1';
import type { AdCampaignItem, CampaignClonePayload } from '@/types/phase2';
import { getCurrencySymbol } from '@/utils/decimal';

const props = withDefaults(
  defineProps<{
    open: boolean;
    campaign: AdCampaignItem | null;
    adAccounts: AdAccountItem[];
    mockFault?: string;
  }>(),
  {
    mockFault: undefined,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  cloned: [campaign: AdCampaignItem];
}>();

const { t } = useI18n();
const cloning = ref(false);
const formRef = ref<FormInstance>();

const formState = reactive<{
  target_ad_account_id: number | undefined;
  name: string;
  status: string;
  include_ad_groups: boolean;
  include_items: boolean;
  include_keywords: boolean;
  include_negative_keywords: boolean;
  daily_budget: number | null;
  total_budget: number | null;
  start_date: string;
  end_date: string | undefined;
}>({
  target_ad_account_id: undefined,
  name: '',
  status: 'paused',
  include_ad_groups: true,
  include_items: true,
  include_keywords: true,
  include_negative_keywords: true,
  daily_budget: null,
  total_budget: null,
  start_date: '',
  end_date: undefined,
});

const accountOptions = computed(() =>
  props.adAccounts.map((acc) => ({
    value: acc.id,
    label: `${acc.name} (${acc.external_id} · ${acc.marketplace} · ${acc.currency})`,
  })),
);

const targetCurrency = computed<string>(() => {
  const target = props.adAccounts.find((a) => a.id === formState.target_ad_account_id);
  return target?.currency || props.campaign?.currency || 'USD';
});

const currencySymbol = computed(() => getCurrencySymbol(targetCurrency.value));

const statusOptions = computed(() => [
  { value: 'paused', label: t('ads.common.statuses.paused') },
  { value: 'enabled', label: t('ads.common.statuses.enabled') },
  { value: 'scheduled', label: t('ads.common.statuses.scheduled') },
]);

const formRules = computed<Record<string, Rule[]>>(() => ({
  target_ad_account_id: [
    { required: true, message: t('ads.campaigns.targetAccount'), trigger: 'change' },
  ],
  name: [{ required: true, message: t('ads.campaigns.namePlaceholder'), trigger: 'blur' }],
}));

watch(
  [() => props.open, () => props.campaign],
  ([isOpen, cmp]) => {
    if (!isOpen || !cmp) {
      return;
    }
    formState.target_ad_account_id = cmp.ad_account_id;
    formState.name = `${cmp.name} (Copy)`;
    formState.status = 'paused';
    formState.include_ad_groups = true;
    formState.include_items = true;
    formState.include_keywords = true;
    formState.include_negative_keywords = true;
    formState.daily_budget = Number(cmp.daily_budget);
    formState.total_budget = cmp.total_budget !== null ? Number(cmp.total_budget) : null;
    formState.start_date = cmp.start_date || '';
    formState.end_date = cmp.end_date || undefined;
    formRef.value?.clearValidate();
  },
  { immediate: true },
);

watch(
  () => formState.include_ad_groups,
  (included) => {
    if (!included) {
      formState.include_items = false;
      formState.include_keywords = false;
    }
  },
);

async function handleClone(): Promise<void> {
  if (!props.campaign || cloning.value) {
    return;
  }
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }
  if (!formState.target_ad_account_id) {
    return;
  }

  cloning.value = true;
  try {
    const payload: CampaignClonePayload = {
      target_ad_account_id: formState.target_ad_account_id,
      name: formState.name.trim(),
      status: formState.status,
      include_ad_groups: formState.include_ad_groups,
      include_items: formState.include_ad_groups && formState.include_items,
      include_keywords: formState.include_ad_groups && formState.include_keywords,
      include_negative_keywords: formState.include_negative_keywords,
      ...(formState.daily_budget !== null ? { daily_budget: formState.daily_budget } : {}),
      ...(formState.total_budget !== null ? { total_budget: formState.total_budget } : {}),
      ...(formState.start_date ? { start_date: formState.start_date } : {}),
      end_date: formState.end_date || null,
    };

    const cloned = await cloneCampaign(
      props.campaign.id,
      payload,
      props.mockFault ? { mockFault: props.mockFault } : undefined,
    );
    emit('cloned', cloned);
    message.success(t('common.createSuccess'));
    emit('update:open', false);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    cloning.value = false;
  }
}
</script>

<template>
  <a-drawer
    :open="open"
    :title="t('ads.campaigns.cloneTitle')"
    :width="560"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <a-form v-if="campaign" ref="formRef" layout="vertical" :model="formState" :rules="formRules">
      <div class="source-summary-card">
        <span class="source-label">{{ t('ads.common.campaign') }}</span>
        <span class="source-name">{{ campaign.name }}</span>
        <span class="source-meta mono-text">{{ campaign.external_id }}</span>
      </div>

      <a-form-item :label="t('ads.campaigns.targetAccount')" name="target_ad_account_id">
        <a-select
          v-model:value="formState.target_ad_account_id"
          :options="accountOptions"
          show-search
          option-filter-prop="label"
        />
      </a-form-item>

      <a-form-item :label="t('ads.campaigns.cloneName')" name="name">
        <a-input
          v-model:value="formState.name"
          :placeholder="t('ads.campaigns.namePlaceholder')"
        />
      </a-form-item>

      <div class="form-grid-3">
        <a-form-item :label="t('ads.common.status')" name="status">
          <a-select v-model:value="formState.status" :options="statusOptions" />
        </a-form-item>

        <a-form-item :label="t('ads.campaigns.dailyBudget')">
          <a-input-number
            v-model:value="formState.daily_budget"
            :min="1"
            :precision="2"
            :prefix="currencySymbol"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item :label="t('ads.campaigns.totalBudget')">
          <a-input-number
            v-model:value="formState.total_budget"
            :min="1"
            :precision="2"
            :prefix="currencySymbol"
            class="full-width-num tabular-nums"
          />
        </a-form-item>
      </div>

      <div class="form-grid-2">
        <a-form-item :label="t('ads.campaigns.startDate')">
          <a-date-picker
            v-model:value="formState.start_date"
            value-format="YYYY-MM-DD"
            class="full-width"
          />
        </a-form-item>

        <a-form-item :label="t('ads.campaigns.endDate')">
          <a-date-picker
            v-model:value="formState.end_date"
            value-format="YYYY-MM-DD"
            allow-clear
            class="full-width"
          />
        </a-form-item>
      </div>

      <div class="clone-toggles-card">
        <div class="toggle-row">
          <span>{{ t('ads.campaigns.includeAdGroups') }}</span>
          <a-switch v-model:checked="formState.include_ad_groups" />
        </div>
        <div class="toggle-row">
          <span>{{ t('ads.campaigns.includeItems') }}</span>
          <a-switch
            v-model:checked="formState.include_items"
            :disabled="!formState.include_ad_groups"
          />
        </div>
        <div class="toggle-row">
          <span>{{ t('ads.campaigns.includeKeywords') }}</span>
          <a-switch
            v-model:checked="formState.include_keywords"
            :disabled="!formState.include_ad_groups"
          />
        </div>
        <div class="toggle-row">
          <span>{{ t('ads.campaigns.includeNegativeKeywords') }}</span>
          <a-switch v-model:checked="formState.include_negative_keywords" />
        </div>
      </div>
    </a-form>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.cancel') }}</a-button>
        <a-button
          v-permission="'ads.campaigns.manage'"
          type="primary"
          :loading="cloning"
          @click="handleClone"
        >
          {{ t('ads.campaigns.clone') }}
        </a-button>
      </div>
    </template>
  </a-drawer>
</template>

<style scoped>
.source-summary-card {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 10px 12px;
  margin-bottom: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.source-label {
  font-size: 11px;
  color: var(--text-muted);
}

.source-name {
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary);
}

.source-meta {
  font-size: 11px;
  color: var(--text-secondary);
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

.clone-toggles-card {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.toggle-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 13px;
  color: var(--text-primary);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
