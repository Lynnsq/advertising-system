<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { BgColorsOutlined, UndoOutlined } from '@ant-design/icons-vue';
import { useAppStore } from '@/stores/app';
import {
  DAYPARTING_HOURS,
  DAYPARTING_MAX_MULTIPLIER,
  DAYPARTING_MIN_MULTIPLIER,
  DAYPARTING_WEEKDAYS,
  type DaypartingHourlyMatrix,
} from '@/types/phase4';

const BRUSH_CHIPS = [0.45, 0.65, 1.0, 1.25, 1.5, 2.0] as const;

const props = withDefaults(
  defineProps<{
    value?: DaypartingHourlyMatrix;
    readonly?: boolean;
  }>(),
  {
    value: undefined,
    readonly: false,
  },
);

const emit = defineEmits<{
  'update:value': [matrix: number[][]];
}>();

const { t } = useI18n();
const appStore = useAppStore();
const isZh = computed(() => appStore.locale === 'zh-CN');

const paintValue = ref<number>(1.25);
const isPainting = ref(false);
const hoveredCell = ref<{ day: number; hour: number } | null>(null);
const grid = ref<number[][]>(createFlatMatrix(1.0));

function clampMultiplier(raw: unknown, fallback = 1.0): number {
  const num = typeof raw === 'number' ? raw : Number(raw);
  if (!Number.isFinite(num)) {
    return fallback;
  }
  const clamped = Math.min(DAYPARTING_MAX_MULTIPLIER, Math.max(DAYPARTING_MIN_MULTIPLIER, num));
  return Math.round(clamped * 100) / 100;
}

function createFlatMatrix(val = 1.0): number[][] {
  const normalized = clampMultiplier(val, 1.0);
  return Array.from({ length: 7 }, () => Array.from({ length: 24 }, () => normalized));
}

function normalizeMatrix(raw: DaypartingHourlyMatrix | undefined): number[][] {
  if (!raw) {
    return createFlatMatrix(1.0);
  }

  const rows: Array<Array<number | string> | undefined> = [];
  if (Array.isArray(raw)) {
    for (let d = 0; d < 7; d += 1) {
      rows.push(Array.isArray(raw[d]) ? raw[d] : undefined);
    }
  } else if (typeof raw === 'object') {
    for (let d = 0; d < 7; d += 1) {
      const weekdayKey = DAYPARTING_WEEKDAYS[d];
      const candidate =
        raw[weekdayKey] ??
        raw[String(d)] ??
        raw[String(d + 1)] ??
        undefined;
      rows.push(Array.isArray(candidate) ? candidate : undefined);
    }
  }

  return Array.from({ length: 7 }, (_unused, dayIdx) => {
    const srcRow = rows[dayIdx];
    return Array.from({ length: 24 }, (_unusedH, hourIdx) =>
      clampMultiplier(srcRow?.[hourIdx], 1.0),
    );
  });
}

function matricesEqual(a: number[][], b: number[][]): boolean {
  if (a.length !== b.length) {
    return false;
  }
  for (let d = 0; d < 7; d += 1) {
    const rowA = a[d];
    const rowB = b[d];
    if (!rowA || !rowB || rowA.length !== 24 || rowB.length !== 24) {
      return false;
    }
    for (let h = 0; h < 24; h += 1) {
      if (Math.abs(rowA[h] - rowB[h]) > 0.0001) {
        return false;
      }
    }
  }
  return true;
}

watch(
  () => props.value,
  (nextVal) => {
    const normalized = normalizeMatrix(nextVal);
    if (!matricesEqual(normalized, grid.value)) {
      grid.value = normalized;
    }
  },
  { immediate: true, deep: true },
);

function emitMatrix(): void {
  emit(
    'update:value',
    grid.value.map((row) => [...row]),
  );
}

function handleBrushChange(val: string | number | null): void {
  paintValue.value = clampMultiplier(val ?? 1.0, 1.0);
}

function paintCell(dayIdx: number, hourIdx: number): void {
  if (props.readonly) {
    return;
  }
  const targetVal = clampMultiplier(paintValue.value, 1.0);
  if (Math.abs(grid.value[dayIdx][hourIdx] - targetVal) < 0.0001) {
    return;
  }
  const next = grid.value.map((row, rIdx) =>
    rIdx === dayIdx ? row.map((cell, cIdx) => (cIdx === hourIdx ? targetVal : cell)) : [...row],
  );
  grid.value = next;
  emitMatrix();
}

function handleCellMouseDown(dayIdx: number, hourIdx: number): void {
  if (props.readonly) {
    return;
  }
  isPainting.value = true;
  paintCell(dayIdx, hourIdx);
}

function handleCellMouseEnter(dayIdx: number, hourIdx: number): void {
  hoveredCell.value = { day: dayIdx, hour: hourIdx };
  if (isPainting.value && !props.readonly) {
    paintCell(dayIdx, hourIdx);
  }
}

function paintRow(dayIdx: number): void {
  if (props.readonly) {
    return;
  }
  const targetVal = clampMultiplier(paintValue.value, 1.0);
  grid.value = grid.value.map((row, rIdx) =>
    rIdx === dayIdx ? Array.from({ length: 24 }, () => targetVal) : [...row],
  );
  emitMatrix();
}

function paintColumn(hourIdx: number): void {
  if (props.readonly) {
    return;
  }
  const targetVal = clampMultiplier(paintValue.value, 1.0);
  grid.value = grid.value.map((row) =>
    row.map((cell, cIdx) => (cIdx === hourIdx ? targetVal : cell)),
  );
  emitMatrix();
}

function fillAll(): void {
  if (props.readonly) {
    return;
  }
  grid.value = createFlatMatrix(clampMultiplier(paintValue.value, 1.0));
  emitMatrix();
}

function resetAll(): void {
  if (props.readonly) {
    return;
  }
  grid.value = createFlatMatrix(1.0);
  emitMatrix();
}

function applyPreset(preset: 'flatOne' | 'peakBoost' | 'nightSave' | 'weekendBoost'): void {
  if (props.readonly) {
    return;
  }
  if (preset === 'flatOne') {
    grid.value = createFlatMatrix(1.0);
  } else if (preset === 'peakBoost') {
    grid.value = Array.from({ length: 7 }, () =>
      Array.from({ length: 24 }, (_unused, hour) => {
        if (hour >= 9 && hour <= 21) {
          return 1.25;
        }
        if (hour <= 5 || hour >= 22) {
          return 0.65;
        }
        return 1.0;
      }),
    );
  } else if (preset === 'nightSave') {
    grid.value = Array.from({ length: 7 }, () =>
      Array.from({ length: 24 }, (_unused, hour) => (hour <= 6 ? 0.45 : 1.0)),
    );
  } else if (preset === 'weekendBoost') {
    grid.value = Array.from({ length: 7 }, (_unused, day) =>
      Array.from({ length: 24 }, () => (day >= 5 ? 1.3 : 1.0)),
    );
  }
  emitMatrix();
}

function formatHourHeader(hour: number): string {
  return String(hour).padStart(2, '0');
}

function formatCellValue(val: number): string {
  return val.toFixed(2);
}

function getCellStyle(val: number): Record<string, string> {
  if (Math.abs(val - 1.0) < 0.005) {
    return {
      backgroundColor: 'var(--bg-surface-subtle)',
      borderColor: 'var(--border-subtle)',
    };
  }
  if (val < 1.0) {
    const ratio = Math.min(1, (1.0 - val) / 0.9);
    const bgAlpha = (0.1 + ratio * 0.28).toFixed(2);
    const borderAlpha = (0.28 + ratio * 0.32).toFixed(2);
    return {
      backgroundColor: `rgba(59, 130, 246, ${bgAlpha})`,
      borderColor: `rgba(59, 130, 246, ${borderAlpha})`,
    };
  }
  if (val <= 1.75) {
    const ratio = Math.min(1, (val - 1.0) / 0.75);
    const bgAlpha = (0.12 + ratio * 0.28).toFixed(2);
    const borderAlpha = (0.3 + ratio * 0.35).toFixed(2);
    return {
      backgroundColor: `rgba(16, 185, 129, ${bgAlpha})`,
      borderColor: `rgba(16, 185, 129, ${borderAlpha})`,
    };
  }
  const ratio = Math.min(1, (val - 1.75) / 1.25);
  const bgAlpha = (0.18 + ratio * 0.28).toFixed(2);
  const borderAlpha = (0.36 + ratio * 0.34).toFixed(2);
  return {
    backgroundColor: val >= 2.4 ? `rgba(239, 68, 68, ${bgAlpha})` : `rgba(245, 158, 11, ${bgAlpha})`,
    borderColor: val >= 2.4 ? `rgba(239, 68, 68, ${borderAlpha})` : `rgba(245, 158, 11, ${borderAlpha})`,
  };
}

const matrixStats = computed(() => {
  let min = 3.0;
  let max = 0.1;
  let sum = 0;
  for (const row of grid.value) {
    for (const val of row) {
      if (val < min) min = val;
      if (val > max) max = val;
      sum += val;
    }
  }
  return {
    min: min.toFixed(2),
    max: max.toFixed(2),
    avg: (sum / 168).toFixed(2),
  };
});

const hoveredSummary = computed<string | null>(() => {
  if (!hoveredCell.value) {
    return null;
  }
  const { day, hour } = hoveredCell.value;
  const weekdayKey = DAYPARTING_WEEKDAYS[day];
  const val = grid.value[day]?.[hour] ?? 1.0;
  return `${t(`dayparting.weekdays.${weekdayKey}Short`)} ${formatHourHeader(hour)}:00 · ${val.toFixed(2)}x`;
});

function stopPainting(): void {
  isPainting.value = false;
}

onMounted(() => {
  window.addEventListener('mouseup', stopPainting);
});

onBeforeUnmount(() => {
  window.removeEventListener('mouseup', stopPainting);
});
</script>

<template>
  <div class="matrix-editor">
    <div class="matrix-header">
      <div>
        <h3 class="matrix-title">{{ t('dayparting.matrix.title') }}</h3>
        <p class="matrix-subtitle">{{ t('dayparting.matrix.subtitle') }}</p>
      </div>
      <div class="stats-pills tabular-nums">
        <span class="stat-pill">Min: {{ matrixStats.min }}x</span>
        <span class="stat-pill">Avg: {{ matrixStats.avg }}x</span>
        <span class="stat-pill">Max: {{ matrixStats.max }}x</span>
        <span v-if="hoveredSummary" class="stat-pill stat-pill-active">
          {{ hoveredSummary }}
        </span>
      </div>
    </div>

    <a-alert
      type="warning"
      show-icon
      :message="
        t('dayparting.matrix.safetyRedlineNotice', {
          min: DAYPARTING_MIN_MULTIPLIER.toFixed(2),
          max: DAYPARTING_MAX_MULTIPLIER.toFixed(2),
        })
      "
    />

    <!-- Brush & Quick Actions Bar -->
    <div v-if="!readonly" class="toolbar-panel">
      <div class="brush-group">
        <span class="toolbar-label">{{ t('dayparting.matrix.paintValue') }}:</span>
        <a-input-number
          :value="paintValue"
          :min="DAYPARTING_MIN_MULTIPLIER"
          :max="DAYPARTING_MAX_MULTIPLIER"
          :step="0.05"
          :precision="2"
          addon-after="x"
          size="small"
          class="brush-input tabular-nums"
          :placeholder="t('dayparting.matrix.paintValuePlaceholder')"
          @update:value="handleBrushChange"
        />

        <div class="brush-chips">
          <button
            v-for="chip in BRUSH_CHIPS"
            :key="chip"
            type="button"
            class="brush-chip tabular-nums"
            :class="{ active: Math.abs(paintValue - chip) < 0.005 }"
            @click="paintValue = chip"
          >
            {{ chip.toFixed(2) }}x
          </button>
        </div>
      </div>

      <div class="bulk-buttons">
        <a-button size="small" @click="fillAll">
          <template #icon><BgColorsOutlined /></template>
          {{ t('dayparting.matrix.fillAll') }}
        </a-button>
        <a-button size="small" @click="resetAll">
          <template #icon><UndoOutlined /></template>
          {{ t('dayparting.matrix.resetAll') }}
        </a-button>
      </div>
    </div>

    <!-- Preset Templates -->
    <div v-if="!readonly" class="presets-bar">
      <span class="toolbar-label">{{ t('dayparting.matrix.presetsTitle') }}:</span>
      <div class="presets-list">
        <a-button size="small" @click="applyPreset('flatOne')">
          {{ t('dayparting.matrix.presets.flatOne') }}
        </a-button>
        <a-button size="small" @click="applyPreset('peakBoost')">
          {{ t('dayparting.matrix.presets.peakBoost') }}
        </a-button>
        <a-button size="small" @click="applyPreset('nightSave')">
          {{ t('dayparting.matrix.presets.nightSave') }}
        </a-button>
        <a-button size="small" @click="applyPreset('weekendBoost')">
          {{ t('dayparting.matrix.presets.weekendBoost') }}
        </a-button>
      </div>
    </div>

    <!-- 7 x 24 Matrix Grid -->
    <div class="grid-scroll-wrap" @mouseleave="hoveredCell = null">
      <div class="matrix-grid" role="grid">
        <!-- Corner + Hour Headers -->
        <div class="grid-row grid-header-row">
          <div class="corner-cell">{{ t('dayparting.matrix.dayLabel') }}</div>
          <a-tooltip
            v-for="hour in DAYPARTING_HOURS"
            :key="`h-${hour}`"
            :title="readonly ? undefined : t('dayparting.matrix.paintCol')"
          >
            <button
              type="button"
              class="hour-header-btn mono-text tabular-nums"
              :disabled="readonly"
              @click="paintColumn(hour)"
            >
              {{ formatHourHeader(hour) }}
            </button>
          </a-tooltip>
        </div>

        <!-- 7 Weekday Rows -->
        <div
          v-for="(weekday, dayIdx) in DAYPARTING_WEEKDAYS"
          :key="weekday"
          class="grid-row"
        >
          <a-tooltip :title="readonly ? undefined : t('dayparting.matrix.paintRow')">
            <button
              type="button"
              class="day-header-btn"
              :disabled="readonly"
              @click="paintRow(dayIdx)"
            >
              {{ t(`dayparting.weekdays.${weekday}Short`) }}
            </button>
          </a-tooltip>

          <button
            v-for="hour in DAYPARTING_HOURS"
            :key="`cell-${dayIdx}-${hour}`"
            type="button"
            class="matrix-cell tabular-nums"
            :class="{ 'is-readonly': readonly }"
            :style="getCellStyle(grid[dayIdx][hour])"
            :title="`${t(`dayparting.weekdays.${weekday}Short`)} ${formatHourHeader(hour)}:00 = ${formatCellValue(grid[dayIdx][hour])}x`"
            @mousedown.prevent="handleCellMouseDown(dayIdx, hour)"
            @mouseenter="handleCellMouseEnter(dayIdx, hour)"
          >
            {{ formatCellValue(grid[dayIdx][hour]) }}
          </button>
        </div>
      </div>
    </div>

    <div class="matrix-footer-legend">
      <span class="hint-text">
        {{
          t('dayparting.matrix.clickToPaintHint', {
            value: paintValue.toFixed(2),
          })
        }}
      </span>
      <div class="legend-items">
        <span class="legend-item">
          <span class="legend-swatch swatch-low" />
          {{ isZh ? '降价 (<1.00x)' : 'Save (<1.00x)' }}
        </span>
        <span class="legend-item">
          <span class="legend-swatch swatch-base" />
          1.00x
        </span>
        <span class="legend-item">
          <span class="legend-swatch swatch-boost" />
          {{ isZh ? '放量 (1.01~1.75x)' : 'Boost (1.01~1.75x)' }}
        </span>
        <span class="legend-item">
          <span class="legend-swatch swatch-high" />
          {{ isZh ? '高倍率 (>1.75x)' : 'High (>1.75x)' }}
        </span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.matrix-editor {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.matrix-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
}

.matrix-title {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: var(--text-primary);
}

.matrix-subtitle {
  margin: 2px 0 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.stats-pills {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.stat-pill {
  padding: 2px 8px;
  font-size: 11px;
  font-weight: 600;
  border-radius: 999px;
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
}

.stat-pill-active {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
  color: var(--accent-primary);
}

.toolbar-panel {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.brush-group {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.toolbar-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-secondary);
}

.brush-input {
  width: 118px;
}

.brush-input :deep(.ant-input-number-input) {
  text-align: right;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.brush-chips {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}

.brush-chip {
  padding: 2px 7px;
  font-size: 11px;
  border-radius: 4px;
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  color: var(--text-primary);
  cursor: pointer;
  transition: all 0.15s ease;
}

.brush-chip:hover {
  border-color: var(--accent-primary);
}

.brush-chip.active {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
  color: var(--accent-primary);
  font-weight: 700;
}

.bulk-buttons {
  display: flex;
  align-items: center;
  gap: 8px;
}

.presets-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.presets-list {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.grid-scroll-wrap {
  overflow-x: auto;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
  background-color: var(--bg-surface);
  padding: 8px;
  user-select: none;
}

.matrix-grid {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 856px;
}

.grid-row {
  display: grid;
  grid-template-columns: 62px repeat(24, minmax(31px, 1fr));
  gap: 3px;
  align-items: stretch;
}

.corner-cell {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  font-weight: 600;
  color: var(--text-muted);
  background-color: var(--bg-surface-subtle);
  border-radius: 4px;
  padding: 4px;
}

.hour-header-btn {
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
  font-size: 11px;
  font-weight: 600;
  border-radius: 4px;
  padding: 4px 2px;
  cursor: pointer;
  transition: all 0.12s ease;
}

.hour-header-btn:not(:disabled):hover {
  border-color: var(--accent-primary);
  color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
}

.day-header-btn {
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-primary);
  font-size: 11px;
  font-weight: 600;
  border-radius: 4px;
  padding: 5px 4px;
  text-align: center;
  cursor: pointer;
  transition: all 0.12s ease;
}

.day-header-btn:not(:disabled):hover {
  border-color: var(--accent-primary);
  color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
}

.matrix-cell {
  border: 1px solid var(--border-subtle);
  border-radius: 4px;
  padding: 6px 2px;
  font-size: 11px;
  font-weight: 600;
  color: var(--text-primary);
  text-align: right;
  cursor: crosshair;
  transition: transform 0.08s ease, box-shadow 0.08s ease;
}

.matrix-cell.is-readonly {
  cursor: default;
}

.matrix-cell:not(.is-readonly):hover {
  box-shadow: 0 0 0 1.5px var(--accent-primary);
  z-index: 1;
}

.matrix-footer-legend {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.hint-text {
  font-size: 11px;
  color: var(--text-muted);
}

.legend-items {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
}

.legend-item {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 11px;
  color: var(--text-secondary);
}

.legend-swatch {
  width: 12px;
  height: 12px;
  border-radius: 3px;
  border: 1px solid var(--border-subtle);
}

.swatch-low {
  background-color: rgba(59, 130, 246, 0.25);
  border-color: rgba(59, 130, 246, 0.45);
}

.swatch-base {
  background-color: var(--bg-surface-subtle);
}

.swatch-boost {
  background-color: rgba(16, 185, 129, 0.28);
  border-color: rgba(16, 185, 129, 0.48);
}

.swatch-high {
  background-color: rgba(245, 158, 11, 0.32);
  border-color: rgba(245, 158, 11, 0.52);
}
</style>
