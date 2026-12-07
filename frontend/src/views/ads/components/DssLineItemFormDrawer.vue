<script setup lang="ts">
import { computed, h, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Button, message, notification } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import { createDssLineItem, updateDssLineItem } from '@/api/dss';
import { extractApiError } from '@/api/http';
import type { AdCampaignItem } from '@/types/phase2';
import type { AdCreativeItem } from '@/types/phase4';
import {
  DSS_AUDIENCE_SEGMENTS,
  DSS_PLACEMENT_SLOTS,
  isApprovalInterceptedResponse,
  type ApprovalInterceptedResult,
  type DssLineItem,
  type DssLineItemCreatePayload,
  type DssLineItemUpdatePayload,
} from '@/types/phase5';
import { getCurrencySymbol } from '@/utils/decimal';

const props = withDefaults(
  defineProps<{
    open: boolean;
    lineItem?: DssLineItem | null;
    campaigns: AdCampaignItem[];
    creatives: AdCreativeItem[];
    defaultCampaignId?: number;
    mockFault?: string;
  }>(),
  {
    lineItem: null,
    defaultCampaignId: undefined,
    mockFault: undefined,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  saved: [lineItem: DssLineItem];
  intercepted: [result: ApprovalInterceptedResult];
}>();

const { t, te } = useI18n();
const router = useRouter();

const saving = ref(false);
const formRef = ref<FormInstance>();

const isEditMode = computed(() => props.lineItem !== null);

const formState = reactive<{
  campaign_id: number | undefined;
  creative_id: number | undefined;
  name: string;
  cpm_bid: number | null;
  budget: number | null;
  audience_segments: string[];
  placement_slots: string[];
  status: string;
}>({
  campaign_id: undefined,
  creative_id: undefined,
  name: '',
  cpm_bid: 5.0,
  budget: 500.0,
  audience_segments: [],
  placement_slots: [],
  status: 'enabled',
});

const dssCampaigns = computed<AdCampaignItem[]>(() =>
  props.campaigns.filter((c) => c.campaign_type === 'dss'),
);

const campaignOptions = computed(() => {
  const list = dssCampaigns.value.map((c) => ({
    value: c.id,
    label: `[DSS] ${c.name}${c.ad_account_name ? ` · ${c.ad_account_name}` : ''}`,
  }));
  if (
    props.lineItem &&
    props.lineItem.campaign_id &&
    !list.some((item) => item.value === props.lineItem?.campaign_id)
  ) {
    list.unshift({
      value: props.lineItem.campaign_id,
      label: props.lineItem.campaign_name || `#${props.lineItem.campaign_id}`,
    });
  }
  return list;
});

const selectedCampaign = computed<AdCampaignItem | undefined>(() =>
  dssCampaigns.value.find((c) => c.id === formState.campaign_id),
);

const activeAdAccountId = computed<number | undefined>(
  () => selectedCampaign.value?.ad_account_id ?? props.lineItem?.ad_account_id,
);

const activeCurrency = computed<string>(
  () => selectedCampaign.value?.currency || props.lineItem?.currency || 'USD',
);

const currencySymbol = computed(() => getCurrencySymbol(activeCurrency.value));

const filteredCreatives = computed<AdCreativeItem[]>(() =>
  props.creatives.filter((cr) => {
    if (cr.creative_type !== 'dss_display') {
      return false;
    }
    if (activeAdAccountId.value && cr.ad_account_id !== activeAdAccountId.value) {
      return false;
    }
    return true;
  }),
);

interface CreativeOptionItem {
  value: number;
  label: string;
  name: string;
  dimensions: string;
  reviewStatus: string;
}

const creativeOptions = computed<CreativeOptionItem[]>(() => {
  const list: CreativeOptionItem[] = filteredCreatives.value.map((cr) => {
    const w = cr.media_meta?.width;
    const h = cr.media_meta?.height;
    const dims = w && h ? `${w}×${h}` : '--';
    return {
      value: cr.id,
      label: `${cr.name} (${dims})`,
      name: cr.name,
      dimensions: dims,
      reviewStatus: cr.review_status,
    };
  });
  if (
    props.lineItem?.creative_id &&
    !list.some((opt) => opt.value === props.lineItem?.creative_id)
  ) {
    list.unshift({
      value: props.lineItem.creative_id,
      label: props.lineItem.creative_name || `#${props.lineItem.creative_id}`,
      name: props.lineItem.creative_name || `#${props.lineItem.creative_id}`,
      dimensions: '--',
      reviewStatus: props.lineItem.creative_review_status || 'draft',
    });
  }
  return list;
});

const selectedCreative = computed<CreativeOptionItem | undefined>(() =>
  creativeOptions.value.find((c) => c.value === formState.creative_id),
);

const showCreativeReviewWarning = computed<boolean>(
  () => Boolean(selectedCreative.value && selectedCreative.value.reviewStatus !== 'approved'),
);

const audienceSegmentOptions = computed(() =>
  DSS_AUDIENCE_SEGMENTS.map((seg) => ({
    value: seg,
    label: te(`dss.audienceSegments.${seg}`) ? t(`dss.audienceSegments.${seg}`) : seg,
  })),
);

const placementSlotOptions = computed(() =>
  DSS_PLACEMENT_SLOTS.map((slot) => ({
    value: slot,
    label: te(`dss.placementSlots.${slot}`) ? t(`dss.placementSlots.${slot}`) : slot,
  })),
);

const statusOptions = computed(() => [
  { value: 'enabled', label: t('ads.common.statuses.enabled') },
  { value: 'paused', label: t('ads.common.statuses.paused') },
]);

const formRules = computed<Record<string, Rule[]>>(() => ({
  campaign_id: [
    { required: true, message: t('dss.fields.campaignPlaceholder'), trigger: 'change' },
  ],
  name: [
    { required: true, whitespace: true, message: t('dss.fields.namePlaceholder'), trigger: 'blur' },
  ],
  cpm_bid: [
    {
      required: true,
      type: 'number',
      validator: async (_rule: unknown, val: unknown) => {
        const num = typeof val === 'number' ? val : Number(val);
        if (!Number.isFinite(num) || num < 2) {
          throw new Error(t('dss.validation.minCpmBid'));
        }
      },
      trigger: 'change',
    },
  ],
  budget: [
    {
      required: true,
      type: 'number',
      validator: async (_rule: unknown, val: unknown) => {
        const num = typeof val === 'number' ? val : Number(val);
        if (!Number.isFinite(num) || num < 50) {
          throw new Error(t('dss.validation.minBudget'));
        }
      },
      trigger: 'change',
    },
  ],
}));

watch(
  [() => props.open, () => props.lineItem],
  ([isOpen, item]) => {
    if (!isOpen) {
      return;
    }
    if (item) {
      formState.campaign_id = item.campaign_id;
      formState.creative_id = item.creative_id ?? undefined;
      formState.name = item.name;
      formState.cpm_bid = Number(item.cpm_bid);
      formState.budget = Number(item.budget);
      formState.audience_segments = Array.isArray(item.audience_segments)
        ? [...item.audience_segments]
        : [];
      formState.placement_slots = Array.isArray(item.placement_slots)
        ? [...item.placement_slots]
        : [];
      formState.status = item.status || 'enabled';
    } else {
      const preferredCampaign =
        props.defaultCampaignId &&
        dssCampaigns.value.some((c) => c.id === props.defaultCampaignId)
          ? props.defaultCampaignId
          : dssCampaigns.value[0]?.id;
      formState.campaign_id = preferredCampaign;
      formState.creative_id = undefined;
      formState.name = '';
      formState.cpm_bid = 5.0;
      formState.budget = 500.0;
      formState.audience_segments = [];
      formState.placement_slots = [];
      formState.status = 'enabled';
    }
    formRef.value?.clearValidate();
  },
  { immediate: true },
);

watch(
  () => formState.campaign_id,
  () => {
    if (isEditMode.value || !formState.creative_id) {
      return;
    }
    const matchingAccount = selectedCampaign.value?.ad_account_id;
    const stillValid = props.creatives.some(
      (cr) =>
        cr.id === formState.creative_id &&
        cr.creative_type === 'dss_display' &&
        (!matchingAccount || cr.ad_account_id === matchingAccount),
    );
    if (!stillValid) {
      formState.creative_id = undefined;
    }
  },
);

function reviewStatusColor(status: string): string {
  switch (status) {
    case 'approved':
      return 'success';
    case 'pending_review':
      return 'processing';
    case 'rejected':
      return 'error';
    default:
      return 'default';
  }
}

function resolveReviewLabel(status: string): string {
  const key = `creatives.statuses.${status}`;
  return te(key) ? t(key) : status;
}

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

  if (!formState.campaign_id || formState.cpm_bid === null || formState.budget === null) {
    return;
  }

  saving.value = true;
  try {
    const reqOptions = props.mockFault ? { mockFault: props.mockFault } : undefined;

    if (props.lineItem) {
      const payload: DssLineItemUpdatePayload = {
        creative_id: formState.creative_id ?? null,
        name: formState.name.trim(),
        cpm_bid: formState.cpm_bid,
        budget: formState.budget,
        audience_segments: [...formState.audience_segments],
        placement_slots: [...formState.placement_slots],
        status: formState.status,
      };
      const res = await updateDssLineItem(props.lineItem.id, payload, reqOptions);
      if (isApprovalInterceptedResponse(res)) {
        showApprovalInterceptedNotification(res);
        emit('intercepted', res);
        emit('update:open', false);
        return;
      }
      emit('saved', res);
      if (res.sync_state === 'failed') {
        message.error(res.sync_error || t('proTable.syncStates.syncErrorFallback'));
      } else {
        message.success(t('common.updateSuccess'));
        emit('update:open', false);
      }
    } else {
      const payload: DssLineItemCreatePayload = {
        ad_account_id: selectedCampaign.value?.ad_account_id,
        campaign_id: formState.campaign_id,
        creative_id: formState.creative_id ?? null,
        name: formState.name.trim(),
        billing_model: 'cpm',
        cpm_bid: formState.cpm_bid,
        budget: formState.budget,
        audience_segments: [...formState.audience_segments],
        placement_slots: [...formState.placement_slots],
        status: formState.status,
      };
      const created = await createDssLineItem(payload, reqOptions);
      emit('saved', created);
      if (created.sync_state === 'failed') {
        message.error(created.sync_error || t('proTable.syncStates.syncErrorFallback'));
      } else {
        message.success(t('common.createSuccess'));
        emit('update:open', false);
      }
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
    :title="isEditMode ? t('dss.edit') : t('dss.create')"
    :width="580"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <a-alert
      type="info"
      show-icon
      class="dss-hint-alert"
      :message="t('dss.validation.dssCampaignOnly')"
      :description="`${t('dss.billingModel.label')}: ${t('dss.billingModel.cpm')}`"
    />

    <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
      <a-form-item :label="t('dss.fields.campaign')" name="campaign_id">
        <a-select
          v-model:value="formState.campaign_id"
          :options="campaignOptions"
          :disabled="isEditMode"
          show-search
          option-filter-prop="label"
          :placeholder="t('dss.fields.campaignPlaceholder')"
        />
      </a-form-item>

      <a-form-item :label="t('dss.fields.name')" name="name">
        <a-input
          v-model:value="formState.name"
          :placeholder="t('dss.fields.namePlaceholder')"
        />
      </a-form-item>

      <div class="form-grid-3">
        <a-form-item :label="t('dss.fields.cpmBid')" name="cpm_bid">
          <a-input-number
            v-model:value="formState.cpm_bid"
            :min="2"
            :max="10000"
            :step="0.25"
            :precision="4"
            :prefix="currencySymbol"
            :addon-after="activeCurrency"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item :label="t('dss.fields.budget')" name="budget">
          <a-input-number
            v-model:value="formState.budget"
            :min="50"
            :max="10000000"
            :step="25"
            :precision="2"
            :prefix="currencySymbol"
            :addon-after="activeCurrency"
            class="full-width-num tabular-nums"
          />
        </a-form-item>

        <a-form-item :label="t('dss.fields.status')" name="status">
          <a-select v-model:value="formState.status" :options="statusOptions" />
        </a-form-item>
      </div>

      <a-form-item :label="t('dss.fields.audienceSegments')" name="audience_segments">
        <a-select
          v-model:value="formState.audience_segments"
          mode="multiple"
          :options="audienceSegmentOptions"
          allow-clear
          show-search
          option-filter-prop="label"
          :placeholder="t('dss.fields.audienceSegmentsPlaceholder')"
        />
      </a-form-item>

      <a-form-item :label="t('dss.fields.placementSlots')" name="placement_slots">
        <a-select
          v-model:value="formState.placement_slots"
          mode="multiple"
          :options="placementSlotOptions"
          allow-clear
          show-search
          option-filter-prop="label"
          :placeholder="t('dss.fields.placementSlotsPlaceholder')"
        />
      </a-form-item>

      <a-form-item
        :label="t('dss.fields.creative')"
        name="creative_id"
        :extra="t('dss.validation.dssCreativeOnly')"
      >
        <a-select
          v-model:value="formState.creative_id"
          :options="creativeOptions"
          allow-clear
          show-search
          option-filter-prop="label"
          :placeholder="t('dss.fields.creativePlaceholder')"
        >
          <template #option="{ name, dimensions, reviewStatus }">
            <div class="creative-opt-row">
              <span class="creative-opt-name">{{ name }}</span>
              <span class="creative-opt-meta">
                <a-tag class="mini-tag tabular-nums">{{ dimensions }}</a-tag>
                <a-tag :color="reviewStatusColor(reviewStatus)" class="mini-tag">
                  {{ resolveReviewLabel(reviewStatus) }}
                </a-tag>
              </span>
            </div>
          </template>
        </a-select>
      </a-form-item>

      <a-alert
        v-if="showCreativeReviewWarning"
        type="warning"
        show-icon
        :message="t('dss.validation.creativeNotApprovedWarn')"
      />
    </a-form>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.cancel') }}</a-button>
        <a-button
          v-permission="'ads.dss.manage'"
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
.dss-hint-alert {
  margin-bottom: 14px;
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

.creative-opt-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.creative-opt-name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.creative-opt-meta {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  flex-shrink: 0;
}

.mini-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 620px) {
  .form-grid-3 {
    grid-template-columns: 1fr;
  }
}
</style>
