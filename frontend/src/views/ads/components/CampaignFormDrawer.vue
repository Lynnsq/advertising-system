<script setup lang="ts">
import { computed, h, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import { createCampaign, updateCampaign } from '@/api/ads';
import { extractApiError } from '@/api/http';
import MultiplierCalculator from '@/components/MultiplierCalculator/MultiplierCalculator.vue';
import { useAppStore } from '@/stores/app';
import type { AdAccountItem } from '@/types/phase1';
import type {
  AdCampaignItem,
  CampaignCreatePayload,
  CampaignUpdatePayload,
  PlacementMultipliers,
  PlatformMultipliers,
} from '@/types/phase2';
import {
  isApprovalInterceptedResponse,
  type ApprovalInterceptedResult,
} from '@/types/phase5';
import { dayjs, isValidTimezone } from '@/utils/dayjs';
import { getCurrencySymbol } from '@/utils/decimal';

const props = withDefaults(
  defineProps<{
    open: boolean;
    campaign?: AdCampaignItem | null;
    adAccounts: AdAccountItem[];
    defaultAdAccountId?: number;
    defaultCampaignType?: string;
    defaultTargetingType?: string;
    warnThreshold?: number;
    mockFault?: string;
  }>(),
  {
    campaign: null,
    defaultAdAccountId: undefined,
    defaultCampaignType: 'sponsored_products',
    defaultTargetingType: 'manual',
    warnThreshold: 2.5,
    mockFault: undefined,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  saved: [campaign: AdCampaignItem];
  intercepted: [result: ApprovalInterceptedResult];
}>();

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();

const saving = ref(false);
const formRef = ref<FormInstance>();
const multiplierExpanded = ref<string[]>([]);

const isEditMode = computed(() => props.campaign !== null);

const formState = reactive<{
  ad_account_id: number | undefined;
  name: string;
  campaign_type: string;
  targeting_type: string;
  status: string;
  bidding_strategy: string;
  daily_budget: number | null;
  total_budget: number | null;
  budget_rollover: boolean;
  start_date: string;
  end_date: string | undefined;
  base_bid: string;
  placement_multipliers: PlacementMultipliers;
  platform_multipliers: PlatformMultipliers;
}>({
  ad_account_id: undefined,
  name: '',
  campaign_type: 'sponsored_products',
  targeting_type: 'manual',
  status: 'enabled',
  bidding_strategy: 'dynamic',
  daily_budget: 50,
  total_budget: 500,
  budget_rollover: false,
  start_date: dayjs().format('YYYY-MM-DD'),
  end_date: undefined,
  base_bid: '1.50',
  placement_multipliers: {},
  platform_multipliers: {},
});

const selectedAccount = computed<AdAccountItem | undefined>(() =>
  props.adAccounts.find((a) => a.id === formState.ad_account_id),
);

const activeCurrency = computed<string>(
  () => props.campaign?.currency || selectedAccount.value?.currency || 'USD',
);

const currencySymbol = computed(() => getCurrencySymbol(activeCurrency.value));

const accountOptions = computed(() => {
  const list = props.adAccounts.map((acc) => ({
    value: acc.id,
    label: `${acc.name} (${acc.external_id} · ${acc.marketplace} · ${acc.currency})`,
  }));
  if (
    props.campaign &&
    props.campaign.ad_account_id &&
    !list.some((item) => item.value === props.campaign?.ad_account_id)
  ) {
    list.unshift({
      value: props.campaign.ad_account_id,
      label: props.campaign.ad_account_name || `#${props.campaign.ad_account_id}`,
    });
  }
  return list;
});

const campaignTypeOptions = computed(() => [
  { value: 'sponsored_products', label: t('ads.campaigns.types.sponsored_products') },
  { value: 'sponsored_brands', label: t('ads.campaigns.types.sponsored_brands') },
  { value: 'sponsored_videos', label: t('ads.campaigns.types.sponsored_videos') },
  { value: 'dss', label: t('ads.campaigns.types.dss') },
]);

const targetingTypeOptions = computed(() => {
  if (formState.campaign_type === 'sponsored_products') {
    return [
      { value: 'auto', label: t('ads.campaigns.targetingTypes.auto') },
      { value: 'manual', label: t('ads.campaigns.targetingTypes.manual') },
    ];
  }
  if (formState.campaign_type === 'dss') {
    return [{ value: 'audience', label: t('ads.campaigns.targetingTypes.audience') }];
  }
  return [{ value: 'manual', label: t('ads.campaigns.targetingTypes.manual') }];
});

const statusOptions = computed(() => [
  { value: 'enabled', label: t('ads.common.statuses.enabled') },
  { value: 'paused', label: t('ads.common.statuses.paused') },
  { value: 'scheduled', label: t('ads.common.statuses.scheduled') },
]);

const biddingStrategyOptions = computed(() => [
  { value: 'dynamic', label: t('ads.common.biddingDynamic') },
  { value: 'fixed', label: t('ads.common.biddingFixed') },
]);

const minDailyBudget = computed<number>(() => {
  if (formState.campaign_type === 'sponsored_products') {
    return 10;
  }
  if (formState.campaign_type === 'dss') {
    return 25;
  }
  return 50;
});

const minTotalBudget = computed<number>(() => {
  if (formState.campaign_type === 'sponsored_products' || formState.campaign_type === 'dss') {
    return 50;
  }
  return 100;
});

const minDailyErrorMessage = computed<string>(() => {
  if (formState.campaign_type === 'sponsored_products') {
    return t('ads.campaigns.validation.spDailyMin');
  }
  if (formState.campaign_type === 'dss') {
    return t('ads.campaigns.validation.dssDailyMin');
  }
  return t('ads.campaigns.validation.sbDailyMin');
});

const minTotalErrorMessage = computed<string>(() => {
  if (formState.campaign_type === 'sponsored_products') {
    return t('ads.campaigns.validation.spTotalMin');
  }
  if (formState.campaign_type === 'dss') {
    return t('ads.campaigns.validation.dssTotalMin');
  }
  return t('ads.campaigns.validation.sbTotalMin');
});

const minBidReference = computed<number>(() => {
  if (formState.campaign_type === 'sponsored_brands' || formState.campaign_type === 'sponsored_videos') {
    return 0.5;
  }
  if (formState.campaign_type === 'dss') {
    return 2.0;
  }
  return formState.targeting_type === 'auto' ? 0.2 : 0.3;
});

const budgetWarnings = computed<string[]>(() => {
  const warnings: string[] = [];
  const daily = formState.daily_budget;
  const total = formState.total_budget;

  if (daily !== null && Number.isFinite(daily) && daily < minDailyBudget.value) {
    warnings.push(minDailyErrorMessage.value);
  }
  if (total !== null && Number.isFinite(total)) {
    if (total < minTotalBudget.value) {
      warnings.push(minTotalErrorMessage.value);
    }
    if (daily !== null && Number.isFinite(daily) && total < daily) {
      warnings.push(t('ads.campaigns.validation.totalGeDaily'));
    }
  }
  return warnings;
});

const formRules = computed<Record<string, Rule[]>>(() => ({
  ad_account_id: [
    { required: true, message: t('ads.common.adAccount'), trigger: 'change' },
  ],
  name: [
    { required: true, message: t('ads.campaigns.namePlaceholder'), trigger: 'blur' },
  ],
  campaign_type: [
    { required: true, message: t('ads.campaigns.campaignType'), trigger: 'change' },
  ],
  targeting_type: [
    { required: true, message: t('ads.campaigns.targetingType'), trigger: 'change' },
  ],
  start_date: [
    { required: true, message: t('ads.campaigns.startDate'), trigger: 'change' },
  ],
  daily_budget: [
    {
      required: true,
      type: 'number',
      validator: async (_rule: unknown, val: unknown) => {
        const num = typeof val === 'number' ? val : Number(val);
        if (!Number.isFinite(num) || num < minDailyBudget.value) {
          throw new Error(minDailyErrorMessage.value);
        }
      },
      trigger: 'change',
    },
  ],
  total_budget: [
    {
      validator: async (_rule: unknown, val: unknown) => {
        if (val === null || val === undefined || val === '') {
          return;
        }
        const num = Number(val);
        if (!Number.isFinite(num) || num < minTotalBudget.value) {
          throw new Error(minTotalErrorMessage.value);
        }
        if (
          formState.daily_budget !== null &&
          Number.isFinite(formState.daily_budget) &&
          num < formState.daily_budget
        ) {
          throw new Error(t('ads.campaigns.validation.totalGeDaily'));
        }
      },
      trigger: 'change',
    },
  ],
}));

function todayInAppTz(): string {
  const tz = isValidTimezone(appStore.timezone) ? appStore.timezone : 'America/Los_Angeles';
  return dayjs().tz(tz).format('YYYY-MM-DD');
}

watch(
  [() => props.open, () => props.campaign],
  ([isOpen, cmp]) => {
    if (!isOpen) {
      return;
    }
    if (cmp) {
      const extra = cmp.extra_attributes ?? {};
      formState.ad_account_id = cmp.ad_account_id;
      formState.name = cmp.name;
      formState.campaign_type = cmp.campaign_type;
      formState.targeting_type = cmp.targeting_type;
      formState.status = cmp.status;
      formState.bidding_strategy = String(cmp.bidding_strategy ?? extra.bidding_strategy ?? 'dynamic');
      formState.daily_budget = Number(cmp.daily_budget);
      formState.total_budget = cmp.total_budget !== null ? Number(cmp.total_budget) : null;
      formState.budget_rollover = Boolean(cmp.budget_rollover);
      formState.start_date = cmp.start_date || todayInAppTz();
      formState.end_date = cmp.end_date || undefined;
      formState.base_bid = String(extra.base_bid ?? '1.50');
      formState.placement_multipliers = {
        ...(cmp.placement_multipliers ?? extra.placement_multipliers ?? {}),
      };
      formState.platform_multipliers = {
        ...(cmp.platform_multipliers ?? extra.platform_multipliers ?? {}),
      };
    } else {
      const initType = props.defaultCampaignType || 'sponsored_products';
      const initTargeting =
        initType === 'dss'
          ? 'audience'
          : props.defaultTargetingType && props.defaultTargetingType !== 'audience'
            ? props.defaultTargetingType
            : 'manual';
      formState.ad_account_id = props.defaultAdAccountId ?? props.adAccounts[0]?.id;
      formState.name = '';
      formState.campaign_type = initType;
      formState.targeting_type = initTargeting;
      formState.status = 'enabled';
      formState.bidding_strategy = initType === 'dss' ? 'fixed' : 'dynamic';
      formState.daily_budget = initType === 'dss' ? 100 : 50;
      formState.total_budget = initType === 'dss' ? 1000 : 500;
      formState.budget_rollover = false;
      formState.start_date = todayInAppTz();
      formState.end_date = undefined;
      formState.base_bid = '1.50';
      formState.placement_multipliers = {};
      formState.platform_multipliers = {};
    }
    multiplierExpanded.value = [];
    formRef.value?.clearValidate();
  },
  { immediate: true },
);

watch(
  () => formState.campaign_type,
  (nextType) => {
    if (isEditMode.value) {
      return;
    }
    if (nextType === 'dss') {
      formState.targeting_type = 'audience';
    } else if (nextType !== 'sponsored_products') {
      formState.targeting_type = 'manual';
    } else if (formState.targeting_type === 'audience') {
      formState.targeting_type = 'manual';
    }
  },
);

function showApprovalInterceptedNotification(result: ApprovalInterceptedResult): void {
  notification.warning({
    message: t('approvals.messages.interceptedTitle'),
    description: t('approvals.messages.interceptedDesc', {
      id: result.approval_request.id,
    }),
    duration: 6,
    btn: () =>
      h(
        Button,
        {
          type: 'link',
          size: 'small',
          onClick: () => {
            void router.push('/approvals/requests');
          },
        },
        () => t('approvals.messages.interceptedActionLink'),
      ),
  });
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

  if (!formState.ad_account_id || formState.daily_budget === null) {
    return;
  }

  saving.value = true;
  try {
    const reqOptions = props.mockFault ? { mockFault: props.mockFault } : undefined;
    const isDss = formState.campaign_type === 'dss';
    const extraAttrs = isDss
      ? {
          ...(props.campaign?.extra_attributes ?? {}),
          bidding_strategy: formState.bidding_strategy,
        }
      : {
          ...(props.campaign?.extra_attributes ?? {}),
          base_bid: formState.base_bid,
          bidding_strategy: formState.bidding_strategy,
          placement_multipliers: formState.placement_multipliers,
          platform_multipliers: formState.platform_multipliers,
        };

    let saved: AdCampaignItem;
    if (props.campaign) {
      const payload: CampaignUpdatePayload = {
        name: formState.name.trim(),
        status: formState.status,
        daily_budget: formState.daily_budget,
        total_budget: formState.total_budget,
        budget_rollover: formState.budget_rollover,
        start_date: formState.start_date,
        end_date: formState.end_date || null,
        bidding_strategy: formState.bidding_strategy,
        ...(isDss
          ? {}
          : {
              placement_multipliers: formState.placement_multipliers,
              platform_multipliers: formState.platform_multipliers,
            }),
        extra_attributes: extraAttrs,
      };
      const res = (await updateCampaign(
        props.campaign.id,
        payload,
        reqOptions,
      )) as AdCampaignItem | ApprovalInterceptedResult;
      if (isApprovalInterceptedResponse(res)) {
        showApprovalInterceptedNotification(res);
        emit('intercepted', res);
        emit('update:open', false);
        return;
      }
      saved = res;
    } else {
      const payload: CampaignCreatePayload = {
        ad_account_id: formState.ad_account_id,
        name: formState.name.trim(),
        campaign_type: formState.campaign_type,
        targeting_type: formState.targeting_type,
        status: formState.status,
        daily_budget: formState.daily_budget,
        total_budget: formState.total_budget,
        budget_rollover: formState.budget_rollover,
        start_date: formState.start_date,
        end_date: formState.end_date || null,
        bidding_strategy: formState.bidding_strategy,
        ...(isDss
          ? {}
          : {
              placement_multipliers: formState.placement_multipliers,
              platform_multipliers: formState.platform_multipliers,
            }),
        extra_attributes: extraAttrs,
      };
      saved = await createCampaign(payload, reqOptions);
    }

    emit('saved', saved);
    if (saved.sync_state === 'failed') {
      message.error(saved.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(props.campaign ? t('common.updateSuccess') : t('common.createSuccess'));
      emit('update:open', false);
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <a-drawer
    :open="open"
    :title="isEditMode ? t('ads.campaigns.edit') : t('ads.campaigns.create')"
    :width="760"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
      <a-form-item :label="t('ads.common.adAccount')" name="ad_account_id">
        <a-select
          v-model:value="formState.ad_account_id"
          :options="accountOptions"
          :disabled="isEditMode"
          show-search
          option-filter-prop="label"
        />
      </a-form-item>

      <a-form-item :label="t('ads.campaigns.name')" name="name">
        <a-input
          v-model:value="formState.name"
          :placeholder="t('ads.campaigns.namePlaceholder')"
        />
      </a-form-item>

      <div class="form-grid-3">
        <a-form-item :label="t('ads.campaigns.campaignType')" name="campaign_type">
          <a-select
            v-model:value="formState.campaign_type"
            :options="campaignTypeOptions"
            :disabled="isEditMode"
          />
        </a-form-item>

        <a-form-item :label="t('ads.campaigns.targetingType')" name="targeting_type">
          <a-select
            v-model:value="formState.targeting_type"
            :options="targetingTypeOptions"
            :disabled="isEditMode || formState.campaign_type === 'dss'"
          />
        </a-form-item>

        <a-form-item :label="t('ads.common.status')" name="status">
          <a-select v-model:value="formState.status" :options="statusOptions" />
        </a-form-item>
      </div>

      <a-alert
        v-if="formState.campaign_type === 'dss'"
        type="info"
        show-icon
        class="budget-warning-alert"
        :message="t('ads.campaigns.audienceAutoLockedHint')"
      />

      <div class="form-grid-3">
        <a-form-item :label="t('ads.campaigns.dailyBudget')" name="daily_budget">
          <a-input-number
            v-model:value="formState.daily_budget"
            :min="0"
            :step="5"
            :precision="2"
            :prefix="currencySymbol"
            :addon-after="activeCurrency"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item :label="t('ads.campaigns.totalBudget')" name="total_budget">
          <a-input-number
            v-model:value="formState.total_budget"
            :min="0"
            :step="10"
            :precision="2"
            :prefix="currencySymbol"
            :addon-after="activeCurrency"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item :label="t('ads.common.biddingStrategy')" name="bidding_strategy">
          <a-select
            v-model:value="formState.bidding_strategy"
            :options="biddingStrategyOptions"
          />
        </a-form-item>
      </div>

      <a-alert
        v-if="budgetWarnings.length > 0"
        type="warning"
        show-icon
        class="budget-warning-alert"
        :message="budgetWarnings.join(' · ')"
      />

      <div class="form-grid-3">
        <a-form-item :label="t('ads.campaigns.startDate')" name="start_date">
          <a-date-picker
            v-model:value="formState.start_date"
            value-format="YYYY-MM-DD"
            class="full-width"
          />
        </a-form-item>

        <a-form-item :label="t('ads.campaigns.endDate')" name="end_date">
          <a-date-picker
            v-model:value="formState.end_date"
            value-format="YYYY-MM-DD"
            allow-clear
            class="full-width"
          />
        </a-form-item>

        <a-form-item :label="t('ads.campaigns.budgetRollover')">
          <a-switch v-model:checked="formState.budget_rollover" />
        </a-form-item>
      </div>

      <a-collapse
        v-if="formState.campaign_type !== 'dss'"
        v-model:activeKey="multiplierExpanded"
        ghost
        class="multiplier-collapse"
      >
        <a-collapse-panel key="multipliers" :header="t('ads.multiplier.title')">
          <MultiplierCalculator
            v-model:base-bid="formState.base_bid"
            v-model:placement-multipliers="formState.placement_multipliers"
            v-model:platform-multipliers="formState.platform_multipliers"
            :currency="activeCurrency"
            :warn-threshold="warnThreshold"
            :min-bid="minBidReference"
          />
        </a-collapse-panel>
      </a-collapse>
    </a-form>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.cancel') }}</a-button>
        <a-button
          v-permission="'ads.campaigns.manage'"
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

.budget-warning-alert {
  margin-bottom: 14px;
}

.multiplier-collapse {
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
  background-color: var(--bg-surface-subtle);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 680px) {
  .form-grid-3 {
    grid-template-columns: 1fr;
  }
}
</style>
