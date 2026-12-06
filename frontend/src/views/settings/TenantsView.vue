<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message, type TableColumnsType, type TablePaginationConfig } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import {
  DeleteOutlined,
  EditOutlined,
  PlusOutlined,
  ReloadOutlined,
  SearchOutlined,
  SwapOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import { createTenant, deleteTenant, fetchTenants, updateTenant } from '@/api/tenants';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { TenantItem, TenantUpsertPayload } from '@/types/phase1';
import { formatDateTime, TIMEZONE_OPTIONS } from '@/utils/dayjs';

const CURRENCY_OPTIONS = ['USD', 'CAD', 'MXN', 'EUR', 'GBP', 'CNY'] as const;

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const saving = ref(false);
const switchingId = ref<number | null>(null);
const deletingId = ref<number | null>(null);
const items = ref<TenantItem[]>([]);
const total = ref(0);

const filters = reactive<{
  keyword: string;
  status: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  status: undefined,
  page: 1,
  per_page: 20,
});

const drawerOpen = ref(false);
const editingRecord = ref<TenantItem | null>(null);
const formRef = ref<FormInstance>();

const formState = reactive<{
  code: string;
  name: string;
  status: string;
  default_currency: string;
  default_timezone: string;
  settingsJson: string;
}>({
  code: '',
  name: '',
  status: 'active',
  default_currency: 'USD',
  default_timezone: 'America/Los_Angeles',
  settingsJson: '',
});

const isEditMode = computed(() => editingRecord.value !== null);

const timezoneOptions = computed(() =>
  TIMEZONE_OPTIONS.map((item) => ({
    value: item.value,
    label: appStore.locale === 'zh-CN' ? item.labelZh : item.labelEn,
  })),
);

const currencyOptions = computed(() =>
  CURRENCY_OPTIONS.map((code) => ({
    value: code,
    label: code,
  })),
);

const statusOptions = computed(() => [
  { value: 'active', label: t('common.active') },
  { value: 'inactive', label: t('common.inactive') },
  { value: 'suspended', label: t('common.suspended') },
]);

const paginationConfig = computed<TablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (count: number) => t('common.total', { total: count }),
}));

const columns = computed<TableColumnsType<TenantItem>>(() => [
  {
    title: t('settings.tenants.code'),
    dataIndex: 'code',
    key: 'code',
    width: 170,
  },
  {
    title: t('settings.tenants.name'),
    dataIndex: 'name',
    key: 'name',
    width: 220,
  },
  {
    title: t('common.status'),
    dataIndex: 'status',
    key: 'status',
    width: 120,
  },
  {
    title: t('settings.tenants.defaultCurrency'),
    dataIndex: 'default_currency',
    key: 'default_currency',
    width: 130,
  },
  {
    title: t('settings.tenants.defaultTimezone'),
    dataIndex: 'default_timezone',
    key: 'default_timezone',
    width: 190,
  },
  {
    title: t('common.updatedAt'),
    dataIndex: 'updated_at',
    key: 'updated_at',
    width: 180,
  },
  {
    title: t('common.actions'),
    key: 'actions',
    width: 250,
    fixed: 'right',
  },
]);

const formRules = computed<Record<string, Rule[]>>(() => ({
  code: isEditMode.value
    ? []
    : [
        { required: true, message: t('settings.tenants.codePlaceholder'), trigger: 'blur' },
        {
          pattern: /^[a-z0-9][a-z0-9_-]*$/i,
          message: t('common.validationFailed'),
          trigger: 'blur',
        },
      ],
  name: [{ required: true, message: t('settings.tenants.namePlaceholder'), trigger: 'blur' }],
  status: [{ required: true, message: t('common.status'), trigger: 'change' }],
  default_currency: [
    { required: true, message: t('settings.tenants.defaultCurrency'), trigger: 'change' },
  ],
  default_timezone: [
    { required: true, message: t('settings.tenants.defaultTimezone'), trigger: 'change' },
  ],
  settingsJson: [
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
                ? '高级配置必须是有效的 JSON 对象'
                : 'Settings must be a valid JSON object',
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

function asTenant(record: unknown): TenantItem {
  return record as TenantItem;
}

function resolveStatusColor(status: string): string {
  switch (status) {
    case 'active':
      return 'success';
    case 'suspended':
      return 'warning';
    default:
      return 'default';
  }
}

function resolveStatusLabel(status: string): string {
  switch (status) {
    case 'active':
      return t('common.active');
    case 'inactive':
      return t('common.inactive');
    case 'suspended':
      return t('common.suspended');
    default:
      return status;
  }
}

async function loadTenants(): Promise<void> {
  if (loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchTenants({
      page: filters.page,
      per_page: filters.per_page,
      keyword: filters.keyword.trim() || undefined,
      status: filters.status || undefined,
    });
    items.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadTenants();
}

function handleReset(): void {
  filters.keyword = '';
  filters.status = undefined;
  filters.page = 1;
  void loadTenants();
}

function handleTableChange(pagination: TablePaginationConfig): void {
  filters.page = pagination.current ?? 1;
  filters.per_page = pagination.pageSize ?? 20;
  void loadTenants();
}

function openCreateDrawer(): void {
  editingRecord.value = null;
  formState.code = '';
  formState.name = '';
  formState.status = 'active';
  formState.default_currency = 'USD';
  formState.default_timezone = 'America/Los_Angeles';
  formState.settingsJson = '';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: TenantItem): void {
  editingRecord.value = record;
  formState.code = record.code;
  formState.name = record.name;
  formState.status = record.status;
  formState.default_currency = record.default_currency;
  formState.default_timezone = record.default_timezone;
  formState.settingsJson =
    record.settings && Object.keys(record.settings).length > 0
      ? JSON.stringify(record.settings, null, 2)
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

  let parsedSettings: Record<string, unknown> | null = null;
  const trimmedJson = formState.settingsJson.trim();
  if (trimmedJson) {
    parsedSettings = JSON.parse(trimmedJson) as Record<string, unknown>;
  }

  saving.value = true;
  try {
    if (editingRecord.value) {
      const payload: Partial<TenantUpsertPayload> = {
        name: formState.name.trim(),
        status: formState.status,
        default_currency: formState.default_currency,
        default_timezone: formState.default_timezone,
        settings: parsedSettings,
      };
      await updateTenant(editingRecord.value.id, payload);
      message.success(t('common.updateSuccess'));
    } else {
      const payload: TenantUpsertPayload = {
        code: formState.code.trim().toLowerCase(),
        name: formState.name.trim(),
        status: formState.status,
        default_currency: formState.default_currency,
        default_timezone: formState.default_timezone,
        settings: parsedSettings,
      };
      await createTenant(payload);
      message.success(t('common.createSuccess'));
    }

    drawerOpen.value = false;
    await loadTenants();
    if (authStore.isPlatformAdmin) {
      await authStore.fetchMe(router).catch(() => undefined);
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: TenantItem): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteTenant(record.id);
    message.success(t('common.deleteSuccess'));
    if (authStore.selectedTenantId === record.id) {
      await authStore.switchTenant(null, router).catch(() => undefined);
    } else if (authStore.isPlatformAdmin) {
      await authStore.fetchMe(router).catch(() => undefined);
    }
    if (items.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadTenants();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

async function handleSwitchTenant(record: TenantItem): Promise<void> {
  if (!authStore.isPlatformAdmin || switchingId.value !== null) {
    return;
  }
  switchingId.value = record.id;
  try {
    await authStore.switchTenant(record.id, router);
    message.success(t('layout.switchTenantSuccess', { tenant: record.name }));
    await router.push('/overview');
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    switchingId.value = null;
  }
}

onMounted(() => {
  void loadTenants();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('settings.tenants.title') }}</h1>
        <p class="page-header-subtitle">{{ t('settings.tenants.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button size="small" :loading="loading" @click="loadTenants">
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <a-button
          v-permission="'platform.tenants.manage'"
          type="primary"
          size="small"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('settings.tenants.create') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card filter-toolbar">
      <div class="filter-controls">
        <a-input
          v-model:value="filters.keyword"
          :placeholder="t('common.keywordPlaceholder')"
          allow-clear
          size="small"
          class="filter-input"
          @press-enter="handleSearch"
        />
        <a-select
          v-model:value="filters.status"
          :options="statusOptions"
          :placeholder="t('common.status')"
          allow-clear
          size="small"
          class="filter-select"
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
        :data-source="items"
        :loading="loading"
        :pagination="paginationConfig"
        row-key="id"
        size="small"
        :scroll="{ x: 1120 }"
        @change="handleTableChange"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'code'">
            <span class="mono-text code-cell">{{ asTenant(record).code }}</span>
          </template>

          <template v-else-if="column.key === 'name'">
            <div class="name-cell">
              <span class="tenant-name-text">{{ asTenant(record).name }}</span>
              <a-tag
                v-if="authStore.selectedTenantId === asTenant(record).id"
                color="blue"
                class="active-pill"
              >
                {{ t('layout.activeTenant') }}
              </a-tag>
            </div>
          </template>

          <template v-else-if="column.key === 'status'">
            <a-tag :color="resolveStatusColor(asTenant(record).status)">
              {{ resolveStatusLabel(asTenant(record).status) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'default_currency'">
            <span class="mono-text">{{ asTenant(record).default_currency }}</span>
          </template>

          <template v-else-if="column.key === 'default_timezone'">
            <span class="mono-text">{{ asTenant(record).default_timezone }}</span>
          </template>

          <template v-else-if="column.key === 'updated_at'">
            <span class="tabular-nums">
              {{ formatDateTime(asTenant(record).updated_at, appStore.timezone) }}
            </span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <a-button
                v-if="authStore.isPlatformAdmin"
                type="link"
                size="small"
                :loading="switchingId === asTenant(record).id"
                @click="handleSwitchTenant(asTenant(record))"
              >
                <template #icon><SwapOutlined /></template>
                {{ appStore.locale === 'zh-CN' ? '进入工作区' : 'Switch to Tenant' }}
              </a-button>

              <a-button
                v-permission="'platform.tenants.manage'"
                type="link"
                size="small"
                @click="openEditDrawer(asTenant(record))"
              >
                <template #icon><EditOutlined /></template>
                {{ t('common.edit') }}
              </a-button>

              <span v-permission="'platform.tenants.manage'">
                <a-popconfirm
                  :title="t('common.confirmDelete', { name: asTenant(record).name })"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  @confirm="handleDelete(asTenant(record))"
                >
                  <a-button
                    type="link"
                    size="small"
                    danger
                    :loading="deletingId === asTenant(record).id"
                  >
                    <template #icon><DeleteOutlined /></template>
                    {{ t('common.delete') }}
                  </a-button>
                </a-popconfirm>
              </span>
            </div>
          </template>
        </template>
      </a-table>
    </div>

    <a-drawer
      v-model:open="drawerOpen"
      :title="isEditMode ? t('settings.tenants.edit') : t('settings.tenants.create')"
      :width="500"
      :destroy-on-close="true"
    >
      <a-form
        ref="formRef"
        layout="vertical"
        :model="formState"
        :rules="formRules"
      >
        <a-form-item :label="t('settings.tenants.code')" name="code">
          <a-input
            v-model:value="formState.code"
            :placeholder="t('settings.tenants.codePlaceholder')"
            :disabled="isEditMode"
            class="mono-text"
          />
        </a-form-item>

        <a-form-item :label="t('settings.tenants.name')" name="name">
          <a-input
            v-model:value="formState.name"
            :placeholder="t('settings.tenants.namePlaceholder')"
          />
        </a-form-item>

        <a-form-item :label="t('common.status')" name="status">
          <a-select v-model:value="formState.status" :options="statusOptions" />
        </a-form-item>

        <a-form-item :label="t('settings.tenants.defaultCurrency')" name="default_currency">
          <a-select
            v-model:value="formState.default_currency"
            :options="currencyOptions"
            show-search
          />
        </a-form-item>

        <a-form-item :label="t('settings.tenants.defaultTimezone')" name="default_timezone">
          <a-select v-model:value="formState.default_timezone" :options="timezoneOptions" />
        </a-form-item>

        <a-form-item :label="t('settings.tenants.settingsJson')" name="settingsJson">
          <a-textarea
            v-model:value="formState.settingsJson"
            :rows="6"
            placeholder="{}"
            class="mono-text"
          />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'platform.tenants.manage'"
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

.filter-input {
  width: 220px;
}

.filter-select {
  width: 150px;
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.code-cell {
  font-weight: 600;
  color: var(--text-primary);
}

.name-cell {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.tenant-name-text {
  font-weight: 500;
}

.active-pill {
  margin: 0;
  font-size: 11px;
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
  flex-wrap: wrap;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
