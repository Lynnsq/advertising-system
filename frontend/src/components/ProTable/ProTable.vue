<script setup lang="ts" generic="T extends Record<string, any>">
import { computed, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import type { TableColumnsType, TablePaginationConfig } from 'ant-design-vue';
import type { Key, SorterResult } from 'ant-design-vue/es/table/interface';
import {
  CloseOutlined,
  DownloadOutlined,
  DownOutlined,
  ReloadOutlined,
  SettingOutlined,
} from '@ant-design/icons-vue';
import type {
  ExportFormat,
  ProTableColumn,
  ProTablePaginationConfig,
} from '@/types/phase2';

const props = withDefaults(
  defineProps<{
    tableKey: string;
    columns: Array<ProTableColumn<T> | ProTableColumn<any>>;
    dataSource: T[];
    loading?: boolean;
    rowKey?: string | ((record: T) => Key);
    pagination?: false | ProTablePaginationConfig;
    selectable?: boolean;
    selectedRowKeys?: Key[];
    exportable?: boolean;
    exportPermission?: string;
    exporting?: boolean;
    scrollX?: number | string | true;
    scrollY?: number | string;
    sticky?: boolean | { offsetHeader?: number };
    size?: 'small' | 'middle' | 'large';
    bordered?: boolean;
    showRefresh?: boolean;
    showColumnSettings?: boolean;
    rowClassName?: string | ((record: T, index: number) => string);
  }>(),
  {
    loading: false,
    rowKey: 'id',
    pagination: false,
    selectable: false,
    selectedRowKeys: undefined,
    exportable: true,
    exportPermission: 'exports.create',
    exporting: false,
    scrollX: 1300,
    scrollY: undefined,
    sticky: true,
    size: 'small',
    bordered: false,
    showRefresh: true,
    showColumnSettings: true,
    rowClassName: undefined,
  },
);

const emit = defineEmits<{
  change: [
    pagination: TablePaginationConfig,
    filters: Record<string, unknown>,
    sorter: SorterResult<T> | SorterResult<T>[],
  ];
  pageChange: [page: number, pageSize: number];
  refresh: [];
  export: [format: ExportFormat];
  'update:selectedRowKeys': [keys: Key[]];
  selectionChange: [keys: Key[], rows: T[]];
}>();

const { t } = useI18n();

const columnPopoverOpen = ref(false);
const internalSelectedKeys = ref<Key[]>([]);
const selectedRowCache = shallowRef<Map<Key, T>>(new Map());

const storageKey = computed(() => `adops.protable.cols.${props.tableKey}`);

function resolveColumnKey(col: ProTableColumn<any>, index: number): string {
  if (col.key !== undefined && col.key !== null && String(col.key) !== '') {
    return String(col.key);
  }
  if (typeof col.dataIndex === 'string' && col.dataIndex !== '') {
    return col.dataIndex;
  }
  if (Array.isArray(col.dataIndex) && col.dataIndex.length > 0) {
    return col.dataIndex.join('.');
  }
  return `col_${index}`;
}

function getDefaultVisibleKeys(cols: Array<ProTableColumn<any>>): string[] {
  return cols
    .map((col, idx) => ({ col, key: resolveColumnKey(col, idx) }))
    .filter(({ col }) => col.defaultVisible !== false || col.hideable === false)
    .map(({ key }) => key);
}

function readPersistedKeys(cols: Array<ProTableColumn<any>>): string[] {
  const defaults = getDefaultVisibleKeys(cols);
  const allKeys = new Set(cols.map((col, idx) => resolveColumnKey(col, idx)));
  const lockedKeys = cols
    .map((col, idx) => ({ col, key: resolveColumnKey(col, idx) }))
    .filter(({ col }) => col.hideable === false)
    .map(({ key }) => key);

  try {
    const raw = window.localStorage.getItem(storageKey.value);
    if (!raw) {
      return defaults;
    }
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return defaults;
    }
    const filtered = parsed.filter(
      (item): item is string => typeof item === 'string' && allKeys.has(item),
    );
    if (filtered.length === 0) {
      return defaults;
    }
    const resultSet = new Set<string>([...filtered, ...lockedKeys]);
    return Array.from(resultSet);
  } catch {
    return defaults;
  }
}

function writePersistedKeys(keys: string[]): void {
  try {
    window.localStorage.setItem(storageKey.value, JSON.stringify(keys));
  } catch {
    // Ignore storage failures in restricted browser environments
  }
}

const visibleColumnKeys = ref<string[]>(readPersistedKeys(props.columns));

watch(
  [() => props.tableKey, () => props.columns],
  () => {
    visibleColumnKeys.value = readPersistedKeys(props.columns);
  },
  { deep: false },
);

const columnOptions = computed(() =>
  props.columns.map((col, idx) => {
    const key = resolveColumnKey(col, idx);
    const label =
      typeof col.title === 'string' && col.title.trim() !== ''
        ? col.title
        : key;
    return {
      key,
      label,
      hideable: col.hideable !== false,
    };
  }),
);

const visibleColumns = computed<TableColumnsType<T>>(() => {
  const activeSet = new Set(visibleColumnKeys.value);
  return props.columns
    .map((col, idx) => ({ col, key: resolveColumnKey(col, idx) }))
    .filter(({ col, key }) => col.hideable === false || activeSet.has(key))
    .map(({ col, key }) => {
      const next: ProTableColumn<any> = {
        ...col,
        key,
      };
      if (col.isNumeric || col.align === 'right') {
        next.align = col.align ?? 'right';
        const existingClass = typeof col.className === 'string' ? col.className : '';
        if (!existingClass.includes('num-col')) {
          next.className = existingClass ? `${existingClass} num-col tabular-nums` : 'num-col tabular-nums';
        }
      }
      return next;
    }) as TableColumnsType<T>;
});

function toggleColumnVisibility(key: string, checked: boolean): void {
  const option = columnOptions.value.find((item) => item.key === key);
  if (!option || !option.hideable) {
    return;
  }
  const currentSet = new Set(visibleColumnKeys.value);
  if (checked) {
    currentSet.add(key);
  } else {
    currentSet.delete(key);
  }
  const next = Array.from(currentSet);
  visibleColumnKeys.value = next;
  writePersistedKeys(next);
}

function handleColumnCheckboxChange(
  key: string,
  event: { target?: { checked?: boolean } },
): void {
  toggleColumnVisibility(key, Boolean(event.target?.checked));
}

function resetColumns(): void {
  const defaults = getDefaultVisibleKeys(props.columns);
  visibleColumnKeys.value = defaults;
  try {
    window.localStorage.removeItem(storageKey.value);
  } catch {
    writePersistedKeys(defaults);
  }
}

function resolveRowKeyValue(record: T): Key {
  if (typeof props.rowKey === 'function') {
    return props.rowKey(record);
  }
  const raw = record[props.rowKey];
  if (typeof raw === 'string' || typeof raw === 'number') {
    return raw;
  }
  return String(raw ?? '');
}

watch(
  () => props.dataSource,
  (rows) => {
    const nextMap = new Map(selectedRowCache.value);
    for (const row of rows) {
      const k = resolveRowKeyValue(row);
      if (nextMap.has(k)) {
        nextMap.set(k, row);
      }
    }
    selectedRowCache.value = nextMap;
  },
  { deep: false },
);

const activeSelectedKeys = computed<Key[]>(() =>
  props.selectedRowKeys !== undefined ? props.selectedRowKeys : internalSelectedKeys.value,
);

const activeSelectedRows = computed<T[]>(() => {
  const byKey = new Map<Key, T>();
  for (const [k, v] of selectedRowCache.value.entries()) {
    byKey.set(k, v);
  }
  for (const row of props.dataSource) {
    byKey.set(resolveRowKeyValue(row), row);
  }
  return activeSelectedKeys.value
    .map((key) => byKey.get(key))
    .filter((row): row is T => row !== undefined);
});

const tableRowSelection = computed(() => {
  if (!props.selectable) {
    return undefined;
  }
  return {
    selectedRowKeys: activeSelectedKeys.value,
    preserveSelectedRowKeys: true,
    onChange: (keys: Key[], rows: T[]) => {
      internalSelectedKeys.value = keys;
      const nextCache = new Map(selectedRowCache.value);
      for (const row of rows) {
        nextCache.set(resolveRowKeyValue(row), row);
      }
      const keySet = new Set(keys);
      for (const k of Array.from(nextCache.keys())) {
        if (!keySet.has(k)) {
          nextCache.delete(k);
        }
      }
      selectedRowCache.value = nextCache;
      emit('update:selectedRowKeys', keys);
      emit('selectionChange', keys, rows);
    },
  };
});

function clearSelection(): void {
  internalSelectedKeys.value = [];
  selectedRowCache.value = new Map();
  emit('update:selectedRowKeys', []);
  emit('selectionChange', [], []);
}

const antdPagination = computed<false | TablePaginationConfig>(() => {
  if (props.pagination === false) {
    return false;
  }
  return {
    current: props.pagination.current,
    pageSize: props.pagination.pageSize,
    total: props.pagination.total,
    showSizeChanger: true,
    pageSizeOptions: props.pagination.pageSizeOptions ?? ['10', '20', '50', '100'],
    showTotal: (count: number) => t('common.total', { total: count }),
  };
});

const tableScroll = computed(() => {
  const scroll: { x?: number | string | true; y?: number | string } = {};
  if (props.scrollX !== undefined) {
    scroll.x = props.scrollX;
  }
  if (props.scrollY !== undefined) {
    scroll.y = props.scrollY;
  }
  return scroll;
});

function handleTableChange(
  pag: TablePaginationConfig,
  filters: Record<string, unknown>,
  sorter: SorterResult<T> | SorterResult<T>[],
): void {
  emit('change', pag, filters, sorter);
  if (pag.current !== undefined || pag.pageSize !== undefined) {
    emit(
      'pageChange',
      pag.current ?? (props.pagination ? props.pagination.current : 1),
      pag.pageSize ?? (props.pagination ? props.pagination.pageSize : 20),
    );
  }
}

function handleExportMenuClick(info: { key: string | number }): void {
  const fmt = info.key === 'xlsx' ? 'xlsx' : 'csv';
  emit('export', fmt);
}
</script>

<template>
  <div class="pro-table-container">
    <div v-if="$slots.filters || $slots.actions || exportable || showColumnSettings || showRefresh" class="b2b-card pro-toolbar">
      <div class="toolbar-left">
        <slot name="filters" />
      </div>

      <div class="toolbar-right">
        <slot name="actions" />

        <a-dropdown v-if="exportable" v-permission="exportPermission" :disabled="exporting">
          <a-button size="small" :loading="exporting">
            <template #icon><DownloadOutlined /></template>
            {{ t('proTable.export') }}
            <DownOutlined />
          </a-button>
          <template #overlay>
            <a-menu @click="handleExportMenuClick">
              <a-menu-item key="csv">{{ t('proTable.exportCsv') }}</a-menu-item>
              <a-menu-item key="xlsx">{{ t('proTable.exportXlsx') }}</a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>

        <a-popover
          v-if="showColumnSettings"
          v-model:open="columnPopoverOpen"
          trigger="click"
          placement="bottomRight"
        >
          <template #title>
            <div class="col-popover-header">
              <span>{{ t('proTable.columnsTitle') }}</span>
              <a-button type="link" size="small" @click="resetColumns">
                {{ t('proTable.resetColumns') }}
              </a-button>
            </div>
          </template>
          <template #content>
            <div class="col-popover-list">
              <label v-for="colOpt in columnOptions" :key="colOpt.key" class="col-popover-item">
                <a-checkbox
                  :checked="visibleColumnKeys.includes(colOpt.key) || !colOpt.hideable"
                  :disabled="!colOpt.hideable"
                  @change="handleColumnCheckboxChange(colOpt.key, $event)"
                >
                  <span>{{ colOpt.label }}</span>
                </a-checkbox>
                <span v-if="!colOpt.hideable" class="locked-hint">
                  {{ t('proTable.fixedColumnHint') }}
                </span>
              </label>
            </div>
          </template>
          <a-button size="small">
            <template #icon><SettingOutlined /></template>
            {{ t('proTable.columnsSettings') }}
          </a-button>
        </a-popover>

        <a-button
          v-if="showRefresh"
          size="small"
          :loading="loading"
          :aria-label="t('common.refresh')"
          @click="emit('refresh')"
        >
          <template #icon><ReloadOutlined /></template>
        </a-button>
      </div>
    </div>

    <div v-if="$slots['toolbar-extra']" class="b2b-card pro-toolbar-extra">
      <slot name="toolbar-extra" />
    </div>

    <div
      v-if="selectable && activeSelectedKeys.length > 0"
      class="b2b-card batch-toolbar"
    >
      <div class="batch-left">
        <span class="batch-count tabular-nums">
          {{ t('proTable.selectedCount', { count: activeSelectedKeys.length }) }}
        </span>
        <a-button type="link" size="small" class="clear-btn" @click="clearSelection">
          <template #icon><CloseOutlined /></template>
          {{ t('proTable.clearSelection') }}
        </a-button>
      </div>
      <div class="batch-actions">
        <slot
          name="batch-actions"
          :selected-row-keys="activeSelectedKeys"
          :selected-rows="activeSelectedRows"
          :clear-selection="clearSelection"
        />
      </div>
    </div>

    <div class="b2b-card table-card pro-table-card">
      <a-table
        :size="size"
        :bordered="bordered"
        :row-key="rowKey"
        :columns="visibleColumns"
        :data-source="dataSource"
        :loading="loading"
        :pagination="antdPagination"
        :row-selection="tableRowSelection"
        :scroll="tableScroll"
        :sticky="sticky"
        :row-class-name="rowClassName"
        @change="handleTableChange"
      >
        <template #emptyText>
          <slot name="emptyText">
            <a-empty :description="t('common.noData')" />
          </slot>
        </template>

        <template v-if="$slots.headerCell" #headerCell="slotProps">
          <slot name="headerCell" v-bind="slotProps" />
        </template>

        <template v-if="$slots.bodyCell" #bodyCell="slotProps">
          <slot name="bodyCell" v-bind="slotProps" />
        </template>

        <template v-if="$slots.summary" #summary>
          <slot name="summary" />
        </template>
      </a-table>
    </div>
  </div>
</template>

<style scoped>
.pro-table-container {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.pro-toolbar {
  padding: 12px 16px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.toolbar-left {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  flex: 1 1 auto;
  min-width: 0;
}

.toolbar-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}

.pro-toolbar-extra {
  padding: 8px 16px;
}

.batch-toolbar {
  padding: 8px 16px;
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.batch-left {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.batch-count {
  font-size: 13px;
  font-weight: 600;
  color: var(--accent-primary);
}

.clear-btn {
  padding: 0 4px;
}

.batch-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.pro-table-card {
  padding: 12px 16px;
}

.pro-table-card :deep(.ant-table-cell.num-col) {
  text-align: right;
  font-variant-numeric: tabular-nums;
  font-feature-settings: 'tnum';
}

.col-popover-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  min-width: 210px;
}

.col-popover-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  max-height: 280px;
  overflow-y: auto;
  min-width: 220px;
}

.col-popover-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 2px 0;
}

.locked-hint {
  font-size: 11px;
  color: var(--text-muted);
}
</style>
