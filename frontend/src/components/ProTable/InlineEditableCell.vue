<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import { EditOutlined, ExclamationCircleOutlined, SyncOutlined } from '@ant-design/icons-vue';
import type { SyncState } from '@/types/phase2';
import { formatCurrency, formatDecimal, toFixedDecimal } from '@/utils/decimal';

const props = withDefaults(
  defineProps<{
    value: string | number | boolean | null | undefined;
    type?: 'number' | 'currency' | 'select' | 'text';
    options?: Array<{ label: string; value: string | number }>;
    currency?: string;
    decimals?: number;
    min?: number;
    max?: number;
    step?: number;
    syncState?: SyncState;
    syncError?: string | null;
    editable?: boolean;
    align?: 'left' | 'right' | 'center';
    placeholder?: string;
  }>(),
  {
    type: 'number',
    options: () => [],
    currency: 'USD',
    decimals: undefined,
    min: undefined,
    max: undefined,
    step: undefined,
    syncState: 'synced',
    syncError: null,
    editable: true,
    align: undefined,
    placeholder: '--',
  },
);

const emit = defineEmits<{
  save: [nextValue: string | number];
}>();

const { t } = useI18n();

const editing = ref(false);
const draftNumber = ref<number | null>(null);
const draftText = ref<string>('');
const draftSelect = ref<string | number | undefined>(undefined);
const cancelledByEsc = ref(false);
const committing = ref(false);

const inputRef = ref<{ focus?: () => void; select?: () => void } | null>(null);

const isNumericType = computed(() => props.type === 'number' || props.type === 'currency');
const resolvedDecimals = computed(() => {
  if (typeof props.decimals === 'number') {
    return props.decimals;
  }
  return props.type === 'currency' ? 2 : 4;
});

const resolvedAlign = computed(() => {
  if (props.align) {
    return props.align;
  }
  return isNumericType.value ? 'right' : 'left';
});

const resolvedStep = computed(() => {
  if (typeof props.step === 'number') {
    return props.step;
  }
  return resolvedDecimals.value <= 2 ? 0.5 : 0.05;
});

const isPending = computed(() => props.syncState === 'pending');
const isFailed = computed(() => props.syncState === 'failed');
const canEdit = computed(() => props.editable && !isPending.value);

const displayValue = computed<string>(() => {
  if (props.value === null || props.value === undefined || props.value === '') {
    return props.placeholder;
  }
  if (props.type === 'currency') {
    return formatCurrency(props.value as string | number, props.currency, resolvedDecimals.value);
  }
  if (props.type === 'number') {
    return formatDecimal(props.value as string | number, resolvedDecimals.value, true);
  }
  if (props.type === 'select') {
    const found = props.options.find((opt) => String(opt.value) === String(props.value));
    return found ? found.label : String(props.value);
  }
  return String(props.value);
});

watch(
  () => props.value,
  () => {
    if (!editing.value) {
      syncDraftFromProps();
    }
  },
);

function syncDraftFromProps(): void {
  if (isNumericType.value) {
    const rawNum =
      props.value !== null && props.value !== undefined && props.value !== ''
        ? Number(props.value)
        : null;
    draftNumber.value = rawNum !== null && Number.isFinite(rawNum) ? rawNum : null;
  } else if (props.type === 'select') {
    draftSelect.value =
      typeof props.value === 'number' || typeof props.value === 'string'
        ? props.value
        : undefined;
  } else {
    draftText.value = props.value !== null && props.value !== undefined ? String(props.value) : '';
  }
}

async function startEdit(): Promise<void> {
  if (!canEdit.value || editing.value) {
    return;
  }
  cancelledByEsc.value = false;
  committing.value = false;
  syncDraftFromProps();
  editing.value = true;
  await nextTick();
  inputRef.value?.focus?.();
  inputRef.value?.select?.();
}

function cancelEdit(): void {
  cancelledByEsc.value = true;
  editing.value = false;
  syncDraftFromProps();
}

function commitNumericOrText(): void {
  if (!editing.value || committing.value || cancelledByEsc.value) {
    cancelledByEsc.value = false;
    return;
  }
  committing.value = true;

  if (isNumericType.value) {
    const val = draftNumber.value;
    if (val === null || !Number.isFinite(val)) {
      message.warning(t('proTable.inlineEdit.invalidValue'));
      editing.value = false;
      committing.value = false;
      syncDraftFromProps();
      return;
    }
    if (
      (props.min !== undefined && val < props.min) ||
      (props.max !== undefined && val > props.max)
    ) {
      message.warning(
        t('proTable.inlineEdit.outOfRange', {
          min: props.min ?? '-∞',
          max: props.max ?? '+∞',
        }),
      );
      editing.value = false;
      committing.value = false;
      syncDraftFromProps();
      return;
    }

    const formattedNext = toFixedDecimal(val, resolvedDecimals.value);
    const formattedPrev =
      props.value !== null && props.value !== undefined && props.value !== ''
        ? toFixedDecimal(props.value as string | number, resolvedDecimals.value)
        : '';

    editing.value = false;
    committing.value = false;

    if (formattedNext !== '--' && formattedNext !== formattedPrev) {
      emit('save', formattedNext);
    }
    return;
  }

  const nextText = draftText.value.trim();
  const prevText = props.value !== null && props.value !== undefined ? String(props.value).trim() : '';
  editing.value = false;
  committing.value = false;

  if (nextText !== '' && nextText !== prevText) {
    emit('save', nextText);
  }
}

function handleSelectChange(val: unknown): void {
  if (val === undefined || val === null) {
    editing.value = false;
    return;
  }
  const nextVal = typeof val === 'number' ? val : String(val);
  editing.value = false;
  if (String(nextVal) !== String(props.value ?? '')) {
    emit('save', nextVal);
  }
}

function handleInputKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.preventDefault();
    cancelEdit();
  } else if (event.key === 'Enter') {
    event.preventDefault();
    commitNumericOrText();
  }
}
</script>

<template>
  <div
    class="inline-editable-cell"
    :class="[
      `align-${resolvedAlign}`,
      {
        'is-numeric': isNumericType,
        'tabular-nums': isNumericType,
        'is-editable': canEdit,
        'is-editing': editing,
        'is-pending': isPending,
        'is-failed': isFailed,
      },
    ]"
    @click="!editing && startEdit()"
  >
    <template v-if="editing">
      <a-input-number
        v-if="isNumericType"
        ref="inputRef"
        v-model:value="draftNumber"
        size="small"
        class="inline-editor-control tabular-nums"
        :min="min"
        :max="max"
        :step="resolvedStep"
        :precision="resolvedDecimals"
        @blur="commitNumericOrText"
        @keydown="handleInputKeydown"
      />
      <a-select
        v-else-if="type === 'select'"
        ref="inputRef"
        :value="draftSelect"
        size="small"
        class="inline-editor-control"
        :options="options"
        :open="true"
        @change="handleSelectChange"
        @blur="editing = false"
        @keydown="handleInputKeydown"
      />
      <a-input
        v-else
        ref="inputRef"
        v-model:value="draftText"
        size="small"
        class="inline-editor-control"
        @blur="commitNumericOrText"
        @keydown="handleInputKeydown"
      />
    </template>

    <template v-else>
      <a-tooltip v-if="isFailed && syncError" :title="syncError" placement="top">
        <span class="cell-display">
          <span class="cell-text">{{ displayValue }}</span>
          <ExclamationCircleOutlined class="state-icon-failed" />
        </span>
      </a-tooltip>
      <span v-else class="cell-display" :title="canEdit ? t('proTable.inlineEdit.clickToEdit') : undefined">
        <SyncOutlined v-if="isPending" :spin="true" class="state-icon-pending" />
        <span class="cell-text">{{ displayValue }}</span>
        <EditOutlined v-if="canEdit && !isPending" class="edit-affordance" />
      </span>
    </template>
  </div>
</template>

<style scoped>
.inline-editable-cell {
  display: inline-flex;
  align-items: center;
  width: 100%;
  min-height: 26px;
  padding: 2px 6px;
  border-radius: 4px;
  border: 1px solid transparent;
  transition: background-color 0.15s ease, border-color 0.15s ease;
}

.inline-editable-cell.align-right {
  justify-content: flex-end;
  text-align: right;
}

.inline-editable-cell.align-left {
  justify-content: flex-start;
  text-align: left;
}

.inline-editable-cell.align-center {
  justify-content: center;
  text-align: center;
}

.inline-editable-cell.is-editable {
  cursor: pointer;
}

.inline-editable-cell.is-editable:hover:not(.is-editing) {
  background-color: var(--bg-surface-subtle);
  border-color: var(--border-strong);
}

.inline-editable-cell.is-pending {
  background-color: var(--accent-primary-soft);
  border-color: var(--accent-primary);
  cursor: wait;
}

.inline-editable-cell.is-failed {
  background-color: var(--status-danger-soft);
  border-color: var(--status-danger);
}

.inline-editable-cell.is-editing {
  padding: 0;
  border-color: transparent;
}

.cell-display {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  max-width: 100%;
}

.cell-text {
  color: var(--text-primary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.inline-editable-cell.is-editable .cell-text {
  border-bottom: 1px dashed transparent;
}

.inline-editable-cell.is-editable:hover .cell-text {
  border-bottom-color: var(--accent-primary);
}

.edit-affordance {
  font-size: 11px;
  color: var(--text-muted);
  opacity: 0;
  transition: opacity 0.15s ease;
}

.inline-editable-cell.is-editable:hover .edit-affordance {
  opacity: 1;
  color: var(--accent-primary);
}

.state-icon-pending {
  font-size: 12px;
  color: var(--accent-primary);
}

.state-icon-failed {
  font-size: 12px;
  color: var(--status-danger);
}

.inline-editor-control {
  width: 100%;
  min-width: 84px;
}

.inline-editable-cell.is-numeric :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}
</style>
