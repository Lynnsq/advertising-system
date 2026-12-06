<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import { updateCampaignMultipliers } from '@/api/ads';
import { extractApiError } from '@/api/http';
import MultiplierCalculator from '@/components/MultiplierCalculator/MultiplierCalculator.vue';
import type {
  AdCampaignItem,
  MultiplierMatrixResult,
  PlacementMultipliers,
  PlatformMultipliers,
} from '@/types/phase2';
import { formatCurrency } from '@/utils/decimal';

const props = withDefaults(
  defineProps<{
    open: boolean;
    campaign: AdCampaignItem | null;
    warnThreshold?: number;
    mockFault?: string;
  }>(),
  {
    warnThreshold: 2.5,
    mockFault: undefined,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  saved: [campaign: AdCampaignItem];
}>();

const { t } = useI18n();

const saving = ref(false);
const baseBid = ref<string>('1.50');
const placementMultipliers = ref<PlacementMultipliers>({});
const platformMultipliers = ref<PlatformMultipliers>({});
const biddingStrategy = ref<string>('dynamic');
const latestMatrix = ref<MultiplierMatrixResult | null>(null);

const biddingStrategyOptions = computed(() => [
  { value: 'dynamic', label: t('ads.common.biddingDynamic') },
  { value: 'fixed', label: t('ads.common.biddingFixed') },
]);

const minBidReference = computed<number>(() => {
  const cType = props.campaign?.campaign_type;
  const tType = props.campaign?.targeting_type;
  if (cType === 'sponsored_brands' || cType === 'sponsored_videos') {
    return 0.5;
  }
  if (cType === 'sponsored_products' && tType === 'auto') {
    return 0.2;
  }
  return 0.3;
});

watch(
  [() => props.open, () => props.campaign],
  ([isOpen, cmp]) => {
    if (!isOpen || !cmp) {
      return;
    }
    const extra = cmp.extra_attributes ?? {};
    baseBid.value = String(extra.base_bid ?? '1.50');
    placementMultipliers.value = {
      ...(cmp.placement_multipliers ?? extra.placement_multipliers ?? {}),
    };
    platformMultipliers.value = {
      ...(cmp.platform_multipliers ?? extra.platform_multipliers ?? {}),
    };
    biddingStrategy.value = String(cmp.bidding_strategy ?? extra.bidding_strategy ?? 'dynamic');
  },
  { immediate: true },
);

function handleMatrixChange(result: MultiplierMatrixResult): void {
  latestMatrix.value = result;
}

async function handleSave(): Promise<void> {
  if (!props.campaign || saving.value) {
    return;
  }

  saving.value = true;
  try {
    const updated = await updateCampaignMultipliers(
      props.campaign.id,
      {
        base_bid: baseBid.value,
        placement_multipliers: placementMultipliers.value,
        platform_multipliers: platformMultipliers.value,
        bidding_strategy: biddingStrategy.value,
        warn_threshold: props.warnThreshold,
      },
      props.mockFault ? { mockFault: props.mockFault } : undefined,
    );

    emit('saved', updated);
    if (updated.sync_state === 'failed') {
      message.error(updated.sync_error || t('proTable.syncStates.syncErrorFallback'));
    } else {
      message.success(t('common.saveSuccess'));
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
    :title="t('ads.campaigns.multipliersDrawerTitle')"
    :width="820"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <div v-if="campaign" class="multiplier-drawer-body">
      <div class="campaign-meta-strip">
        <div class="meta-item">
          <span class="meta-label">{{ t('ads.campaigns.name') }}</span>
          <span class="meta-value">{{ campaign.name }}</span>
        </div>
        <div class="meta-item">
          <span class="meta-label">{{ t('ads.campaigns.campaignType') }}</span>
          <a-tag color="blue">
            {{ t(`ads.campaigns.types.${campaign.campaign_type}`) }}
          </a-tag>
        </div>
        <div class="meta-item">
          <span class="meta-label">{{ t('ads.campaigns.dailyBudget') }}</span>
          <span class="meta-value tabular-nums">
            {{ formatCurrency(campaign.daily_budget, campaign.currency || 'USD', 2) }}
          </span>
        </div>
        <div class="meta-item strategy-select-wrap">
          <span class="meta-label">{{ t('ads.common.biddingStrategy') }}</span>
          <a-select
            v-model:value="biddingStrategy"
            :options="biddingStrategyOptions"
            size="small"
            class="strategy-select"
          />
        </div>
      </div>

      <MultiplierCalculator
        v-model:base-bid="baseBid"
        v-model:placement-multipliers="placementMultipliers"
        v-model:platform-multipliers="platformMultipliers"
        :currency="campaign.currency || 'USD'"
        :warn-threshold="warnThreshold"
        :min-bid="minBidReference"
        @change="handleMatrixChange"
      />
    </div>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.cancel') }}</a-button>
        <a-button
          v-permission="'ads.campaigns.manage'"
          type="primary"
          :loading="saving"
          @click="handleSave"
        >
          {{ t('ads.campaigns.saveMultipliers') }}
        </a-button>
      </div>
    </template>
  </a-drawer>
</template>

<style scoped>
.multiplier-drawer-body {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.campaign-meta-strip {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
  gap: 10px;
  padding: 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.meta-item {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.meta-label {
  font-size: 11px;
  color: var(--text-muted);
}

.meta-value {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.strategy-select {
  width: 100%;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
