<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import {
  message,
  notification,
  type TableColumnsType,
  type TablePaginationConfig,
} from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import {
  ApiOutlined,
  DeleteOutlined,
  EditOutlined,
  PlusOutlined,
  ReloadOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import {
  createCredential,
  deleteCredential,
  fetchCredentials,
  fetchPlatforms,
  testCredential,
  updateCredential,
} from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type {
  AdPlatformItem,
  CredentialUpsertPayload,
  PlatformCredentialItem,
} from '@/types/phase1';
import { dayjs, formatDateTime } from '@/utils/dayjs';

const AUTH_TYPE_OPTIONS = [
  { value: 'oauth2', label: 'OAuth 2.0 (oauth2)' },
  { value: 'api_key', label: 'API Key (api_key)' },
] as const;

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const saving = ref(false);
const testingId = ref<number | null>(null);
const deletingId = ref<number | null>(null);
const credentials = ref<PlatformCredentialItem[]>([]);
const platforms = ref<AdPlatformItem[]>([]);
const total = ref(0);

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);

const filters = reactive<{
  keyword: string;
  platform_id: number | undefined;
  status: string | undefined;
  page: number;
  per_page: number;
}>({
  keyword: '',
  platform_id: undefined,
  status: undefined,
  page: 1,
  per_page: 20,
});

const drawerOpen = ref(false);
const editingRecord = ref<PlatformCredentialItem | null>(null);
const formRef = ref<FormInstance>();

const formState = reactive<{
  platform_id: number | undefined;
  name: string;
  auth_type: string;
  client_id: string;
  client_secret: string;
  refresh_token: string;
  expires_at: string | undefined;
  status: string;
}>({
  platform_id: undefined,
  name: '',
  auth_type: 'oauth2',
  client_id: '',
  client_secret: '',
  refresh_token: '',
  expires_at: undefined,
  status: 'active',
});

const isEditMode = computed(() => editingRecord.value !== null);

const platformMap = computed<Record<number, AdPlatformItem>>(() => {
  const map: Record<number, AdPlatformItem> = {};
  for (const item of platforms.value) {
    map[item.id] = item;
  }
  return map;
});

const platformOptions = computed(() =>
  platforms.value.map((p) => ({
    value: p.id,
    label: `${p.name} (${p.code})`,
  })),
);

const statusOptions = computed(() => [
  { value: 'active', label: t('settings.credentials.statuses.active') },
  { value: 'invalid', label: t('settings.credentials.statuses.invalid') },
  { value: 'expired', label: t('settings.credentials.statuses.expired') },
  { value: 'inactive', label: t('settings.credentials.statuses.inactive') },
]);

const paginationConfig = computed<TablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (count: number) => t('common.total', { total: count }),
}));

const canTest = computed(() => authStore.hasPermission('settings.credentials.test'));
const canManage = computed(() => authStore.hasPermission('settings.credentials.manage'));

const columns = computed<TableColumnsType<PlatformCredentialItem>>(() => {
  const base: TableColumnsType<PlatformCredentialItem> = [
    {
      title: t('settings.credentials.name'),
      dataIndex: 'name',
      key: 'name',
      width: 200,
    },
    {
      title: t('settings.credentials.platform'),
      dataIndex: 'platform_name',
      key: 'platform_name',
      width: 150,
    },
    {
      title: t('settings.credentials.authType'),
      dataIndex: 'auth_type',
      key: 'auth_type',
      width: 110,
    },
    {
      title: t('settings.credentials.maskedCredentials'),
      dataIndex: 'masked_credentials',
      key: 'masked_credentials',
      width: 280,
    },
    {
      title: t('common.status'),
      dataIndex: 'status',
      key: 'status',
      width: 110,
    },
    {
      title: t('settings.credentials.expiresAt'),
      dataIndex: 'expires_at',
      key: 'expires_at',
      width: 170,
    },
    {
      title: t('settings.credentials.lastVerifiedAt'),
      dataIndex: 'last_verified_at',
      key: 'last_verified_at',
      width: 170,
    },
  ];

  if (canTest.value || canManage.value) {
    base.push({
      title: t('common.actions'),
      key: 'actions',
      width: 250,
      fixed: 'right',
    });
  }

  return base;
});

const formRules = computed<Record<string, Rule[]>>(() => ({
  platform_id: [
    { required: true, message: t('settings.credentials.platform'), trigger: 'change' },
  ],
  name: [
    { required: true, message: t('settings.credentials.namePlaceholder'), trigger: 'blur' },
  ],
  auth_type: [
    { required: true, message: t('settings.credentials.authType'), trigger: 'change' },
  ],
  client_id:
    !isEditMode.value && formState.auth_type === 'oauth2'
      ? [{ required: true, message: t('settings.credentials.clientId'), trigger: 'blur' }]
      : [],
  client_secret:
    !isEditMode.value && formState.auth_type === 'oauth2'
      ? [{ required: true, message: t('settings.credentials.clientSecret'), trigger: 'blur' }]
      : [],
  refresh_token:
    !isEditMode.value && formState.auth_type === 'api_key'
      ? [
          {
            validator: (_rule: Rule, value: string) => {
              if ((value ?? '').trim() || formState.client_id.trim()) {
                return Promise.resolve();
              }
              return Promise.reject(t('settings.credentials.refreshToken'));
            },
            trigger: 'blur',
          },
        ]
      : [],
}));

function asCredential(record: unknown): PlatformCredentialItem {
  return record as PlatformCredentialItem;
}

function resolvePlatformName(record: PlatformCredentialItem): string {
  return record.platform_name || platformMap.value[record.platform_id]?.name || `#${record.platform_id}`;
}

function resolveStatusColor(status: string): string {
  switch (status) {
    case 'active':
      return 'success';
    case 'invalid':
      return 'error';
    case 'expired':
      return 'warning';
    default:
      return 'default';
  }
}

function resolveStatusLabel(status: string): string {
  const known = ['active', 'invalid', 'expired', 'inactive'];
  if (known.includes(status)) {
    return t(`settings.credentials.statuses.${status}`);
  }
  return status;
}

function maskedEntries(record: PlatformCredentialItem): Array<{ key: string; value: string }> {
  const raw = record.masked_credentials;
  if (!raw || typeof raw !== 'object') {
    return [];
  }
  return Object.entries(raw).map(([key, value]) => ({
    key,
    value: String(value ?? ''),
  }));
}

async function loadPlatformsList(): Promise<void> {
  try {
    platforms.value = await fetchPlatforms();
  } catch {
    platforms.value = [];
  }
}

async function loadCredentials(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchCredentials({
      page: filters.page,
      per_page: filters.per_page,
      keyword: filters.keyword.trim() || undefined,
      platform_id: filters.platform_id,
      status: filters.status,
    });
    credentials.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadCredentials();
}

function handleReset(): void {
  filters.keyword = '';
  filters.platform_id = undefined;
  filters.status = undefined;
  filters.page = 1;
  void loadCredentials();
}

function handleTableChange(pagination: TablePaginationConfig): void {
  filters.page = pagination.current ?? 1;
  filters.per_page = pagination.pageSize ?? 20;
  void loadCredentials();
}

function openCreateDrawer(): void {
  editingRecord.value = null;
  formState.platform_id = platforms.value.find((p) => p.is_enabled)?.id ?? platforms.value[0]?.id;
  formState.name = '';
  formState.auth_type = 'oauth2';
  formState.client_id = '';
  formState.client_secret = '';
  formState.refresh_token = '';
  formState.expires_at = undefined;
  formState.status = 'active';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function formatApiError(err: unknown): string {
  const apiErr = extractApiError(err);
  if (apiErr.errors) {
    const firstList = Object.values(apiErr.errors)[0];
    if (firstList && firstList.length > 0) {
      return firstList[0];
    }
  }
  return apiErr.message || t('common.requestFailed');
}

function openEditDrawer(record: PlatformCredentialItem): void {
  editingRecord.value = record;
  formState.platform_id = record.platform_id;
  formState.name = record.name;
  formState.auth_type = record.auth_type || 'oauth2';
  formState.client_id = '';
  formState.client_secret = '';
  formState.refresh_token = '';
  if (record.expires_at && dayjs.utc(record.expires_at).isValid()) {
    formState.expires_at = dayjs.utc(record.expires_at).tz(appStore.timezone).format('YYYY-MM-DD HH:mm:ss');
  } else {
    formState.expires_at = undefined;
  }
  formState.status = record.status;
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function buildNonEmptyCredentialsPayload(): Record<string, string> {
  const creds: Record<string, string> = {};
  if (formState.client_id.trim() !== '') {
    creds.client_id = formState.client_id.trim();
  }
  if (formState.client_secret.trim() !== '') {
    creds.client_secret = formState.client_secret.trim();
  }
  if (formState.refresh_token.trim() !== '') {
    creds.refresh_token = formState.refresh_token.trim();
  }
  return creds;
}

function resolveExpiresAtUtcIso(): string | null {
  if (!formState.expires_at) {
    return null;
  }
  const parsed = dayjs.tz(formState.expires_at, 'YYYY-MM-DD HH:mm:ss', appStore.timezone);
  if (!parsed.isValid()) {
    return formState.expires_at;
  }
  return parsed.utc().toISOString();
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
  if (!formState.platform_id) {
    return;
  }

  const credsPayload = buildNonEmptyCredentialsPayload();
  const expiresAtIso = resolveExpiresAtUtcIso();

  saving.value = true;
  try {
    if (editingRecord.value) {
      const payload: Partial<CredentialUpsertPayload> = {
        platform_id: formState.platform_id,
        name: formState.name.trim(),
        auth_type: formState.auth_type,
        status: formState.status,
        expires_at: expiresAtIso,
      };
      if (Object.keys(credsPayload).length > 0) {
        payload.credentials = credsPayload;
      }
      await updateCredential(editingRecord.value.id, payload);
      message.success(t('common.updateSuccess'));
    } else {
      if (Object.keys(credsPayload).length === 0) {
        message.error(t('common.validationFailed'));
        saving.value = false;
        return;
      }
      const payload: CredentialUpsertPayload = {
        platform_id: formState.platform_id,
        name: formState.name.trim(),
        auth_type: formState.auth_type,
        credentials: credsPayload,
        status: formState.status,
        expires_at: expiresAtIso,
      };
      await createCredential(payload);
      message.success(t('common.createSuccess'));
    }

    drawerOpen.value = false;
    await loadCredentials();
  } catch (err: unknown) {
    message.error(formatApiError(err));
  } finally {
    saving.value = false;
  }
}

async function handleTestConnection(record: PlatformCredentialItem): Promise<void> {
  if (testingId.value !== null) {
    return;
  }
  testingId.value = record.id;
  try {
    const result = await testCredential(record.id);
    const checkedAt = formatDateTime(
      result.checked_at ?? new Date().toISOString(),
      appStore.timezone,
    );
    const latency = typeof result.latency_ms === 'number' ? `${result.latency_ms} ms` : '--';
    const description = `${result.message ? `${result.message} · ` : ''}${latency} · ${checkedAt}`;

    if (result.success) {
      notification.success({
        message: `${t('settings.credentials.testSuccess')} (${record.name})`,
        description,
        duration: 5,
      });
    } else {
      notification.error({
        message: `${t('settings.credentials.testFailed')} (${record.name})`,
        description,
        duration: 6,
      });
    }

    await loadCredentials();
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    notification.error({
      message: `${t('settings.credentials.testFailed')} (${record.name})`,
      description: apiErr.message || t('common.requestFailed'),
      duration: 6,
    });
    await loadCredentials();
  } finally {
    testingId.value = null;
  }
}

async function handleDelete(record: PlatformCredentialItem): Promise<void> {
  if (deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteCredential(record.id);
    message.success(t('common.deleteSuccess'));
    if (credentials.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadCredentials();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

onMounted(async () => {
  await loadPlatformsList();
  await loadCredentials();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('settings.credentials.title') }}</h1>
        <p class="page-header-subtitle">{{ t('settings.credentials.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button
          size="small"
          :disabled="requiresTenantSelection"
          :loading="loading"
          @click="loadCredentials"
        >
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <a-button
          v-permission="'settings.credentials.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('settings.credentials.create') }}
        </a-button>
      </div>
    </div>

    <div v-if="requiresTenantSelection" class="b2b-card tenant-required-card">
      <a-alert
        type="info"
        show-icon
        :message="t('layout.tenantSwitcher')"
        :description="
          appStore.locale === 'zh-CN'
            ? '当前处于平台全局视角，请先选择一个租户工作区以管理其 API 凭证。'
            : 'You are in Platform Scope. Select a tenant workspace below to manage its API credentials.'
        "
      />
      <div v-if="authStore.availableTenants.length > 0" class="quick-tenants-row">
        <a-button
          v-for="tenant in authStore.availableTenants"
          :key="tenant.id"
          size="small"
          type="primary"
          ghost
          :loading="authStore.switchingTenant"
          @click="handleSwitchTenant(tenant.id)"
        >
          {{ tenant.name }} ({{ tenant.code }})
        </a-button>
      </div>
    </div>

    <template v-else>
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
            v-model:value="filters.platform_id"
            :options="platformOptions"
            :placeholder="t('settings.credentials.platform')"
            allow-clear
            size="small"
            class="filter-select"
          />
          <a-select
            v-model:value="filters.status"
            :options="statusOptions"
            :placeholder="t('common.status')"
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
          :data-source="credentials"
          :loading="loading"
          :pagination="paginationConfig"
          row-key="id"
          size="small"
          :scroll="{ x: 1320 }"
          @change="handleTableChange"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'name'">
              <span class="cred-name">{{ asCredential(record).name }}</span>
            </template>

            <template v-else-if="column.key === 'platform_name'">
              {{ resolvePlatformName(asCredential(record)) }}
            </template>

            <template v-else-if="column.key === 'auth_type'">
              <a-tag color="geekblue" class="mono-text">{{ asCredential(record).auth_type }}</a-tag>
            </template>

            <template v-else-if="column.key === 'masked_credentials'">
              <div class="masked-tags-wrap">
                <template v-if="maskedEntries(asCredential(record)).length > 0">
                  <a-tag
                    v-for="entry in maskedEntries(asCredential(record))"
                    :key="entry.key"
                    class="mono-text masked-tag"
                  >
                    {{ entry.key }}: {{ entry.value }}
                  </a-tag>
                </template>
                <span v-else class="muted-text">{{ t('common.none') }}</span>
              </div>
            </template>

            <template v-else-if="column.key === 'status'">
              <a-tag :color="resolveStatusColor(asCredential(record).status)">
                {{ resolveStatusLabel(asCredential(record).status) }}
              </a-tag>
            </template>

            <template v-else-if="column.key === 'expires_at'">
              <span class="tabular-nums">
                {{ formatDateTime(asCredential(record).expires_at, appStore.timezone) }}
              </span>
            </template>

            <template v-else-if="column.key === 'last_verified_at'">
              <span class="tabular-nums">
                {{ formatDateTime(asCredential(record).last_verified_at, appStore.timezone) }}
              </span>
            </template>

            <template v-else-if="column.key === 'actions'">
              <div class="row-actions">
                <a-button
                  v-permission="'settings.credentials.test'"
                  type="link"
                  size="small"
                  :loading="testingId === asCredential(record).id"
                  @click="handleTestConnection(asCredential(record))"
                >
                  <template #icon><ApiOutlined /></template>
                  {{
                    testingId === asCredential(record).id
                      ? t('settings.credentials.testing')
                      : t('settings.credentials.testConnection')
                  }}
                </a-button>

                <a-button
                  v-permission="'settings.credentials.manage'"
                  type="link"
                  size="small"
                  @click="openEditDrawer(asCredential(record))"
                >
                  <template #icon><EditOutlined /></template>
                  {{ t('common.edit') }}
                </a-button>

                <span v-permission="'settings.credentials.manage'">
                  <a-popconfirm
                    :title="t('common.confirmDelete', { name: asCredential(record).name })"
                    :ok-text="t('common.confirm')"
                    :cancel-text="t('common.cancel')"
                    @confirm="handleDelete(asCredential(record))"
                  >
                    <a-button
                      type="link"
                      size="small"
                      danger
                      :loading="deletingId === asCredential(record).id"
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
    </template>

    <a-drawer
      v-model:open="drawerOpen"
      :title="isEditMode ? t('settings.credentials.edit') : t('settings.credentials.create')"
      :width="520"
      :destroy-on-close="true"
    >
      <a-alert
        v-if="isEditMode"
        type="info"
        show-icon
        :message="t('settings.credentials.secretEditHint')"
        class="secret-hint-alert"
      />

      <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
        <a-form-item :label="t('settings.credentials.platform')" name="platform_id">
          <a-select
            v-model:value="formState.platform_id"
            :options="platformOptions"
            :disabled="isEditMode"
          />
        </a-form-item>

        <a-form-item :label="t('settings.credentials.name')" name="name">
          <a-input
            v-model:value="formState.name"
            :placeholder="t('settings.credentials.namePlaceholder')"
          />
        </a-form-item>

        <div class="form-grid-2">
          <a-form-item :label="t('settings.credentials.authType')" name="auth_type">
            <a-select v-model:value="formState.auth_type" :options="[...AUTH_TYPE_OPTIONS]" />
          </a-form-item>

          <a-form-item :label="t('common.status')" name="status">
            <a-select v-model:value="formState.status" :options="statusOptions" />
          </a-form-item>
        </div>

        <a-form-item :label="t('settings.credentials.clientId')" name="client_id">
          <a-input
            v-model:value="formState.client_id"
            autocomplete="off"
            class="mono-text"
          />
        </a-form-item>

        <a-form-item :label="t('settings.credentials.clientSecret')" name="client_secret">
          <a-input-password
            v-model:value="formState.client_secret"
            autocomplete="new-password"
            class="mono-text"
          />
        </a-form-item>

        <a-form-item :label="t('settings.credentials.refreshToken')" name="refresh_token">
          <a-input-password
            v-model:value="formState.refresh_token"
            autocomplete="new-password"
            class="mono-text"
          />
        </a-form-item>

        <a-form-item :label="t('settings.credentials.expiresAt')" name="expires_at">
          <a-date-picker
            v-model:value="formState.expires_at"
            show-time
            format="YYYY-MM-DD HH:mm:ss"
            value-format="YYYY-MM-DD HH:mm:ss"
            style="width: 100%"
          />
        </a-form-item>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button
            v-permission="'settings.credentials.manage'"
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

.tenant-required-card {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.quick-tenants-row {
  display: flex;
  flex-wrap: wrap;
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
  width: 170px;
}

.filter-select-sm {
  width: 130px;
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.cred-name {
  font-weight: 500;
}

.masked-tags-wrap {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.masked-tag {
  margin: 0;
  font-size: 11px;
}

.muted-text {
  color: var(--text-muted);
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
  flex-wrap: wrap;
}

.secret-hint-alert {
  margin-bottom: 14px;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
