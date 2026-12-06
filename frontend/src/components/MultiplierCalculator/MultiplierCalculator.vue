<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  DesktopOutlined,
  MobileOutlined,
  TabletOutlined,
  WarningOutlined,
} from '@ant-design/icons-vue';
import {
  WALMART_DEVICES,
  WALMART_PLACEMENTS,
  type DeviceType,
  type MultiplierMatrixResult,
  type PlacementMultipliers,
  type PlacementType,
  type PlatformMultipliers,
} from '@/types/phase2';
import {
  computeMultiplierMatrixClient,
  divideBigIntHalfUp,
  formatCurrency,
  formatScaledInt,
  parseDecimalToScaledInt,
  toFixedDecimal,
} from '@/utils/decimal';

const props = withDefaults(
  defineProps<{
    baseBid?: string | number;
    placementMultipliers?: PlacementMultipliers;
    platformMultipliers?: PlatformMultipliers;
    currency?: string;
    warnThreshold?: number;
    minBid?: number;
    readonly?: boolean;
    showBaseBidInput?: boolean;
  }>(),
  {
    baseBid: '1.50',
    placementMultipliers: () => ({}),
    platformMultipliers: () => ({}),
    currency: 'USD',
    warnThreshold: 2.5,
    minBid: undefined,
    readonly: false,
    showBaseBidInput: true,
  },
);

const emit = defineEmits<{
  'update:baseBid': [value: string];
  'update:placementMultipliers': [value: PlacementMultipliers];
  'update:platformMultipliers': [value: PlatformMultipliers];
  change: [result: MultiplierMatrixResult];
}>();

const { t } = useI18n();

const localBaseBid = ref<number>(1.5);
const localPlacements = reactive<Record<PlacementType, number>>({
  search_ingrid: 0,
  buy_box: 0,
  item_page: 0,
  home_page: 0,
  search_carousel: 0,
});
const localDevices = reactive<Record<DeviceType, number>>({
  desktop: 0,
  mobile: 0,
  app: 0,
});

function toSafeNumber(val: string | number | undefined, fallback = 0): number {
  if (val === undefined || val === null || val === '') {
    return fallback;
  }
  const num = Number(val);
  return Number.isFinite(num) ? num : fallback;
}

watch(
  () => props.baseBid,
  (next) => {
    const parsed = toSafeNumber(next, 1.5);
    if (Math.abs(parsed - localBaseBid.value) > 1e-6) {
      localBaseBid.value = Math.max(0, parsed);
    }
  },
  { immediate: true },
);

watch(
  () => props.placementMultipliers,
  (next) => {
    const src = next ?? {};
    for (const key of WALMART_PLACEMENTS) {
      const parsed = Math.min(900, Math.max(0, toSafeNumber(src[key], 0)));
      if (Math.abs(parsed - localPlacements[key]) > 1e-6) {
        localPlacements[key] = parsed;
      }
    }
  },
  { immediate: true, deep: true },
);

watch(
  () => props.platformMultipliers,
  (next) => {
    const src = next ?? {};
    for (const key of WALMART_DEVICES) {
      const parsed = Math.min(900, Math.max(0, toSafeNumber(src[key], 0)));
      if (Math.abs(parsed - localDevices[key]) > 1e-6) {
        localDevices[key] = parsed;
      }
    }
  },
  { immediate: true, deep: true },
);

const matrixResult = computed<MultiplierMatrixResult>(() =>
  computeMultiplierMatrixClient(
    localBaseBid.value,
    localPlacements,
    localDevices,
    props.warnThreshold,
  ),
);

watch(
  matrixResult,
  (next) => {
    emit('change', next);
  },
  { immediate: true },
);

function buildPlacementPayload(): PlacementMultipliers {
  const payload: PlacementMultipliers = {};
  for (const key of WALMART_PLACEMENTS) {
    payload[key] = toFixedDecimal(localPlacements[key], 2);
  }
  return payload;
}

function buildDevicePayload(): PlatformMultipliers {
  const payload: PlatformMultipliers = {};
  for (const key of WALMART_DEVICES) {
    payload[key] = toFixedDecimal(localDevices[key], 2);
  }
  return payload;
}

function handleBaseBidChange(val: string | number | null): void {
  const numeric = Math.max(0, toSafeNumber(val ?? 0, 0));
  localBaseBid.value = numeric;
  emit('update:baseBid', toFixedDecimal(numeric, 4));
}

function handlePlacementChange(key: PlacementType, val: string | number | null): void {
  const numeric = Math.min(900, Math.max(0, toSafeNumber(val ?? 0, 0)));
  localPlacements[key] = numeric;
  emit('update:placementMultipliers', buildPlacementPayload());
}

function handleDeviceChange(key: DeviceType, val: string | number | null): void {
  const numeric = Math.min(900, Math.max(0, toSafeNumber(val ?? 0, 0)));
  localDevices[key] = numeric;
  emit('update:platformMultipliers', buildDevicePayload());
}

function computeCellFactor(placement: PlacementType, device: DeviceType): string {
  const pPct = parseDecimalToScaledInt(localPlacements[placement], 4) ?? 0n;
  const dPct = parseDecimalToScaledInt(localDevices[device], 4) ?? 0n;
  const pFactor6 = 1_000_000n + pPct;
  const dFactor6 = 1_000_000n + dPct;
  const combined4 = divideBigIntHalfUp(pFactor6 * dFactor6, 100_000_000n);
  return formatScaledInt(combined4, 2, false);
}

function isMaxCell(placement: PlacementType, device: DeviceType): boolean {
  return (
    matrixResult.value.max_placement === placement &&
    matrixResult.value.max_device === device
  );
}

function cellExceedsWarning(placement: PlacementType, device: DeviceType): boolean {
  const pPct = parseDecimalToScaledInt(localPlacements[placement], 4) ?? 0n;
  const dPct = parseDecimalToScaledInt(localDevices[device], 4) ?? 0n;
  const factor4 = divideBigIntHalfUp((1_000_000n + pPct) * (1_000_000n + dPct), 100_000_000n);
  const warn4 = parseDecimalToScaledInt(props.warnThreshold, 4) ?? 25000n;
  return factor4 >= warn4;
}

const formattedBaseBid = computed(() =>
  formatCurrency(matrixResult.value.base_bid, props.currency, 4),
);
const formattedMaxBid = computed(() =>
  formatCurrency(matrixResult.value.max_effective_bid, props.currency, 4),
);
const formattedWarnThreshold = computed(() =>
  toFixedDecimal(props.warnThreshold, 2),
);
const formattedMinBidHint = computed(() =>
  props.minBid !== undefined
    ? formatCurrency(props.minBid, props.currency, 2)
    : null,
);
</script>

<template>
  <div class="multiplier-calculator">
    <div class="calc-header">
      <div>
        <h3 class="calc-title">{{ t('ads.multiplier.title') }}</h3>
        <p class="calc-subtitle">{{ t('ads.multiplier.subtitle') }}</p>
      </div>
    </div>

    <div class="summary-strip">
      <div class="summary-card">
        <span class="summary-label">{{ t('ads.multiplier.baseBid') }}</span>
        <div v-if="showBaseBidInput && !readonly" class="base-bid-input-wrap">
          <a-input-number
            :value="localBaseBid"
            size="small"
            :min="0.01"
            :max="10000"
            :step="0.1"
            :precision="2"
            class="base-bid-input tabular-nums"
            @update:value="handleBaseBidChange"
          />
        </div>
        <span v-else class="summary-value tabular-nums">{{ formattedBaseBid }}</span>
        <span v-if="formattedMinBidHint" class="summary-hint">
          {{ t('ads.multiplier.minBidHint', { minBid: formattedMinBidHint }) }}
        </span>
      </div>

      <div class="summary-card" :class="matrixResult.exceeds_warning ? 'is-danger' : 'is-highlight'">
        <span class="summary-label">{{ t('ads.multiplier.maxEffectiveBid') }}</span>
        <span class="summary-value summary-value-lg tabular-nums">{{ formattedMaxBid }}</span>
      </div>

      <div class="summary-card">
        <span class="summary-label">{{ t('ads.multiplier.multiplierFactor') }}</span>
        <span
          class="summary-value tabular-nums"
          :class="{ 'text-danger': matrixResult.exceeds_warning }"
        >
          {{ matrixResult.multiplier_factor }}x
        </span>
      </div>

      <div class="summary-card">
        <span class="summary-label">{{ t('ads.multiplier.increasePct') }}</span>
        <span class="summary-value tabular-nums">+{{ matrixResult.increase_pct }}%</span>
      </div>

      <div class="summary-card">
        <span class="summary-label">{{ t('ads.multiplier.warnThreshold') }}</span>
        <span class="summary-value tabular-nums">{{ formattedWarnThreshold }}x</span>
      </div>
    </div>

    <a-alert
      v-if="matrixResult.exceeds_warning"
      type="error"
      show-icon
      class="redline-alert"
      :message="
        t('ads.multiplier.warningBannerTitle', {
          factor: matrixResult.multiplier_factor,
          threshold: formattedWarnThreshold,
        })
      "
      :description="
        t('ads.multiplier.warningBannerDesc', {
          maxBid: formattedMaxBid,
          pct: `${matrixResult.increase_pct}%`,
        })
      "
    >
      <template #icon>
        <WarningOutlined />
      </template>
    </a-alert>

    <div class="inputs-grid">
      <div class="input-panel">
        <div class="panel-title">{{ t('ads.multiplier.placementSection') }}</div>
        <div class="input-rows">
          <div v-for="placement in WALMART_PLACEMENTS" :key="placement" class="input-row">
            <span class="input-label">{{ t(`ads.multiplier.placements.${placement}`) }}</span>
            <a-input-number
              :value="localPlacements[placement]"
              size="small"
              :min="0"
              :max="900"
              :step="5"
              :precision="2"
              :disabled="readonly"
              addon-after="%"
              class="pct-input tabular-nums"
              @update:value="(val: string | number | null) => handlePlacementChange(placement, val)"
            />
          </div>
        </div>
      </div>

      <div class="input-panel">
        <div class="panel-title">{{ t('ads.multiplier.deviceSection') }}</div>
        <div class="input-rows">
          <div v-for="device in WALMART_DEVICES" :key="device" class="input-row">
            <span class="input-label device-label">
              <DesktopOutlined v-if="device === 'desktop'" />
              <MobileOutlined v-else-if="device === 'mobile'" />
              <TabletOutlined v-else />
              <span>{{ t(`ads.multiplier.devices.${device}`) }}</span>
            </span>
            <a-input-number
              :value="localDevices[device]"
              size="small"
              :min="0"
              :max="900"
              :step="5"
              :precision="2"
              :disabled="readonly"
              addon-after="%"
              class="pct-input tabular-nums"
              @update:value="(val: string | number | null) => handleDeviceChange(device, val)"
            />
          </div>
        </div>
      </div>
    </div>

    <div class="matrix-section">
      <div class="panel-title">{{ t('ads.multiplier.matrixTitle') }}</div>
      <div class="matrix-table-wrap">
        <table class="matrix-table" role="grid">
          <thead>
            <tr>
              <th class="col-placement">{{ t('ads.multiplier.placementColumn') }}</th>
              <th v-for="device in WALMART_DEVICES" :key="device" class="col-device num-col">
                <div class="th-device">
                  <span>{{ t(`ads.multiplier.devices.${device}`) }}</span>
                  <span class="th-pct tabular-nums">+{{ toFixedDecimal(localDevices[device], 0) }}%</span>
                </div>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="placement in WALMART_PLACEMENTS" :key="placement">
              <td class="cell-placement">
                <div class="placement-name">{{ t(`ads.multiplier.placements.${placement}`) }}</div>
                <div class="placement-pct tabular-nums">
                  +{{ toFixedDecimal(localPlacements[placement], 0) }}%
                </div>
              </td>
              <td
                v-for="device in WALMART_DEVICES"
                :key="device"
                class="cell-bid num-col"
                :class="{
                  'is-max-cell': isMaxCell(placement, device),
                  'is-warning-cell': cellExceedsWarning(placement, device),
                }"
              >
                <div class="bid-cell-inner">
                  <div class="bid-top-line">
                    <span v-if="isMaxCell(placement, device)" class="max-badge">
                      {{ t('ads.multiplier.maxTag') }}
                    </span>
                    <span class="bid-amount tabular-nums">
                      {{ formatCurrency(matrixResult.matrix[placement][device], currency, 4) }}
                    </span>
                  </div>
                  <span class="bid-factor tabular-nums">
                    ×{{ computeCellFactor(placement, device) }}
                  </span>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<style scoped>
.multiplier-calculator {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.calc-title {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary);
}

.calc-subtitle {
  margin: 2px 0 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.summary-strip {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(135px, 1fr));
  gap: 10px;
}

.summary-card {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.summary-card.is-highlight {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
}

.summary-card.is-danger {
  border-color: var(--status-danger);
  background-color: var(--status-danger-soft);
}

.summary-label {
  font-size: 11px;
  color: var(--text-secondary);
}

.summary-value {
  font-size: 15px;
  font-weight: 700;
  color: var(--text-primary);
}

.summary-value-lg {
  font-size: 17px;
}

.summary-hint {
  font-size: 11px;
  color: var(--text-muted);
}

.text-danger {
  color: var(--status-danger);
}

.base-bid-input-wrap {
  margin-top: 2px;
}

.base-bid-input {
  width: 100%;
}

.base-bid-input :deep(.ant-input-number-input) {
  text-align: right;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.redline-alert {
  border-radius: var(--radius-sm);
}

.inputs-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
  gap: 12px;
}

.input-panel {
  padding: 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.panel-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.input-rows {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.input-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.input-label {
  font-size: 12px;
  color: var(--text-secondary);
  min-width: 0;
}

.device-label {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.pct-input {
  width: 128px;
  flex-shrink: 0;
}

.pct-input :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.matrix-section {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.matrix-table-wrap {
  overflow-x: auto;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
}

.matrix-table {
  width: 100%;
  border-collapse: collapse;
  background-color: var(--bg-surface);
  font-size: 12px;
}

.matrix-table th,
.matrix-table td {
  padding: 8px 12px;
  border-bottom: 1px solid var(--border-subtle);
  border-right: 1px solid var(--border-subtle);
}

.matrix-table th:last-child,
.matrix-table td:last-child {
  border-right: none;
}

.matrix-table tbody tr:last-child td {
  border-bottom: none;
}

.matrix-table thead th {
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
  font-weight: 600;
}

.col-placement {
  text-align: left;
  min-width: 180px;
}

.col-device {
  min-width: 120px;
}

.th-device {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
}

.th-pct {
  padding: 0 5px;
  border-radius: 4px;
  font-size: 11px;
  background-color: var(--accent-primary-soft);
  color: var(--accent-primary);
}

.cell-placement {
  text-align: left;
}

.placement-name {
  font-weight: 500;
  color: var(--text-primary);
}

.placement-pct {
  font-size: 11px;
  color: var(--text-muted);
}

.cell-bid {
  transition: background-color 0.15s ease;
}

.cell-bid.is-warning-cell {
  background-color: var(--status-warning-soft);
}

.cell-bid.is-max-cell {
  background-color: var(--accent-primary-soft);
  box-shadow: inset 0 0 0 1.5px var(--accent-primary);
}

.cell-bid.is-max-cell.is-warning-cell {
  background-color: var(--status-danger-soft);
  box-shadow: inset 0 0 0 1.5px var(--status-danger);
}

.bid-cell-inner {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
}

.bid-top-line {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.max-badge {
  font-size: 10px;
  font-weight: 700;
  padding: 0 5px;
  border-radius: 4px;
  background-color: var(--accent-primary);
  color: #ffffff;
}

.cell-bid.is-warning-cell .max-badge {
  background-color: var(--status-danger);
}

.bid-amount {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.bid-factor {
  font-size: 11px;
  color: var(--text-muted);
}
</style>
