<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  CalendarOutlined,
  FilterOutlined,
  ReloadOutlined,
} from '@ant-design/icons-vue';
import { fetchAdAccounts, fetchPlatforms, fetchStores } from '@/api/settings';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem, AdPlatformItem, StoreItem } from '@/types/phase1';
import type { AttributionWindow, DisplayCurrency } from '@/types/phase2';
import type { AnalyticsFilterParams } from '@/types/phase3';
import { dayjs } from '@/utils/dayjs';

type DatePresetKey = '7d' | '14d' | '30d' | '90d' | 'custom';

const props = withDefaults(
  defineProps<{
    modelValue: AnalyticsFilterParams;
    compare?: boolean;
    showCompare?: boolean;
    showCampaignFilters?: boolean;
    anchorDate?: string;
    loading?: boolean;
  }>(),
  {
    compare: false,
    showCompare: false,
    showCampaignFilters: false,
    anchorDate: '2026-12-06',
    loading: false,
  },
);

const emit = defineEmits<{
  'update:modelValue': [value: AnalyticsFilterParams];
  'update:compare': [value: boolean];
  change: [value: AnalyticsFilterParams];
  reset: [];
}>();

const { t } = useI18n();
const authStore = useAuthStore();

const loadingDimensions = ref(false);
const platforms = ref<AdPlatformItem[]>([]);
const stores = ref<StoreItem[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);

const defaultTenantCurrency = computed<DisplayCurrency>(() => {
  const cur = authStore.activeTenant?.default_currency?.toUpperCase();
  if (cur === 'CAD' || cur === 'MXN') {
    return cur;
  }
  return 'USD';
});

const activeAttributionWindow = computed<AttributionWindow>(
  () => props.modelValue.attribution_window ?? '14d',
);

const activeDisplayCurrency = computed<string>(
  () => props.modelValue.display_currency || defaultTenantCurrency.value,
);

const resolvedAnchorStr = computed<string>(() => {
  const candidate = props.anchorDate?.trim();
  if (candidate && dayjs.utc(candidate).isValid()) {
    return dayjs.utc(candidate).format('YYYY-MM-DD');
  }
  return '2026-12-06';
});

const activePreset = computed<DatePresetKey>(() => {
  const from = props.modelValue.date_from;
  const to = props.modelValue.date_to;
  if (!from && !to) {
    return '30d';
  }
  if (!from || !to) {
    return 'custom';
  }
  if (to !== resolvedAnchorStr.value) {
    return 'custom';
  }
  const fromParsed = dayjs.utc(from);
  const toParsed = dayjs.utc(to);
  if (!fromParsed.isValid() || !toParsed.isValid()) {
    return 'custom';
  }
  const spanDays = toParsed.diff(fromParsed, 'day') + 1;
  if (spanDays === 7) return '7d';
  if (spanDays === 14) return '14d';
  if (spanDays === 30) return '30d';
  if (spanDays === 90) return '90d';
  return 'custom';
});

const dateRangeValue = computed<[string, string] | undefined>(() => {
  const from = props.modelValue.date_from;
  const to = props.modelValue.date_to;
  if (from && to) {
    return [from, to];
  }
  return undefined;
});

const presetButtons: ReadonlyArray<{ key: Exclude<DatePresetKey, 'custom'>; days: number }> = [
  { key: '7d', days: 7 },
  { key: '14d', days: 14 },
  { key: '30d', days: 30 },
  { key: '90d', days: 90 },
];

const currencyOptions = computed(() => [
  { value: 'USD', label: t('phase2.currency.USD') },
  { value: 'CAD', label: t('phase2.currency.CAD') },
  { value: 'MXN', label: t('phase2.currency.MXN') },
]);

const accountTypeOptions = computed(() => [
  { value: '3p_seller', label: t('ads.common.accountTypes.3p_seller') },
  { value: '1p_supplier', label: t('ads.common.accountTypes.1p_supplier') },
]);

const campaignTypeOptions = computed(() => [
  { value: 'sponsored_products', label: t('ads.campaigns.types.sponsored_products') },
  { value: 'sponsored_brands', label: t('ads.campaigns.types.sponsored_brands') },
  { value: 'sponsored_videos', label: t('ads.campaigns.types.sponsored_videos') },
  { value: 'dss', label: t('ads.campaigns.types.dss') },
]);

const targetingTypeOptions = computed(() => [
  { value: 'auto', label: t('ads.campaigns.targetingTypes.auto') },
  { value: 'manual', label: t('ads.campaigns.targetingTypes.manual') },
  { value: 'audience', label: t('ads.campaigns.targetingTypes.audience') },
]);

const platformOptions = computed(() => {
  if (platforms.value.length > 0) {
    return platforms.value.map((p) => ({
      value: p.id,
      label: p.name,
    }));
  }
  const map = new Map<number, string>();
  for (const s of stores.value) {
    if (s.platform_id) {
      map.set(s.platform_id, s.platform_name || `#${s.platform_id}`);
    }
  }
  for (const a of adAccounts.value) {
    if (a.platform_id && !map.has(a.platform_id)) {
      map.set(a.platform_id, a.platform_name || `#${a.platform_id}`);
    }
  }
  return Array.from(map.entries()).map(([value, label]) => ({ value, label }));
});

const marketplaceOptions = computed(() => {
  const set = new Set<string>();
  const pid = props.modelValue.platform_id;
  for (const s of stores.value) {
    if ((!pid || s.platform_id === pid) && s.marketplace?.trim()) {
      set.add(s.marketplace.trim());
    }
  }
  for (const a of adAccounts.value) {
    if ((!pid || a.platform_id === pid) && a.marketplace?.trim()) {
      set.add(a.marketplace.trim());
    }
  }
  return Array.from(set)
    .sort()
    .map((m) => ({ value: m, label: m }));
});

const filteredStores = computed(() =>
  stores.value.filter((s) => {
    if (props.modelValue.platform_id && s.platform_id !== props.modelValue.platform_id) {
      return false;
    }
    if (props.modelValue.marketplace && s.marketplace !== props.modelValue.marketplace) {
      return false;
    }
    if (props.modelValue.account_type && s.seller_type !== props.modelValue.account_type) {
      return false;
    }
    return true;
  }),
);

const storeOptions = computed(() =>
  filteredStores.value.map((s) => ({
    value: s.id,
    label: `${s.name} (${s.marketplace})`,
  })),
);

const filteredAdAccounts = computed(() =>
  adAccounts.value.filter((a) => {
    if (props.modelValue.platform_id && a.platform_id !== props.modelValue.platform_id) {
      return false;
    }
    if (props.modelValue.marketplace && a.marketplace !== props.modelValue.marketplace) {
      return false;
    }
    if (props.modelValue.store_id && a.store_id !== props.modelValue.store_id) {
      return false;
    }
    if (props.modelValue.account_type && a.account_type !== props.modelValue.account_type) {
      return false;
    }
    if (props.modelValue.brand && a.brand !== props.modelValue.brand) {
      return false;
    }
    if (props.modelValue.product_line && a.product_line !== props.modelValue.product_line) {
      return false;
    }
    if (props.modelValue.owner_user_id && a.owner_user_id !== props.modelValue.owner_user_id) {
      return false;
    }
    return true;
  }),
);

const adAccountOptions = computed(() =>
  filteredAdAccounts.value.map((a) => ({
    value: a.id,
    label: `${a.name} (${a.account_type === '1p_supplier' ? '1P' : '3P'} · ${a.marketplace})`,
  })),
);

const brandOptions = computed(() => {
  const set = new Set<string>();
  for (const a of adAccounts.value) {
    if (props.modelValue.platform_id && a.platform_id !== props.modelValue.platform_id) continue;
    if (props.modelValue.marketplace && a.marketplace !== props.modelValue.marketplace) continue;
    if (props.modelValue.store_id && a.store_id !== props.modelValue.store_id) continue;
    if (props.modelValue.account_type && a.account_type !== props.modelValue.account_type) continue;
    if (a.brand?.trim()) {
      set.add(a.brand.trim());
    }
  }
  return Array.from(set)
    .sort()
    .map((b) => ({ value: b, label: b }));
});

const productLineOptions = computed(() => {
  const set = new Set<string>();
  for (const a of adAccounts.value) {
    if (props.modelValue.platform_id && a.platform_id !== props.modelValue.platform_id) continue;
    if (props.modelValue.marketplace && a.marketplace !== props.modelValue.marketplace) continue;
    if (props.modelValue.store_id && a.store_id !== props.modelValue.store_id) continue;
    if (props.modelValue.account_type && a.account_type !== props.modelValue.account_type) continue;
    if (props.modelValue.brand && a.brand !== props.modelValue.brand) continue;
    if (a.product_line?.trim()) {
      set.add(a.product_line.trim());
    }
  }
  return Array.from(set)
    .sort()
    .map((pl) => ({ value: pl, label: pl }));
});

const ownerOptions = computed(() => {
  const map = new Map<number, string>();
  for (const a of adAccounts.value) {
    if (props.modelValue.platform_id && a.platform_id !== props.modelValue.platform_id) continue;
    if (props.modelValue.marketplace && a.marketplace !== props.modelValue.marketplace) continue;
    if (props.modelValue.store_id && a.store_id !== props.modelValue.store_id) continue;
    if (a.owner_user_id && a.owner_user_id > 0) {
      map.set(a.owner_user_id, a.owner_name?.trim() || `#${a.owner_user_id}`);
    }
  }
  return Array.from(map.entries())
    .sort((left, right) => left[1].localeCompare(right[1]))
    .map(([value, label]) => ({ value, label }));
});

const activeDimensionCount = computed<number>(() => {
  const keys: Array<keyof AnalyticsFilterParams> = [
    'platform_id',
    'marketplace',
    'store_id',
    'account_type',
    'ad_account_id',
    'brand',
    'product_line',
    'owner_user_id',
    'campaign_type',
    'targeting_type',
  ];
  return keys.reduce<number>((acc, k) => {
    const val = props.modelValue[k];
    return val !== undefined && val !== null && val !== '' ? acc + 1 : acc;
  }, 0);
});

async function loadDimensions(): Promise<void> {
  const requiresTenantSelection = authStore.isPlatformAdmin && !authStore.activeTenant;
  loadingDimensions.value = true;

  try {
    const [platRes, storeRes, accRes] = await Promise.allSettled([
      authStore.hasPermission('settings.platforms.view')
        ? fetchPlatforms()
        : Promise.resolve<AdPlatformItem[]>([]),
      !requiresTenantSelection && authStore.hasPermission('settings.stores.view')
        ? fetchStores({ per_page: 100 })
        : Promise.resolve({ items: [] as StoreItem[] }),
      !requiresTenantSelection && authStore.hasPermission('settings.ad_accounts.view')
        ? fetchAdAccounts({ per_page: 100 })
        : Promise.resolve({ items: [] as AdAccountItem[] }),
    ]);

    platforms.value = platRes.status === 'fulfilled' ? platRes.value : [];
    stores.value = storeRes.status === 'fulfilled' ? storeRes.value.items : [];
    adAccounts.value = accRes.status === 'fulfilled' ? accRes.value.items : [];
  } finally {
    loadingDimensions.value = false;
  }
}

function patchFilters(patch: Partial<AnalyticsFilterParams>): void {
  const next: AnalyticsFilterParams = {
    ...props.modelValue,
    ...patch,
  };
  emit('update:modelValue', next);
  emit('change', next);
}

function handlePresetClick(days: number): void {
  const anchor = dayjs.utc(resolvedAnchorStr.value);
  const dateTo = anchor.format('YYYY-MM-DD');
  const dateFrom = anchor.subtract(days - 1, 'day').format('YYYY-MM-DD');
  patchFilters({
    date_from: dateFrom,
    date_to: dateTo,
  });
}

function handleRangeChange(dates: unknown): void {
  if (Array.isArray(dates) && dates.length === 2 && typeof dates[0] === 'string' && typeof dates[1] === 'string') {
    patchFilters({
      date_from: dates[0],
      date_to: dates[1],
    });
    return;
  }
  patchFilters({
    date_from: undefined,
    date_to: undefined,
  });
}

function handleWindowChange(val: unknown): void {
  if (val === '3d' || val === '14d' || val === '30d') {
    patchFilters({ attribution_window: val });
  }
}

function handleCurrencyChange(val: unknown): void {
  if (typeof val === 'string' && val.trim() !== '') {
    patchFilters({ display_currency: val.trim().toUpperCase() });
  }
}

function handleCompareToggle(checked: boolean | string | number): void {
  emit('update:compare', Boolean(checked));
}

function handleNumericSelect(
  key: 'platform_id' | 'store_id' | 'ad_account_id' | 'owner_user_id',
  val: unknown,
): void {
  const num = typeof val === 'number' ? val : typeof val === 'string' && val !== '' ? Number(val) : undefined;
  const patch: Partial<AnalyticsFilterParams> = {
    [key]: num !== undefined && Number.isFinite(num) ? num : undefined,
  };
  if (key === 'platform_id') {
    patch.store_id = undefined;
    patch.ad_account_id = undefined;
  } else if (key === 'store_id') {
    patch.ad_account_id = undefined;
  }
  patchFilters(patch);
}

function handleStringSelect(
  key: 'marketplace' | 'account_type' | 'brand' | 'product_line' | 'campaign_type' | 'targeting_type',
  val: unknown,
): void {
  const str = typeof val === 'string' && val.trim() !== '' ? val.trim() : undefined;
  const patch: Partial<AnalyticsFilterParams> = {
    [key]: str,
  };
  if (key === 'marketplace') {
    patch.store_id = undefined;
    patch.ad_account_id = undefined;
  } else if (key === 'account_type') {
    patch.store_id = undefined;
    patch.ad_account_id = undefined;
  } else if (key === 'brand') {
    patch.product_line = undefined;
    patch.ad_account_id = undefined;
  }
  patchFilters(patch);
}

function handleReset(): void {
  const anchor = dayjs.utc(resolvedAnchorStr.value);
  const resetState: AnalyticsFilterParams = {
    date_from: anchor.subtract(29, 'day').format('YYYY-MM-DD'),
    date_to: anchor.format('YYYY-MM-DD'),
    attribution_window: '14d',
    display_currency: defaultTenantCurrency.value,
    platform_id: undefined,
    marketplace: undefined,
    store_id: undefined,
    account_type: undefined,
    ad_account_id: undefined,
    brand: undefined,
    product_line: undefined,
    owner_user_id: undefined,
    campaign_id: undefined,
    ad_group_id: undefined,
    campaign_type: undefined,
    targeting_type: undefined,
  };
  if (props.showCompare) {
    emit('update:compare', false);
  }
  emit('update:modelValue', resetState);
  emit('reset');
  emit('change', resetState);
}

onMounted(() => {
  void loadDimensions();
});

watch(
  () => authStore.contextVersion,
  () => {
    void loadDimensions();
  },
);
</script>

<template>
  <div class="b2b-card analytics-filter-bar">
    <div class="filter-primary-row">
      <div class="filter-primary-left">
        <div class="filter-item">
          <CalendarOutlined class="filter-prefix-icon" />
          <div class="preset-group" role="group" :aria-label="t('analytics.filters.dateRange')">
            <button
              v-for="preset in presetButtons"
              :key="preset.key"
              type="button"
              class="preset-btn"
              :class="{ active: activePreset === preset.key }"
              :disabled="loading"
              @click="handlePresetClick(preset.days)"
            >
              {{ t(`analytics.filters.presets.${preset.key}`) }}
            </button>
          </div>
          <a-range-picker
            :value="dateRangeValue"
            value-format="YYYY-MM-DD"
            size="small"
            allow-clear
            :disabled="loading"
            class="date-range-picker tabular-nums"
            @change="handleRangeChange"
          />
        </div>

        <div class="filter-item">
          <span class="filter-item-label">{{ t('analytics.filters.attributionWindow') }}</span>
          <a-radio-group
            :value="activeAttributionWindow"
            size="small"
            button-style="solid"
            :disabled="loading"
            @update:value="handleWindowChange"
          >
            <a-radio-button value="3d">{{ t('phase2.attribution.3d') }}</a-radio-button>
            <a-radio-button value="14d">{{ t('phase2.attribution.14d') }}</a-radio-button>
            <a-radio-button value="30d">{{ t('phase2.attribution.30d') }}</a-radio-button>
          </a-radio-group>
        </div>

        <div class="filter-item">
          <span class="filter-item-label">{{ t('analytics.filters.displayCurrency') }}</span>
          <a-select
            :value="activeDisplayCurrency"
            :options="currencyOptions"
            size="small"
            :disabled="loading"
            class="currency-select"
            @change="handleCurrencyChange"
          />
        </div>

        <div v-if="showCompare" class="filter-item">
          <span class="filter-item-label">{{ t('analytics.filters.comparePeriod') }}</span>
          <a-switch
            :checked="compare"
            size="small"
            :disabled="loading"
            @change="handleCompareToggle"
          />
        </div>
      </div>

      <div class="filter-primary-right">
        <a-tag v-if="activeDimensionCount > 0" color="blue" class="active-dim-tag tabular-nums">
          {{ t('analytics.filters.activeFilters', { count: activeDimensionCount }) }}
        </a-tag>
        <a-button size="small" :disabled="loading" @click="handleReset">
          <template #icon><ReloadOutlined /></template>
          {{ t('analytics.filters.reset') }}
        </a-button>
        <slot name="actions" />
      </div>
    </div>

    <div class="filter-dimension-row">
      <FilterOutlined class="filter-prefix-icon" />

      <a-select
        :value="modelValue.platform_id"
        :options="platformOptions"
        :placeholder="t('analytics.filters.platform')"
        :loading="loadingDimensions"
        size="small"
        allow-clear
        class="dim-select"
        @change="(val: unknown) => handleNumericSelect('platform_id', val)"
      />

      <a-select
        :value="modelValue.marketplace"
        :options="marketplaceOptions"
        :placeholder="t('analytics.filters.marketplace')"
        size="small"
        allow-clear
        class="dim-select-sm"
        @change="(val: unknown) => handleStringSelect('marketplace', val)"
      />

      <a-select
        :value="modelValue.store_id"
        :options="storeOptions"
        :placeholder="t('analytics.filters.store')"
        :loading="loadingDimensions"
        size="small"
        allow-clear
        show-search
        option-filter-prop="label"
        class="dim-select-lg"
        @change="(val: unknown) => handleNumericSelect('store_id', val)"
      />

      <a-select
        :value="modelValue.account_type"
        :options="accountTypeOptions"
        :placeholder="t('analytics.filters.accountType')"
        size="small"
        allow-clear
        class="dim-select"
        @change="(val: unknown) => handleStringSelect('account_type', val)"
      />

      <a-select
        :value="modelValue.ad_account_id"
        :options="adAccountOptions"
        :placeholder="t('analytics.filters.adAccount')"
        :loading="loadingDimensions"
        size="small"
        allow-clear
        show-search
        option-filter-prop="label"
        class="dim-select-lg"
        @change="(val: unknown) => handleNumericSelect('ad_account_id', val)"
      />

      <a-select
        :value="modelValue.brand"
        :options="brandOptions"
        :placeholder="t('analytics.filters.brand')"
        size="small"
        allow-clear
        show-search
        option-filter-prop="label"
        class="dim-select"
        @change="(val: unknown) => handleStringSelect('brand', val)"
      />

      <a-select
        :value="modelValue.product_line"
        :options="productLineOptions"
        :placeholder="t('analytics.filters.productLine')"
        size="small"
        allow-clear
        show-search
        option-filter-prop="label"
        class="dim-select"
        @change="(val: unknown) => handleStringSelect('product_line', val)"
      />

      <a-select
        :value="modelValue.owner_user_id"
        :options="ownerOptions"
        :placeholder="t('analytics.filters.owner')"
        size="small"
        allow-clear
        show-search
        option-filter-prop="label"
        class="dim-select"
        @change="(val: unknown) => handleNumericSelect('owner_user_id', val)"
      />

      <template v-if="showCampaignFilters">
        <a-select
          :value="modelValue.campaign_type"
          :options="campaignTypeOptions"
          :placeholder="t('analytics.filters.campaignType')"
          size="small"
          allow-clear
          class="dim-select-lg"
          @change="(val: unknown) => handleStringSelect('campaign_type', val)"
        />

        <a-select
          :value="modelValue.targeting_type"
          :options="targetingTypeOptions"
          :placeholder="t('analytics.filters.targetingType')"
          size="small"
          allow-clear
          class="dim-select"
          @change="(val: unknown) => handleStringSelect('targeting_type', val)"
        />
      </template>

      <div v-if="$slots.extra" class="filter-extra-slot">
        <slot name="extra" />
      </div>
    </div>
  </div>
</template>

<style scoped>
.analytics-filter-bar {
  padding: 12px 14px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.filter-primary-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.filter-primary-left {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
}

.filter-primary-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.filter-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.filter-item-label {
  font-size: 12px;
  color: var(--text-secondary);
  white-space: nowrap;
}

.filter-prefix-icon {
  color: var(--text-muted);
  font-size: 13px;
}

.preset-group {
  display: inline-flex;
  align-items: center;
  padding: 2px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  gap: 2px;
}

.preset-btn {
  border: none;
  background: transparent;
  color: var(--text-secondary);
  font-size: 12px;
  padding: 2px 8px;
  border-radius: 4px;
  cursor: pointer;
  white-space: nowrap;
  transition: all 0.15s ease;
}

.preset-btn:hover:not(:disabled) {
  color: var(--accent-primary);
}

.preset-btn.active {
  background-color: var(--accent-primary);
  color: #ffffff;
  font-weight: 600;
}

.preset-btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.date-range-picker {
  width: 224px;
}

.currency-select {
  width: 118px;
}

.active-dim-tag {
  margin: 0;
}

.filter-dimension-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px solid var(--border-subtle);
}

.dim-select-sm {
  width: 108px;
}

.dim-select {
  width: 136px;
}

.dim-select-lg {
  width: 176px;
}

.filter-extra-slot {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-left: auto;
}
</style>
