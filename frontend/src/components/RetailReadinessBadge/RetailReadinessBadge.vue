<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  CheckCircleFilled,
  CloseCircleFilled,
  ExclamationCircleFilled,
} from '@ant-design/icons-vue';
import type {
  CatalogProductItem,
  ReadinessCheckItem,
  ReadinessLevel,
  ReadinessVerdict,
  StockStatus,
} from '@/types/phase2';

const props = withDefaults(
  defineProps<{
    product?: Partial<CatalogProductItem> | null;
    readiness?: ReadinessVerdict | null;
    retailReady?: boolean;
    searchIngridEligible?: boolean;
    hasBuyBox?: boolean;
    stockStatus?: StockStatus | string;
    organicRank?: number | null;
    categoryMatch?: boolean;
    rating?: string | number;
    reviewCount?: number;
    listingScore?: number;
    compact?: boolean;
  }>(),
  {
    product: null,
    readiness: null,
    retailReady: undefined,
    searchIngridEligible: undefined,
    hasBuyBox: undefined,
    stockStatus: undefined,
    organicRank: undefined,
    categoryMatch: undefined,
    rating: undefined,
    reviewCount: undefined,
    listingScore: undefined,
    compact: false,
  },
);

const { t } = useI18n();

const resolvedReadiness = computed<ReadinessVerdict | null>(
  () => props.readiness ?? props.product?.readiness ?? null,
);

const resolvedHasBuyBox = computed<boolean>(() => {
  if (typeof props.hasBuyBox === 'boolean') {
    return props.hasBuyBox;
  }
  if (typeof props.product?.has_buy_box === 'boolean') {
    return props.product.has_buy_box;
  }
  return Boolean(props.retailReady ?? props.product?.retail_ready);
});

const resolvedStockStatus = computed<string>(() => {
  if (props.stockStatus) {
    return props.stockStatus;
  }
  if (props.product?.stock_status) {
    return props.product.stock_status;
  }
  return resolvedHasBuyBox.value ? 'in_stock' : 'out_of_stock';
});

const resolvedOrganicRank = computed<number | null>(() => {
  if (props.organicRank !== undefined) {
    return props.organicRank;
  }
  if (props.product?.organic_rank !== undefined) {
    return props.product.organic_rank;
  }
  return null;
});

const resolvedCategoryMatch = computed<boolean>(() => {
  if (typeof props.categoryMatch === 'boolean') {
    return props.categoryMatch;
  }
  if (typeof props.product?.category_match === 'boolean') {
    return props.product.category_match;
  }
  return true;
});

const resolvedRating = computed<number>(() => {
  const raw = props.rating ?? props.product?.rating ?? 0;
  const num = Number(raw);
  return Number.isFinite(num) ? num : 0;
});

const resolvedReviewCount = computed<number>(() => {
  const raw = props.reviewCount ?? props.product?.review_count ?? 0;
  const num = Number(raw);
  return Number.isFinite(num) ? num : 0;
});

const resolvedListingScore = computed<number>(() => {
  const raw = props.listingScore ?? props.product?.listing_score ?? 0;
  const num = Number(raw);
  return Number.isFinite(num) ? num : 0;
});

const buyBoxAndStockPass = computed<boolean>(() => {
  const backendCheck = resolvedReadiness.value?.checks?.find(
    (item) => item.key === 'buy_box_and_stock',
  );
  if (backendCheck) {
    return backendCheck.passed;
  }
  return resolvedStockStatus.value === 'in_stock' && resolvedHasBuyBox.value;
});

const top128Pass = computed<boolean>(() => {
  const backendCheck = resolvedReadiness.value?.checks?.find(
    (item) => item.key === 'top_128_eligibility',
  );
  if (backendCheck) {
    return backendCheck.passed;
  }
  if (typeof props.searchIngridEligible === 'boolean') {
    return props.searchIngridEligible;
  }
  if (typeof props.product?.search_ingrid_eligible === 'boolean') {
    return props.product.search_ingrid_eligible;
  }
  return (
    resolvedOrganicRank.value !== null &&
    resolvedOrganicRank.value <= 128 &&
    resolvedCategoryMatch.value
  );
});

const qualityPass = computed<boolean>(() => {
  const backendCheck = resolvedReadiness.value?.checks?.find(
    (item) => item.key === 'retail_readiness_quality',
  );
  if (backendCheck) {
    return backendCheck.passed;
  }
  return (
    resolvedRating.value >= 3.5 &&
    resolvedReviewCount.value >= 10 &&
    resolvedListingScore.value >= 80
  );
});

const resolvedSearchIngridEligible = computed<boolean>(() => {
  if (typeof resolvedReadiness.value?.search_ingrid_eligible === 'boolean') {
    return resolvedReadiness.value.search_ingrid_eligible;
  }
  if (typeof props.searchIngridEligible === 'boolean') {
    return props.searchIngridEligible;
  }
  if (typeof props.product?.search_ingrid_eligible === 'boolean') {
    return props.product.search_ingrid_eligible;
  }
  return buyBoxAndStockPass.value && top128Pass.value;
});

const level = computed<ReadinessLevel>(() => {
  if (resolvedReadiness.value?.level) {
    return resolvedReadiness.value.level;
  }
  if (!resolvedHasBuyBox.value || resolvedStockStatus.value === 'out_of_stock') {
    return 'red';
  }
  if (!buyBoxAndStockPass.value) {
    return 'yellow';
  }
  if (
    typeof props.retailReady === 'boolean' &&
    props.product === null &&
    props.organicRank === undefined &&
    props.rating === undefined
  ) {
    return props.retailReady ? 'green' : 'yellow';
  }
  if (buyBoxAndStockPass.value && top128Pass.value && qualityPass.value) {
    return 'green';
  }
  return 'yellow';
});

const badgeLabel = computed<string>(() => {
  if (props.compact) {
    switch (level.value) {
      case 'green':
        return t('catalog.readiness.compactGreen');
      case 'yellow':
        return t('catalog.readiness.compactYellow');
      case 'red':
      default:
        return t('catalog.readiness.compactRed');
    }
  }
  switch (level.value) {
    case 'green':
      return t('catalog.readiness.green');
    case 'yellow':
      return t('catalog.readiness.yellow');
    case 'red':
    default:
      return t('catalog.readiness.red');
  }
});

interface ChecklistViewItem {
  key: string;
  passed: boolean;
  warningOnly: boolean;
  title: string;
  detail: string;
  hint?: string;
}

const checklistItems = computed<ChecklistViewItem[]>(() => {
  const stockLabel =
    resolvedStockStatus.value === 'in_stock'
      ? t('catalog.stockStatuses.in_stock')
      : resolvedStockStatus.value === 'low_stock'
        ? t('catalog.stockStatuses.low_stock')
        : t('catalog.stockStatuses.out_of_stock');

  const buyBoxLabel = resolvedHasBuyBox.value
    ? t('catalog.buyBoxOwned')
    : t('catalog.buyBoxLost');

  const rankText =
    resolvedOrganicRank.value !== null
      ? t('catalog.readiness.rankLabel', { rank: resolvedOrganicRank.value })
      : t('catalog.readiness.rankMissing');

  const backendChecks: ReadinessCheckItem[] = resolvedReadiness.value?.checks ?? [];
  const backendMsg = (key: string): string | undefined =>
    backendChecks.find((c) => c.key === key)?.message;

  return [
    {
      key: 'buy_box_and_stock',
      passed: buyBoxAndStockPass.value,
      warningOnly: false,
      title: t('catalog.readiness.checkBuyBoxAndStock'),
      detail: `${buyBoxLabel} · ${stockLabel}`,
      hint: buyBoxAndStockPass.value
        ? undefined
        : backendMsg('buy_box_and_stock') || t('catalog.readiness.failNoBuyBoxOrStock'),
    },
    {
      key: 'top_128_eligibility',
      passed: top128Pass.value,
      warningOnly: true,
      title: t('catalog.readiness.checkTop128'),
      detail: `${rankText} · ${t('catalog.categoryMatch')}: ${
        resolvedCategoryMatch.value ? t('common.yes') : t('common.no')
      }`,
      hint: top128Pass.value
        ? undefined
        : backendMsg('top_128_eligibility') || t('catalog.readiness.failNotTop128'),
    },
    {
      key: 'retail_readiness_quality',
      passed: qualityPass.value,
      warningOnly: true,
      title: t('catalog.readiness.checkQuality'),
      detail: `${t('catalog.readiness.ratingRule', {
        rating: resolvedRating.value.toFixed(2),
      })} · ${t('catalog.readiness.reviewsRule', {
        count: resolvedReviewCount.value,
      })} · ${t('catalog.readiness.listingRule', {
        score: resolvedListingScore.value,
      })}`,
      hint: qualityPass.value
        ? undefined
        : backendMsg('retail_readiness_quality') || t('catalog.readiness.failQuality'),
    },
  ];
});
</script>

<template>
  <a-popover placement="topLeft" trigger="hover" :overlay-style="{ maxWidth: '380px' }">
    <template #content>
      <div class="readiness-popover">
        <div class="popover-header">
          <span class="popover-title">{{ t('catalog.readiness.popoverTitle') }}</span>
          <span class="ingrid-pill" :class="resolvedSearchIngridEligible ? 'is-pass' : 'is-warn'">
            {{
              resolvedSearchIngridEligible
                ? t('catalog.readiness.searchIngridEligible')
                : t('catalog.readiness.searchIngridIneligible')
            }}
          </span>
        </div>

        <div class="checklist-list">
          <div v-for="item in checklistItems" :key="item.key" class="checklist-item">
            <div class="checklist-icon">
              <CheckCircleFilled v-if="item.passed" class="icon-pass" />
              <ExclamationCircleFilled v-else-if="item.warningOnly" class="icon-warn" />
              <CloseCircleFilled v-else class="icon-fail" />
            </div>
            <div class="checklist-body">
              <div class="checklist-title">{{ item.title }}</div>
              <div class="checklist-detail tabular-nums">{{ item.detail }}</div>
              <div v-if="item.hint" class="checklist-hint">{{ item.hint }}</div>
            </div>
          </div>
        </div>
      </div>
    </template>

    <div class="readiness-trigger">
      <span class="readiness-badge" :class="[`level-${level}`, { 'is-compact': compact }]">
        <span class="status-dot" />
        <span class="badge-text">{{ badgeLabel }}</span>
      </span>
      <span
        v-if="!compact && resolvedOrganicRank !== null"
        class="rank-pill tabular-nums"
        :class="top128Pass ? 'is-top128' : 'is-outside'"
      >
        #{{ resolvedOrganicRank }}
      </span>
    </div>
  </a-popover>
</template>

<style scoped>
.readiness-trigger {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  cursor: pointer;
}

.readiness-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 500;
  line-height: 1.4;
  border: 1px solid transparent;
  white-space: nowrap;
}

.readiness-badge.is-compact {
  padding: 1px 6px;
  font-size: 11px;
}

.status-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  flex-shrink: 0;
}

.readiness-badge.level-green {
  background-color: var(--status-success-soft);
  color: var(--status-success);
  border-color: var(--status-success);
}

.readiness-badge.level-green .status-dot {
  background-color: var(--status-success);
}

.readiness-badge.level-yellow {
  background-color: var(--status-warning-soft);
  color: var(--status-warning);
  border-color: var(--status-warning);
}

.readiness-badge.level-yellow .status-dot {
  background-color: var(--status-warning);
}

.readiness-badge.level-red {
  background-color: var(--status-danger-soft);
  color: var(--status-danger);
  border-color: var(--status-danger);
}

.readiness-badge.level-red .status-dot {
  background-color: var(--status-danger);
}

.rank-pill {
  padding: 1px 6px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
}

.rank-pill.is-top128 {
  color: var(--accent-primary);
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
}

.readiness-popover {
  display: flex;
  flex-direction: column;
  gap: 10px;
  color: var(--text-primary);
}

.popover-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding-bottom: 8px;
  border-bottom: 1px solid var(--border-subtle);
}

.popover-title {
  font-weight: 600;
  font-size: 13px;
  color: var(--text-primary);
}

.ingrid-pill {
  font-size: 11px;
  font-weight: 600;
  padding: 1px 7px;
  border-radius: 999px;
}

.ingrid-pill.is-pass {
  background-color: var(--status-success-soft);
  color: var(--status-success);
}

.ingrid-pill.is-warn {
  background-color: var(--status-warning-soft);
  color: var(--status-warning);
}

.checklist-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.checklist-item {
  display: flex;
  align-items: flex-start;
  gap: 8px;
}

.checklist-icon {
  margin-top: 2px;
  font-size: 14px;
  flex-shrink: 0;
}

.icon-pass {
  color: var(--status-success);
}

.icon-warn {
  color: var(--status-warning);
}

.icon-fail {
  color: var(--status-danger);
}

.checklist-body {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.checklist-title {
  font-weight: 600;
  font-size: 12px;
  color: var(--text-primary);
}

.checklist-detail {
  font-size: 12px;
  color: var(--text-secondary);
}

.checklist-hint {
  font-size: 11px;
  color: var(--status-warning);
}
</style>
