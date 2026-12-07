<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { ArrowRightOutlined, SyncOutlined } from '@ant-design/icons-vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { ExternalChangeSummary } from '@/types/phase5';
import { formatDateTime } from '@/utils/dayjs';

const props = withDefaults(
  defineProps<{
    externallyModified?: boolean;
    summary?: ExternalChangeSummary | null;
  }>(),
  {
    externallyModified: false,
    summary: null,
  },
);

const { t, te } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

interface DiffRow {
  field: string;
  label: string;
  before: string;
  after: string;
}

function stringifyVal(val: unknown): string {
  if (val === null || val === undefined || val === '') {
    return '--';
  }
  if (typeof val === 'object') {
    try {
      return JSON.stringify(val);
    } catch {
      return String(val);
    }
  }
  return String(val);
}

const detectedAtText = computed<string>(() =>
  formatDateTime(props.summary?.detected_at ?? null, appStore.timezone),
);

const sourceText = computed<string>(() => {
  const raw = props.summary?.source;
  if (typeof raw === 'string' && raw.trim() !== '') {
    return raw.trim();
  }
  return t('externalChange.sourceDefault');
});

const diffRows = computed<DiffRow[]>(() => {
  const summary = props.summary;
  if (!summary) {
    return [];
  }
  const beforeMap =
    summary.before && typeof summary.before === 'object' ? summary.before : {};
  const afterMap =
    summary.after && typeof summary.after === 'object' ? summary.after : {};

  const fieldSet = new Set<string>();
  if (Array.isArray(summary.fields)) {
    for (const f of summary.fields) {
      if (typeof f === 'string' && f.trim() !== '') {
        fieldSet.add(f.trim());
      }
    }
  }
  for (const k of Object.keys(beforeMap)) {
    fieldSet.add(k);
  }
  for (const k of Object.keys(afterMap)) {
    fieldSet.add(k);
  }

  return Array.from(fieldSet).map((field) => {
    const labelKey = `reconciliation.fieldsMap.${field}`;
    return {
      field,
      label: te(labelKey) ? t(labelKey) : field,
      before: stringifyVal(beforeMap[field]),
      after: stringifyVal(afterMap[field]),
    };
  });
});

const canViewReconciliation = computed(() =>
  authStore.hasPermission('reconciliation.view'),
);

function goToReconciliation(): void {
  void router.push('/approvals/reconciliation');
}
</script>

<template>
  <a-popover
    v-if="externallyModified"
    trigger="hover"
    placement="topLeft"
    :overlay-style="{ maxWidth: '420px' }"
  >
    <template #title>
      <div class="ext-popover-title">
        <SyncOutlined class="ext-popover-icon" />
        <span>{{ t('externalChange.popoverTitle') }}</span>
      </div>
    </template>

    <template #content>
      <div class="ext-popover-body" @click.stop>
        <div class="ext-meta-grid">
          <div class="ext-meta-row">
            <span class="ext-meta-label">{{ t('externalChange.detectedAt') }}</span>
            <span class="ext-meta-val tabular-nums">{{ detectedAtText }}</span>
          </div>
          <div class="ext-meta-row">
            <span class="ext-meta-label">{{ t('externalChange.source') }}</span>
            <span class="ext-meta-val">{{ sourceText }}</span>
          </div>
        </div>

        <div v-if="diffRows.length > 0" class="ext-diff-section">
          <div class="ext-diff-heading">{{ t('externalChange.changedFields') }}</div>
          <div class="ext-diff-list">
            <div v-for="row in diffRows" :key="row.field" class="ext-diff-item">
              <span class="ext-diff-field">{{ row.label }}</span>
              <div class="ext-diff-values tabular-nums mono-text">
                <span class="diff-val is-before" :title="t('externalChange.beforeValue')">
                  {{ row.before }}
                </span>
                <ArrowRightOutlined class="diff-arrow" />
                <span class="diff-val is-after" :title="t('externalChange.afterValue')">
                  {{ row.after }}
                </span>
              </div>
            </div>
          </div>
        </div>

        <div v-if="canViewReconciliation" class="ext-popover-footer">
          <a-button
            type="link"
            size="small"
            class="ext-logs-link"
            @click="goToReconciliation"
          >
            {{ t('externalChange.viewReconciliationLogs') }}
          </a-button>
        </div>
      </div>
    </template>

    <a-tag color="orange" class="external-change-tag" @click.stop>
      <template #icon><SyncOutlined /></template>
      {{ t('externalChange.badge') }}
    </a-tag>
  </a-popover>
</template>

<style scoped>
.external-change-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
  cursor: help;
  display: inline-flex;
  align-items: center;
  gap: 3px;
  flex-shrink: 0;
}

.ext-popover-title {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 700;
  color: var(--text-primary);
}

.ext-popover-icon {
  color: var(--status-warning);
}

.ext-popover-body {
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-width: 260px;
}

.ext-meta-grid {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 6px 8px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.ext-meta-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  font-size: 11px;
}

.ext-meta-label {
  color: var(--text-muted);
}

.ext-meta-val {
  color: var(--text-primary);
  font-weight: 500;
}

.ext-diff-section {
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.ext-diff-heading {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
}

.ext-diff-list {
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.ext-diff-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 5px 8px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
}

.ext-diff-field {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
  white-space: nowrap;
}

.ext-diff-values {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 11px;
  flex-wrap: wrap;
  justify-content: flex-end;
}

.diff-val {
  padding: 1px 6px;
  border-radius: 4px;
  border: 1px solid transparent;
}

.diff-val.is-before {
  color: var(--text-secondary);
  background-color: var(--bg-surface-subtle);
  border-color: var(--border-subtle);
  text-decoration: line-through;
}

.diff-val.is-after {
  color: var(--status-warning);
  background-color: var(--status-warning-soft);
  border-color: var(--status-warning);
  font-weight: 700;
}

.diff-arrow {
  font-size: 10px;
  color: var(--text-muted);
}

.ext-popover-footer {
  display: flex;
  justify-content: flex-end;
  padding-top: 4px;
  border-top: 1px solid var(--border-subtle);
}

.ext-logs-link {
  padding: 0;
  height: auto;
  font-size: 12px;
}
</style>
