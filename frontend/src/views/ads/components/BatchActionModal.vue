<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import {
  CheckCircleOutlined,
  ExclamationCircleOutlined,
  ThunderboltOutlined,
} from '@ant-design/icons-vue';
import {
  batchAdGroups,
  batchAdItems,
  batchAdKeywords,
  batchCampaigns,
  batchNegativeKeywords,
} from '@/api/ads';
import { extractApiError } from '@/api/http';
import type {
  BatchMutationAction,
  BatchMutationPayload,
  BatchMutationResponse,
  BatchValueType,
} from '@/types/phase2';
import { getCurrencySymbol } from '@/utils/decimal';

type BatchEntityType = 'campaigns' | 'ad_groups' | 'items' | 'keywords' | 'negative_keywords';
type BatchOpCategory = 'enable' | 'pause' | 'adjust_budget' | 'adjust_bid';
type AdjustMode = 'fixed' | 'delta_percent' | 'delta_fixed';

const props = withDefaults(
  defineProps<{
    open: boolean;
    entityType: BatchEntityType;
    selectedIds: number[];
    currency?: string;
    mockFault?: string;
  }>(),
  {
    currency: 'USD',
    mockFault: undefined,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  completed: [response: BatchMutationResponse];
}>();

const { t } = useI18n();
const router = useRouter();

const submitting = ref(false);
const resultSummary = ref<BatchMutationResponse | null>(null);

const formState = reactive<{
  operation: BatchOpCategory;
  mode: AdjustMode;
  value: number | null;
  forceAsync: boolean;
}>({
  operation: 'enable',
  mode: 'delta_percent',
  value: 10,
  forceAsync: false,
});

const supportsBudgetAdjust = computed(() => props.entityType === 'campaigns');
const supportsBidAdjust = computed(
  () =>
    props.entityType === 'ad_groups' ||
    props.entityType === 'items' ||
    props.entityType === 'keywords',
);

const operationOptions = computed(() => {
  const opts: Array<{ value: BatchOpCategory; label: string }> = [
    { value: 'enable', label: t('ads.batch.enable') },
    { value: 'pause', label: t('ads.batch.pause') },
  ];
  if (supportsBudgetAdjust.value) {
    opts.push({ value: 'adjust_budget', label: t('ads.batch.adjustBudget') });
  }
  if (supportsBidAdjust.value) {
    opts.push({ value: 'adjust_bid', label: t('ads.batch.adjustBid') });
  }
  return opts;
});

const modeOptions = computed(() => [
  { value: 'fixed', label: t('ads.batch.modeSetFixed') },
  { value: 'delta_percent', label: t('ads.batch.modeAdjustPct') },
  { value: 'delta_fixed', label: t('ads.batch.modeAdjustFixed') },
]);

const needsValueInput = computed(
  () => formState.operation === 'adjust_budget' || formState.operation === 'adjust_bid',
);

const valuePrecision = computed(() => {
  if (formState.mode === 'delta_percent') {
    return 2;
  }
  return props.entityType === 'campaigns' ? 2 : 4;
});

const valueMin = computed(() => {
  if (formState.mode === 'fixed') {
    return 0.01;
  }
  if (formState.mode === 'delta_percent') {
    return -95;
  }
  return -10000;
});

const valueMax = computed(() => (formState.mode === 'delta_percent' ? 1000 : 1000000));

const willExecuteAsync = computed(() => props.selectedIds.length > 100 || formState.forceAsync);

const currencySymbol = computed(() => getCurrencySymbol(props.currency));

watch(
  () => props.open,
  (isOpen) => {
    if (isOpen) {
      resultSummary.value = null;
      formState.operation = 'enable';
      formState.mode = 'delta_percent';
      formState.value = 10;
      formState.forceAsync = props.selectedIds.length > 100;
    }
  },
);

function resolveActionAndValueType(): {
  action: BatchMutationAction;
  valueType?: BatchValueType;
} {
  if (formState.operation === 'enable') {
    return { action: 'enable' };
  }
  if (formState.operation === 'pause') {
    return { action: 'pause' };
  }
  if (formState.operation === 'adjust_budget') {
    if (formState.mode === 'fixed') {
      return { action: 'set_daily_budget', valueType: 'fixed' };
    }
    if (formState.mode === 'delta_percent') {
      return { action: 'adjust_daily_budget_pct', valueType: 'delta_percent' };
    }
    return { action: 'adjust_daily_budget_fixed', valueType: 'delta_fixed' };
  }
  if (props.entityType === 'ad_groups') {
    if (formState.mode === 'fixed') {
      return { action: 'set_default_bid', valueType: 'fixed' };
    }
    if (formState.mode === 'delta_percent') {
      return { action: 'adjust_default_bid_pct', valueType: 'delta_percent' };
    }
    return { action: 'adjust_default_bid_fixed', valueType: 'delta_fixed' };
  }
  if (formState.mode === 'fixed') {
    return { action: 'set_bid', valueType: 'fixed' };
  }
  if (formState.mode === 'delta_percent') {
    return { action: 'adjust_bid_pct', valueType: 'delta_percent' };
  }
  return { action: 'adjust_bid_fixed', valueType: 'delta_fixed' };
}

async function dispatchBatch(payload: BatchMutationPayload): Promise<BatchMutationResponse> {
  const options = props.mockFault ? { mockFault: props.mockFault } : undefined;
  switch (props.entityType) {
    case 'campaigns':
      return batchCampaigns(payload, options);
    case 'ad_groups':
      return batchAdGroups(payload, options);
    case 'items':
      return batchAdItems(payload, options);
    case 'keywords':
      return batchAdKeywords(payload, options);
    case 'negative_keywords':
      return batchNegativeKeywords(payload, options);
  }
}

async function handleExecute(): Promise<void> {
  if (submitting.value || props.selectedIds.length === 0) {
    return;
  }

  if (needsValueInput.value && (formState.value === null || !Number.isFinite(formState.value))) {
    message.warning(t('proTable.inlineEdit.invalidValue'));
    return;
  }

  const { action, valueType } = resolveActionAndValueType();
  const payload: BatchMutationPayload = {
    ids: props.selectedIds,
    action,
    ...(needsValueInput.value
      ? {
          value_type: valueType,
          value: formState.value,
        }
      : {}),
    force_async: formState.forceAsync || undefined,
  };

  submitting.value = true;
  try {
    const res = await dispatchBatch(payload);
    resultSummary.value = res;
    emit('completed', res);

    if (res.mode === 'async') {
      message.success(
        t('ads.batch.asyncNotice', {
          taskId: res.task_id ?? res.task?.id ?? '--',
          total: res.total,
        }),
      );
    } else if (res.failed > 0) {
      message.warning(
        t('ads.batch.syncNotice', {
          succeeded: res.succeeded,
          failed: res.failed,
        }),
      );
    } else {
      message.success(
        t('ads.batch.syncNotice', {
          succeeded: res.succeeded,
          failed: res.failed,
        }),
      );
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    submitting.value = false;
  }
}

function handleClose(): void {
  emit('update:open', false);
}

function goToTasks(): void {
  emit('update:open', false);
  void router.push('/tasks');
}
</script>

<template>
  <a-modal
    :open="open"
    :title="t('ads.batch.title')"
    :width="520"
    :destroy-on-close="true"
    @cancel="handleClose"
  >
    <div class="batch-modal-body">
      <div class="selection-banner">
        <ThunderboltOutlined class="banner-icon" />
        <span class="tabular-nums">
          {{ t('proTable.selectedCount', { count: selectedIds.length }) }}
        </span>
      </div>

      <a-form layout="vertical">
        <a-form-item :label="t('ads.batch.title')">
          <a-select v-model:value="formState.operation" :options="operationOptions" />
        </a-form-item>

        <template v-if="needsValueInput">
          <a-form-item :label="t('ads.batch.modeLabel')">
            <a-select v-model:value="formState.mode" :options="modeOptions" />
          </a-form-item>

          <a-form-item :label="t('ads.batch.valueLabel')">
            <a-input-number
              v-model:value="formState.value"
              :min="valueMin"
              :max="valueMax"
              :precision="valuePrecision"
              :step="formState.mode === 'delta_percent' ? 5 : 0.1"
              :prefix="formState.mode === 'delta_percent' ? undefined : currencySymbol"
              :addon-after="formState.mode === 'delta_percent' ? '%' : currency"
              class="full-width-input tabular-nums"
            />
          </a-form-item>
        </template>

        <a-form-item>
          <a-checkbox
            v-model:checked="formState.forceAsync"
            :disabled="selectedIds.length > 100"
          >
            {{ t('ads.batch.forceAsync') }}
          </a-checkbox>
        </a-form-item>
      </a-form>

      <a-alert
        v-if="willExecuteAsync && !resultSummary"
        type="info"
        show-icon
        :message="
          t('ads.batch.asyncNotice', {
            taskId: '--',
            total: selectedIds.length,
          })
        "
      />

      <div v-if="resultSummary" class="batch-result-box">
        <a-alert
          v-if="resultSummary.mode === 'async'"
          type="info"
          show-icon
          :message="
            t('ads.batch.asyncNotice', {
              taskId: resultSummary.task_id ?? resultSummary.task?.id ?? '--',
              total: resultSummary.total,
            })
          "
        >
          <template #action>
            <a-button size="small" type="primary" ghost @click="goToTasks">
              {{ t('menu.asyncTasks') }}
            </a-button>
          </template>
        </a-alert>

        <template v-else>
          <a-alert
            :type="resultSummary.failed > 0 ? 'warning' : 'success'"
            show-icon
            :message="
              t('ads.batch.syncNotice', {
                succeeded: resultSummary.succeeded,
                failed: resultSummary.failed,
              })
            "
          >
            <template #icon>
              <ExclamationCircleOutlined v-if="resultSummary.failed > 0" />
              <CheckCircleOutlined v-else />
            </template>
          </a-alert>

          <div
            v-if="resultSummary.errors && resultSummary.errors.length > 0"
            class="batch-errors-list"
          >
            <div
              v-for="errItem in resultSummary.errors.slice(0, 8)"
              :key="errItem.id"
              class="batch-error-row"
            >
              <span class="mono-text">#{{ errItem.id }}</span>
              <span>{{ errItem.message }}</span>
            </div>
          </div>
        </template>
      </div>
    </div>

    <template #footer>
      <div class="modal-footer">
        <a-button @click="handleClose">
          {{ resultSummary ? t('common.close') : t('common.cancel') }}
        </a-button>
        <a-button
          type="primary"
          :loading="submitting"
          :disabled="selectedIds.length === 0"
          @click="handleExecute"
        >
          {{ t('ads.batch.confirmExecute') }}
        </a-button>
      </div>
    </template>
  </a-modal>
</template>

<style scoped>
.batch-modal-body {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.selection-banner {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--accent-primary);
  background-color: var(--accent-primary-soft);
  color: var(--accent-primary);
  font-weight: 600;
}

.banner-icon {
  font-size: 14px;
}

.full-width-input {
  width: 100%;
}

.full-width-input :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.batch-result-box {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.batch-errors-list {
  max-height: 160px;
  overflow-y: auto;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
  padding: 8px 10px;
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.batch-error-row {
  display: flex;
  gap: 8px;
  font-size: 12px;
  color: var(--status-danger);
}

.modal-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
