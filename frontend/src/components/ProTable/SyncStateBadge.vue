<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  CheckCircleOutlined,
  ExclamationCircleOutlined,
  ReloadOutlined,
  SyncOutlined,
} from '@ant-design/icons-vue';
import { useAppStore } from '@/stores/app';
import type { SyncState } from '@/types/phase2';
import { formatDateTime } from '@/utils/dayjs';

const props = withDefaults(
  defineProps<{
    state: SyncState | string;
    error?: string | null;
    retrying?: boolean;
    disabled?: boolean;
    lastSyncedAt?: string | null;
    compact?: boolean;
  }>(),
  {
    error: null,
    retrying: false,
    disabled: false,
    lastSyncedAt: null,
    compact: false,
  },
);

const emit = defineEmits<{
  retry: [];
}>();

const { t } = useI18n();
const appStore = useAppStore();

const normalizedState = computed<SyncState>(() => {
  if (props.state === 'pending' || props.state === 'failed') {
    return props.state;
  }
  return 'synced';
});

const tooltipText = computed<string>(() => {
  if (normalizedState.value === 'failed') {
    return props.error?.trim() || t('proTable.syncStates.syncErrorFallback');
  }
  if (normalizedState.value === 'synced' && props.lastSyncedAt) {
    return t('proTable.syncStates.lastSyncedAt', {
      time: formatDateTime(props.lastSyncedAt, appStore.timezone),
    });
  }
  return '';
});

function handleRetry(e: MouseEvent): void {
  e.stopPropagation();
  if (!props.disabled && !props.retrying) {
    emit('retry');
  }
}
</script>

<template>
  <div class="sync-state-wrap" :class="`state-${normalizedState}`">
    <a-tooltip v-if="tooltipText" :title="tooltipText" placement="top">
      <span class="sync-pill" :class="`state-${normalizedState}`">
        <CheckCircleOutlined v-if="normalizedState === 'synced'" class="sync-icon" />
        <SyncOutlined v-else-if="normalizedState === 'pending'" :spin="true" class="sync-icon" />
        <ExclamationCircleOutlined v-else class="sync-icon" />
        <span v-if="!compact" class="sync-label">
          {{ t(`proTable.syncStates.${normalizedState}`) }}
        </span>
      </span>
    </a-tooltip>

    <span v-else class="sync-pill" :class="`state-${normalizedState}`">
      <CheckCircleOutlined v-if="normalizedState === 'synced'" class="sync-icon" />
      <SyncOutlined v-else-if="normalizedState === 'pending'" :spin="true" class="sync-icon" />
      <ExclamationCircleOutlined v-else class="sync-icon" />
      <span v-if="!compact" class="sync-label">
        {{ t(`proTable.syncStates.${normalizedState}`) }}
      </span>
    </span>

    <a-button
      v-if="normalizedState === 'failed' && !disabled"
      type="link"
      size="small"
      danger
      class="retry-btn"
      :loading="retrying"
      @click="handleRetry"
    >
      <template v-if="!retrying" #icon><ReloadOutlined /></template>
      {{ retrying ? t('proTable.syncStates.retrying') : t('proTable.syncStates.retry') }}
    </a-button>
  </div>
</template>

<style scoped>
.sync-state-wrap {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
}

.sync-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 1px 8px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 500;
  line-height: 1.5;
  border: 1px solid transparent;
}

.sync-pill.state-synced {
  color: var(--status-success);
  background-color: var(--status-success-soft);
  border-color: var(--status-success);
}

.sync-pill.state-pending {
  color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
  border-color: var(--accent-primary);
}

.sync-pill.state-failed {
  color: var(--status-danger);
  background-color: var(--status-danger-soft);
  border-color: var(--status-danger);
  cursor: help;
}

.sync-icon {
  font-size: 12px;
}

.retry-btn {
  padding: 0 4px;
  height: 22px;
  font-size: 12px;
}
</style>
