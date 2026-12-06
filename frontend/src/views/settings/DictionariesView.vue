<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { message, type TableColumnsType, type TablePaginationConfig } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import {
  DeleteOutlined,
  EditOutlined,
  PlusOutlined,
  ReloadOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import {
  createDictionary,
  deleteDictionary,
  fetchDictionaries,
  updateDictionary,
} from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { DictionaryUpsertPayload, SystemDictionaryItem } from '@/types/phase1';

const DEFAULT_GROUPS = ['marketplace', 'seller_type', 'currency', 'timezone'] as const;

const { t } = useI18n();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const saving = ref(false);
const deletingId = ref<number | null>(null);
const dictionaries = ref<SystemDictionaryItem[]>([]);
const total = ref(0);

const filters = reactive<{
  group_code: string;
  keyword: string;
  is_active: string | undefined;
  page: number;
  per_page: number;
}>({
  group_code: '',
  keyword: '',
  is_active: undefined,
  page: 1,
  per_page: 20,
});

const drawerOpen = ref(false);
const editingRecord = ref<SystemDictionaryItem | null>(null);
const formRef = ref<FormInstance>();

const formState = reactive<{
  group_code: string;
  item_key: string;
  label_zh: string;
  label_en: string;
  sort_order: number;
  is_active: boolean;
  extraJson: string;
}>({
  group_code: 'marketplace',
  item_key: '',
  label_zh: '',
  label_en: '',
  sort_order: 10,
  is_active: true,
  extraJson: '',
});

const isEditMode = computed(() => editingRecord.value !== null);
const canManage = computed(() => authStore.hasPermission('settings.dictionaries.manage'));

const groupCodeOptions = computed(() => {
  const set = new Set<string>(DEFAULT_GROUPS);
  for (const item of dictionaries.value) {
    if (item.group_code) {
      set.add(item.group_code);
    }
  }
  return Array.from(set).map((code) => ({
    value: code,
    label: code,
  }));
});

const activeFilterOptions = computed(() => [
  { value: 'true', label: t('common.active') },
  { value: 'false', label: t('common.inactive') },
]);

const paginationConfig = computed<TablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (count: number) => t('common.total', { total: count }),
}));

const columns = computed<TableColumnsType<SystemDictionaryItem>>(() => {
  const base: TableColumnsType<SystemDictionaryItem> = [
    {
      title: t('settings.dictionaries.groupCode'),
      dataIndex: 'group_code',
      key: 'group_code',
      width: 150,
    },
    {
      title: t('settings.dictionaries.itemKey'),
      dataIndex: 'item_key',
      key: 'item_key',
      width: 180,
    },
    {
      title: t('settings.dictionaries.labelZh'),
      dataIndex: 'label_zh',
      key: 'label_zh',
      width: 180,
    },
    {
      title: t('settings.dictionaries.labelEn'),
      dataIndex: 'label_en',
      key: 'label_en',
      width: 210,
    },
    {
      title: t('settings.dictionaries.sortOrder'),
      dataIndex: 'sort_order',
      key: 'sort_order',
      width: 90,
      align: 'right',
      className: 'num-col',
    },
    {
      title: t('settings.dictionaries.isActive'),
      dataIndex: 'is_active',
      key: 'is_active',
      width: 100,
    },
    {
      title: t('settings.dictionaries.scope'),
      dataIndex: 'tenant_id',
      key: 'scope',
      width: 140,
    },
  ];

  if (canManage.value) {
    base.push({
      title: t('common.actions'),
      key: 'actions',
      width: 160,
      fixed: 'right',
    });
  }

  return base;
});

const formRules = computed<Record<string, Rule[]>>(() => ({
  group_code: [
    { required: true, message: t('settings.dictionaries.groupCode'), trigger: 'blur' },
  ],
  item_key: [
    { required: true, message: t('settings.dictionaries.itemKey'), trigger: 'blur' },
  ],
  label_zh: [
    { required: true, message: t('settings.dictionaries.labelZh'), trigger: 'blur' },
  ],
  label_en: [
    { required: true, message: t('settings.dictionaries.labelEn'), trigger: 'blur' },
  ],
  extraJson: [
    {
      validator: (_rule: Rule, value: string) => {
        const trimmed = (value ?? '').trim();
        if (!trimmed) {
          return Promise.resolve();
        }
        try {
          const parsed: unknown = JSON.parse(trimmed);
          if (typeof parsed !== 'object' || parsed === null || Array.isArray(parsed)) {
            return Promise.reject(
              appStore.locale === 'zh-CN'
                ? '扩展属性必须是有效的 JSON 对象'
                : 'Extra attributes must be a valid JSON object',
            );
          }
          return Promise.resolve();
        } catch {
          return Promise.reject(
            appStore.locale === 'zh-CN' ? 'JSON 格式无效' : 'Invalid JSON syntax',
          );
        }
      },
      trigger: 'blur',
    },
  ],
}));

function asDictionary(record: unknown): SystemDictionaryItem {
  return record as SystemDictionaryItem;
}

function isGlobalRow(record: SystemDictionaryItem): boolean {
  return record.tenant_id === null;
}

function canMutateRow(record: SystemDictionaryItem): boolean {
  if (!canManage.value) {
    return false;
  }
  if (isGlobalRow(record)) {
    return authStore.isPlatformAdmin;
  }
  return true;
}

async function loadDictionaries(): Promise<void> {
  if (loading.value) {
    return;
  }
  loading.value = true;
  try {
    let isActiveParam: boolean | undefined;
    if (filters.is_active === 'true') {
      isActiveParam = true;
    } else if (filters.is_active === 'false') {
      isActiveParam = false;
    }

    const res = await fetchDictionaries({
      page: filters.page,
      per_page: filters.per_page,
      group_code: filters.group_code.trim() || undefined,
      keyword: filters.keyword.trim() || undefined,
      is_active: isActiveParam,
    });
    dictionaries.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadDictionaries();
}

function handleReset(): void {
  filters.group_code = '';
  filters.keyword = '';
  filters.is_active = undefined;
  filters.page = 1;
  void loadDictionaries();
}

function handleTableChange(pagination: TablePaginationConfig): void {
  filters.page = pagination.current ?? 1;
  filters.per_page = pagination.pageSize ?? 20;
  void loadDictionaries();
}

function openCreateDrawer(): void {
  editingRecord.value = null;
  formState.group_code = filters.group_code.trim() || 'marketplace';
  formState.item_key = '';
  formState.label_zh = '';
  formState.label_en = '';
  formState.sort_order = 10;
  formState.is_active = true;
  formState.extraJson = '';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: SystemDictionaryItem): void {
  if (!canMutateRow(record)) {
    return;
  }
  editingRecord.value = record;
  formState.group_code = record.group_code;
  formState.item_key = record.item_key;
  formState.label_zh = record.label_zh;
  formState.label_en = record.label_en;
  formState.sort_order = record.sort_order;
  formState.is_active = record.is_active;
  formState.extraJson =
    record.extra && Object.keys(record.extra).length > 0
      ? JSON.stringify(record.extra, null, 2)
      : '';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

async function handleSave(): Promise<void> {
  if (saving.value) {
    return;
  }
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }

  let parsedExtra: Record<string, unknown> | null = null;
  const trimmedExtra = formState.extraJson.trim();
  if (trimmedExtra) {
    parsedExtra = JSON.parse(trimmedExtra) as Record<string, unknown>;
  }

  saving.value = true;
  try {
    const payload: DictionaryUpsertPayload = {
      group_code: formState.group_code.trim(),
      item_key: formState.item_key.trim(),
      label_zh: formState.label_zh.trim(),
      label_en: formState.label_en.trim(),
      sort_order: formState.sort_order ?? 0,
      is_active: formState.is_active,
      extra: parsedExtra,
    };

    if (editingRecord.value) {
      await updateDictionary(editingRecord.value.id, payload);
      message.success(t('common.updateSuccess'));
    } else {
      await createDictionary(payload);
      message.success(t('common.createSuccess'));
    }

    drawerOpen.value = false;
    await loadDictionaries();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: SystemDictionaryItem): Promise<void> {
  if (!canMutateRow(record) || deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteDictionary(record.id);
    message.success(t('common.deleteSuccess'));
    if (dictionaries.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadDictionaries();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

onMounted(() => {
  void loadDictionaries();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('settings.dictionaries.title') }}</h1>
        <p class="page-header-subtitle">{{ t('settings.dictionaries.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button size="small" :loading="loading" @click="loadDictionaries">
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <a-button
          v-permission="'settings.dictionaries.manage'"
          type="primary"
          size="small"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('settings.dictionaries.create') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card filter-toolbar">
      <div class="filter-controls">
        <a-auto-complete
          v-model:value="filters.group_code"
          :options="groupCodeOptions"
          :placeholder="t('settings.dictionaries.groupCode')"
          allow-clear
          size="small"
          class="filter-select"
        />
        <a-input
          v-model:value="filters.keyword"
          :placeholder="t('common.keywordPlaceholder')"
          allow-clear
          size="small"
          class="filter-input"
          @press-enter="handleSearch"
        />
        <a-select
          v-model:value="filters.is_active"
          :options="activeFilterOptions"
          :placeholder="t('settings.dictionaries.isActive')"
          allow-clear
          size="small"
          class="filter-select-sm"
        />
      </div>

      <div class="filter-actions">
        <a-button type="primary" size="small" @click="handleSearch">
          <template #icon><SearchOutlined /></template>
          {{ t('common.search') }}
        </a-button>
        <a-button size="small" @click="handleReset">
          {{ t('common.reset') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card table-card">
      <a-table
        :columns="columns"
        :data-source="dictionaries"
        :loading="loading"
        :pagination="paginationConfig"
        row-key="id"
        size="small"
        :scroll="{ x: 1120 }"
        @change="handleTableChange"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'group_code'">
            <a-tag color="geekblue" class="mono-text">
              {{ asDictionary(record).group_code }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'item_key'">
            <span class="mono-text key-cell">{{ asDictionary(record).item_key }}</span>
          </template>

          <template v-else-if="column.key === 'sort_order'">
            <span class="mono-text tabular-nums">{{ asDictionary(record).sort_order }}</span>
          </template>

          <template v-else-if="column.key === 'is_active'">
            <a-tag :color="asDictionary(record).is_active ? 'success' : 'default'">
              {{ asDictionary(record).is_active ? t('common.active') : t('common.inactive') }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'scope'">
            <a-tag :color="isGlobalRow(asDictionary(record)) ? 'purple' : 'blue'">
              {{
                isGlobalRow(asDictionary(record))
                  ? t('settings.dictionaries.globalScope')
                  : t('settings.dictionaries.tenantScope')
              }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div v-permission="'settings.dictionaries.manage'" class="row-actions">
              <a-tooltip
                :title="
                  !canMutateRow(asDictionary(record))
                    ? appStore.locale === 'zh-CN'
                      ? '仅平台超级管理员可编辑或删除全局字典项'
                      : 'Only Platform Super Admin can edit or delete global dictionary items'
                    : ''
                "
              >
                <a-button
                  type="link"
                  size="small"
                  :disabled="!canMutateRow(asDictionary(record))"
                  @click="openEditDrawer(asDictionary(record))"
                >
                  <template #icon><EditOutlined /></template>
                  {{ t('common.edit') }}
                </a-button>
              </a-tooltip>

              <a-popconfirm
                :title="t('common.confirmDelete', { name: asDictionary(record).item_key })"
                :ok-text="t('common.confirm')"
                :cancel-text="t('common.cancel')"
                :disabled="!canMutateRow(asDictionary(record))"
                @confirm="handleDelete(asDictionary(record))"
              >
                <a-button
                  type="link"
                  size="small"
                  danger
                  :disabled="!canMutateRow(asDictionary(record))"
                  :loading="deletingId === asDictionary(record).id"
                >
                  <template #icon><DeleteOutlined /></template>
                  {{ t('common.delete') }}
                </a-button>
              </a-popconfirm>
            </div>
          </template>
        </template>
      </a-table>
    </div>

    <a-drawer
      v-model:open="drawerOpen"
      :title="isEditMode ? t('settings.dictionaries.edit') : t('settings.dictionaries.create')"
      :width="500"
      :destroy-on-close="true"
    >
      <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
        <div class="form-grid-2">
          <a-form-item :label="t('settings.dictionaries.groupCode')" name="group_code">
            <a-auto-complete
              v-model:value="formState.group_code"
              :options="groupCodeOptions"
              :disabled="isEditMode"
              class="mono-text"
            />
          </a-form-item>

          <a-form-item :label="t('settings.dictionaries.itemKey')" name="item_key">
            <a-input
              v-model:value="formState.item_key"
              :disabled="isEditMode"
              class="mono-text"
            />
          </a-form-item>
        </div>

        <a-form-item :label="t('settings.dictionaries.labelZh')" name="label_zh">
          <a-input v-model:value="formState.label_zh" />
        </a-form-item>

        <a-form-item :label="t('settings.dictionaries.labelEn')" name="label_en">
          <a-input v-model:value="formState.label_en" />
        </a-form-item>

        <div class="form-grid-2">
          <a-form-item :label="t('settings.dictionaries.sortOrder')" name="sort_order">
            <a-input-number
              v-model:value="formState.sort_order"
              :min="0"
              :step="1"
              style="width: 100%"
            />
          </a-form-item>

          <a-form-item :label="t('settings.dictionaries.isActive')" name="is_active">
            <div class="switch-wrap">
              <a-switch v-model:checked="formState.is_active" />
              <span class="switch-label">
                {{ formState.is_active ? t('common.active') : t('common.inactive') }}
              </span>
            </div>
          </a-form-item>
        </div>

        <a-form-item :label="t('settings.dictionaries.extraJson')" name="extraJson">
          <a-textarea
            v-model:value="formState.extraJson"
            :rows="5"
            placeholder="{}"
            class="mono-text"
          />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'settings.dictionaries.manage'"
            type="primary"
            :loading="saving"
            @click="handleSave"
          >
            {{ t('common.save') }}
          </a-button>
        </div>
      </template>
    </a-drawer>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.filter-select {
  width: 170px;
}

.filter-input {
  width: 220px;
}

.filter-select-sm {
  width: 130px;
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.key-cell {
  font-weight: 600;
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.switch-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
  height: 32px;
}

.switch-label {
  font-size: 12px;
  color: var(--text-secondary);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
