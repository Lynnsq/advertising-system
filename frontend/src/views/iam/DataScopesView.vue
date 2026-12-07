<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message, type FormInstance, type TableColumnsType, type TablePaginationConfig } from 'ant-design-vue';
import {
  BankOutlined,
  EditOutlined,
  FilterOutlined,
  LockOutlined,
  PlusOutlined,
  ReloadOutlined,
} from '@ant-design/icons-vue';
import { extractApiError, normalizePaginatedResponse, requestGet } from '@/api/http';
import { fetchDepartments, fetchRoles, fetchUsers, upsertDataScope } from '@/api/iam';
import { fetchAdAccounts, fetchPlatforms, fetchStores } from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type {
  AdAccountItem,
  AdPlatformItem,
  DataScopeItem,
  DataScopeQuery,
  DataScopeUpsertPayload,
  DepartmentItem,
  RoleItem,
  StoreItem,
  UserProfile,
} from '@/types/phase1';
import type { DataScopeCampaignOption, DataScopeSkuOption } from '@/types/phase5';
import { formatDateTime } from '@/utils/dayjs';

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const requiresTenantContext = computed(() => authStore.isPlatformAdmin && !authStore.activeTenant);

const loading = ref(false);
const saving = ref(false);
const drawerOpen = ref(false);
const isEditingExisting = ref(false);
const formRef = ref<FormInstance>();

const dataScopes = ref<DataScopeItem[]>([]);
const roles = ref<RoleItem[]>([]);
const departments = ref<DepartmentItem[]>([]);
const users = ref<UserProfile[]>([]);
const platforms = ref<AdPlatformItem[]>([]);
const stores = ref<StoreItem[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);
const campaigns = ref<DataScopeCampaignOption[]>([]);
const skus = ref<DataScopeSkuOption[]>([]);

const pagination = reactive({
  current: 1,
  pageSize: 20,
  total: 0,
});

const filterSubjectType = ref<'role' | 'department' | 'user' | undefined>(undefined);

const formState = reactive<{
  subject_type: 'role' | 'department' | 'user';
  subject_id: number | undefined;
  scope_mode: 'all' | 'custom';
  platform_ids: number[];
  store_ids: number[];
  ad_account_ids: number[];
  sku_list: string[];
  campaign_ids: number[];
}>({
  subject_type: 'role',
  subject_id: undefined,
  scope_mode: 'custom',
  platform_ids: [],
  store_ids: [],
  ad_account_ids: [],
  sku_list: [],
  campaign_ids: [],
});

function flattenDepartments(items: DepartmentItem[], inheritedParentId: number | null = null): DepartmentItem[] {
  const flat: DepartmentItem[] = [];
  for (const item of items) {
    flat.push({
      ...item,
      parent_id: item.parent_id ?? inheritedParentId,
      children: undefined,
    });
    if (Array.isArray(item.children) && item.children.length > 0) {
      flat.push(...flattenDepartments(item.children, item.id));
    }
  }
  return flat;
}

const flatDepartments = computed(() => flattenDepartments(departments.value));

const roleMap = computed<Record<number, RoleItem>>(() => {
  const map: Record<number, RoleItem> = {};
  for (const item of roles.value) {
    map[item.id] = item;
  }
  return map;
});

const departmentMap = computed<Record<number, DepartmentItem>>(() => {
  const map: Record<number, DepartmentItem> = {};
  for (const item of flatDepartments.value) {
    map[item.id] = item;
  }
  return map;
});

const userMap = computed<Record<number, UserProfile>>(() => {
  const map: Record<number, UserProfile> = {};
  for (const item of users.value) {
    map[item.id] = item;
  }
  return map;
});

const platformMap = computed<Record<number, AdPlatformItem>>(() => {
  const map: Record<number, AdPlatformItem> = {};
  for (const item of platforms.value) {
    map[item.id] = item;
  }
  return map;
});

const storeMap = computed<Record<number, StoreItem>>(() => {
  const map: Record<number, StoreItem> = {};
  for (const item of stores.value) {
    map[item.id] = item;
  }
  return map;
});

const adAccountMap = computed<Record<number, AdAccountItem>>(() => {
  const map: Record<number, AdAccountItem> = {};
  for (const item of adAccounts.value) {
    map[item.id] = item;
  }
  return map;
});

const campaignMap = computed<Record<number, DataScopeCampaignOption>>(() => {
  const map: Record<number, DataScopeCampaignOption> = {};
  for (const item of campaigns.value) {
    map[item.id] = item;
  }
  return map;
});

const skuMap = computed<Record<string, DataScopeSkuOption>>(() => {
  const map: Record<string, DataScopeSkuOption> = {};
  for (const item of skus.value) {
    map[item.sku] = item;
  }
  return map;
});

const subjectTypeOptions = computed(() => [
  { value: 'role', label: t('iam.dataScopes.roleSubject') },
  { value: 'department', label: t('iam.dataScopes.departmentSubject') },
  { value: 'user', label: t('iam.dataScopes.userSubject') },
]);

const subjectOptions = computed(() => {
  if (formState.subject_type === 'role') {
    return roles.value.map((r) => ({
      value: r.id,
      label: r.display_name ? `${r.display_name} (${r.name})` : r.name,
    }));
  }
  if (formState.subject_type === 'department') {
    return flatDepartments.value.map((d) => ({
      value: d.id,
      label: d.name,
    }));
  }
  return users.value.map((u) => ({
    value: u.id,
    label: `${u.name} (${u.email})`,
  }));
});

const platformOptions = computed(() => {
  const list = platforms.value.map((p) => ({
    value: p.id,
    label: `${p.name} (${p.code})`,
  }));
  for (const id of formState.platform_ids) {
    if (!platformMap.value[id]) {
      list.push({ value: id, label: `Platform #${id}` });
    }
  }
  return list;
});

const storeOptions = computed(() => {
  const list = stores.value.map((s) => ({
    value: s.id,
    label: `${s.code} · ${s.name} (${s.marketplace})`,
  }));
  for (const id of formState.store_ids) {
    if (!storeMap.value[id]) {
      list.push({ value: id, label: `Store #${id}` });
    }
  }
  return list;
});

const adAccountOptions = computed(() => {
  const list = adAccounts.value.map((a) => ({
    value: a.id,
    label: `${a.external_id} · ${a.name} (${a.account_type})`,
  }));
  for (const id of formState.ad_account_ids) {
    if (!adAccountMap.value[id]) {
      list.push({ value: id, label: `AdAccount #${id}` });
    }
  }
  return list;
});

const campaignOptions = computed(() => {
  const list = campaigns.value.map((c) => ({
    value: c.id,
    label: `${c.external_id} · ${c.name} (${c.campaign_type})`,
  }));
  for (const id of formState.campaign_ids) {
    if (!campaignMap.value[id]) {
      list.push({ value: id, label: `Campaign #${id}` });
    }
  }
  return list;
});

const skuOptions = computed(() => {
  const seen = new Set<string>();
  const list: Array<{ value: string; label: string }> = [];
  for (const item of skus.value) {
    if (!seen.has(item.sku)) {
      seen.add(item.sku);
      list.push({
        value: item.sku,
        label: item.brand
          ? `${item.sku} · ${item.title} (${item.brand})`
          : `${item.sku} · ${item.title}`,
      });
    }
  }
  for (const rawSku of formState.sku_list) {
    const sku = rawSku.trim();
    if (sku && !seen.has(sku)) {
      seen.add(sku);
      list.push({ value: sku, label: sku });
    }
  }
  return list;
});

const tablePagination = computed<TablePaginationConfig>(() => ({
  current: pagination.current,
  pageSize: pagination.pageSize,
  total: pagination.total,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (total: number) => t('common.total', { total }),
}));

const columns = computed<TableColumnsType<DataScopeItem>>(() => [
  {
    title: t('iam.dataScopes.subjectType'),
    dataIndex: 'subject_type',
    key: 'subject_type',
    width: 130,
  },
  {
    title: t('iam.dataScopes.subject'),
    dataIndex: 'subject_name',
    key: 'subject',
    width: 210,
  },
  {
    title: t('iam.dataScopes.scopeMode'),
    dataIndex: 'scope_mode',
    key: 'scope_mode',
    width: 170,
  },
  {
    title: t('iam.dataScopes.platforms'),
    key: 'platforms',
    width: 180,
  },
  {
    title: t('iam.dataScopes.stores'),
    key: 'stores',
    width: 230,
  },
  {
    title: t('iam.dataScopes.adAccounts'),
    key: 'ad_accounts',
    width: 240,
  },
  {
    title: t('fineDataScopes.title'),
    key: 'fine_grained',
    width: 290,
  },
  {
    title: t('common.updatedAt'),
    dataIndex: 'updated_at',
    key: 'updated_at',
    width: 175,
  },
  {
    title: t('common.actions'),
    key: 'actions',
    width: 110,
    fixed: 'right',
  },
]);

function formatErrorMessage(err: unknown): string {
  const apiErr = extractApiError(err);
  if (apiErr.errors) {
    const first = Object.values(apiErr.errors).flat()[0];
    if (first) {
      return first;
    }
  }
  return apiErr.message || t('common.requestFailed');
}

function getSubjectTypeLabel(type: DataScopeItem['subject_type']): string {
  switch (type) {
    case 'role':
      return t('iam.dataScopes.roleSubject');
    case 'department':
      return t('iam.dataScopes.departmentSubject');
    case 'user':
      return t('iam.dataScopes.userSubject');
    default:
      return type;
  }
}

function getSubjectTypeColor(type: DataScopeItem['subject_type']): string {
  switch (type) {
    case 'role':
      return 'blue';
    case 'department':
      return 'cyan';
    case 'user':
      return 'purple';
    default:
      return 'default';
  }
}

function resolveSubjectDisplay(record: DataScopeItem): string {
  if (record.subject_name) {
    return record.subject_name;
  }
  if (record.subject_type === 'role' && roleMap.value[record.subject_id]) {
    const r = roleMap.value[record.subject_id];
    return r.display_name ? `${r.display_name} (${r.name})` : r.name;
  }
  if (record.subject_type === 'department' && departmentMap.value[record.subject_id]) {
    return departmentMap.value[record.subject_id].name;
  }
  if (record.subject_type === 'user' && userMap.value[record.subject_id]) {
    const u = userMap.value[record.subject_id];
    return `${u.name} (${u.email})`;
  }
  return `#${record.subject_id}`;
}

function applyEmbeddedOptions(rawPayload: unknown): void {
  if (typeof rawPayload !== 'object' || rawPayload === null) {
    return;
  }
  const obj = rawPayload as Record<string, unknown>;
  const options = obj.options;
  if (typeof options !== 'object' || options === null) {
    return;
  }
  const optRecord = options as Record<string, unknown>;
  if (Array.isArray(optRecord.roles) && roles.value.length === 0) {
    roles.value = optRecord.roles as RoleItem[];
  }
  if (Array.isArray(optRecord.departments) && departments.value.length === 0) {
    departments.value = optRecord.departments as DepartmentItem[];
  }
  if (Array.isArray(optRecord.users) && users.value.length === 0) {
    users.value = optRecord.users as UserProfile[];
  }
  if (Array.isArray(optRecord.platforms) && platforms.value.length === 0) {
    platforms.value = optRecord.platforms as AdPlatformItem[];
  }
  if (Array.isArray(optRecord.stores) && stores.value.length === 0) {
    stores.value = optRecord.stores as StoreItem[];
  }
  if (Array.isArray(optRecord.ad_accounts) && adAccounts.value.length === 0) {
    adAccounts.value = optRecord.ad_accounts as AdAccountItem[];
  }
  if (Array.isArray(optRecord.campaigns)) {
    campaigns.value = optRecord.campaigns as DataScopeCampaignOption[];
  }
  if (Array.isArray(optRecord.skus)) {
    skus.value = optRecord.skus as DataScopeSkuOption[];
  }
}

async function loadSelectorOptions(): Promise<void> {
  if (requiresTenantContext.value) {
    return;
  }

  const rolesTask = authStore.hasPermission('iam.roles.view')
    ? fetchRoles({ per_page: 200 })
    : Promise.resolve(null);
  const deptsTask = authStore.hasPermission('iam.departments.view')
    ? fetchDepartments()
    : Promise.resolve(null);
  const usersTask = authStore.hasPermission('iam.users.view')
    ? fetchUsers({ per_page: 200 })
    : Promise.resolve(null);
  const platformsTask = authStore.hasPermission('settings.platforms.view')
    ? fetchPlatforms()
    : Promise.resolve(null);
  const storesTask = authStore.hasPermission('settings.stores.view')
    ? fetchStores({ per_page: 200 })
    : Promise.resolve(null);
  const accountsTask = authStore.hasPermission('settings.ad_accounts.view')
    ? fetchAdAccounts({ per_page: 200 })
    : Promise.resolve(null);

  const [rolesRes, deptsRes, usersRes, platformsRes, storesRes, accountsRes] =
    await Promise.allSettled([
      rolesTask,
      deptsTask,
      usersTask,
      platformsTask,
      storesTask,
      accountsTask,
    ]);

  if (rolesRes.status === 'fulfilled' && rolesRes.value) {
    roles.value = rolesRes.value.items;
  }
  if (deptsRes.status === 'fulfilled' && deptsRes.value) {
    departments.value = deptsRes.value;
  }
  if (usersRes.status === 'fulfilled' && usersRes.value) {
    users.value = usersRes.value.items;
  }
  if (platformsRes.status === 'fulfilled' && platformsRes.value) {
    platforms.value = platformsRes.value;
  }
  if (storesRes.status === 'fulfilled' && storesRes.value) {
    stores.value = storesRes.value.items;
  }
  if (accountsRes.status === 'fulfilled' && accountsRes.value) {
    adAccounts.value = accountsRes.value.items;
  }
}

async function loadDataScopes(): Promise<void> {
  if (requiresTenantContext.value) {
    dataScopes.value = [];
    pagination.total = 0;
    return;
  }

  loading.value = true;
  try {
    const query: DataScopeQuery = {
      page: pagination.current,
      per_page: pagination.pageSize,
    };
    if (filterSubjectType.value) {
      query.subject_type = filterSubjectType.value;
    }

    const raw = await requestGet<unknown>('/iam/data-scopes', query);
    applyEmbeddedOptions(raw);
    const paginated = normalizePaginatedResponse<DataScopeItem>(raw);
    dataScopes.value = paginated.items;
    pagination.total = paginated.pagination.total;
    pagination.current = paginated.pagination.current_page;
    pagination.pageSize = paginated.pagination.per_page;
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  } finally {
    loading.value = false;
  }
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  }
}

function handleFilterChange(): void {
  pagination.current = 1;
  void loadDataScopes();
}

function handleTableChange(pag: TablePaginationConfig): void {
  pagination.current = pag.current ?? 1;
  pagination.pageSize = pag.pageSize ?? 20;
  void loadDataScopes();
}

function handleSubjectTypeSwitch(): void {
  formState.subject_id = undefined;
}

function handleSubjectSelect(value: unknown): void {
  const numericId = Number(value);
  if (!Number.isInteger(numericId)) {
    return;
  }
  const existing = dataScopes.value.find(
    (item) => item.subject_type === formState.subject_type && item.subject_id === numericId,
  );
  if (existing) {
    formState.scope_mode = existing.scope_mode;
    formState.platform_ids = [...(existing.platform_ids ?? [])];
    formState.store_ids = [...(existing.store_ids ?? [])];
    formState.ad_account_ids = [...(existing.ad_account_ids ?? [])];
    formState.sku_list = [...(existing.sku_list ?? [])];
    formState.campaign_ids = [...(existing.campaign_ids ?? [])];
  }
}

function openCreateDrawer(): void {
  isEditingExisting.value = false;
  formState.subject_type = filterSubjectType.value ?? 'role';
  formState.subject_id = undefined;
  formState.scope_mode = 'custom';
  formState.platform_ids = [];
  formState.store_ids = [];
  formState.ad_account_ids = [];
  formState.sku_list = [];
  formState.campaign_ids = [];
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: DataScopeItem): void {
  isEditingExisting.value = true;
  formState.subject_type = record.subject_type;
  formState.subject_id = record.subject_id;
  formState.scope_mode = record.scope_mode;
  formState.platform_ids = [...(record.platform_ids ?? [])];
  formState.store_ids = [...(record.store_ids ?? [])];
  formState.ad_account_ids = [...(record.ad_account_ids ?? [])];
  formState.sku_list = [...(record.sku_list ?? [])];
  formState.campaign_ids = [...(record.campaign_ids ?? [])];
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

async function handleSubmit(): Promise<void> {
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }

  if (formState.subject_id === undefined) {
    message.warning(t('iam.dataScopes.selectSubjectPlaceholder'));
    return;
  }

  saving.value = true;
  try {
    const normalizedCampaignIds = Array.from(
      new Set(
        formState.campaign_ids
          .map((val) => Number(val))
          .filter((num) => Number.isInteger(num) && num > 0),
      ),
    );
    const normalizedSkus = Array.from(
      new Set(formState.sku_list.map((s) => s.trim()).filter(Boolean)),
    );

    const payload: DataScopeUpsertPayload =
      formState.scope_mode === 'all'
        ? {
            subject_type: formState.subject_type,
            subject_id: formState.subject_id,
            scope_mode: 'all',
            platform_ids: [],
            store_ids: [],
            ad_account_ids: [],
            sku_list: [],
            campaign_ids: [],
          }
        : {
            subject_type: formState.subject_type,
            subject_id: formState.subject_id,
            scope_mode: 'custom',
            platform_ids: [...formState.platform_ids],
            store_ids: [...formState.store_ids],
            ad_account_ids: [...formState.ad_account_ids],
            sku_list: normalizedSkus,
            campaign_ids: normalizedCampaignIds,
          };

    await upsertDataScope(payload);
    message.success(t('common.saveSuccess'));
    drawerOpen.value = false;
    await loadDataScopes();
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  } finally {
    saving.value = false;
  }
}

watch(
  () => [authStore.contextVersion, requiresTenantContext.value] as const,
  async ([, needsTenant]) => {
    if (!needsTenant) {
      pagination.current = 1;
      await loadDataScopes();
      await loadSelectorOptions();
    } else {
      dataScopes.value = [];
      campaigns.value = [];
      skus.value = [];
      pagination.total = 0;
    }
  },
);

onMounted(async () => {
  await loadDataScopes();
  await loadSelectorOptions();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('iam.dataScopes.title') }}</h1>
        <p class="page-header-subtitle">{{ t('iam.dataScopes.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button size="small" :loading="loading" :disabled="requiresTenantContext" @click="loadDataScopes">
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <span v-permission="'iam.data_scopes.manage'" class="inline-action">
          <a-button
            id="datascope-create-btn"
            type="primary"
            size="small"
            :disabled="requiresTenantContext"
            @click="openCreateDrawer"
          >
            <template #icon><PlusOutlined /></template>
            {{ t('iam.dataScopes.addOrEdit') }}
          </a-button>
        </span>
      </div>
    </div>

    <a-alert
      v-if="requiresTenantContext"
      type="warning"
      show-icon
      :message="isZh ? '请先在顶部切换并选定一个具体租户，再配置租户数据权限范围。' : 'Select an active tenant in the header before managing tenant data scopes.'"
    >
      <template v-if="authStore.availableTenants.length > 0" #description>
        <div class="tenant-chips">
          <a-button
            v-for="tenant in authStore.availableTenants"
            :key="tenant.id"
            size="small"
            type="dashed"
            :loading="authStore.switchingTenant"
            @click="handleSwitchTenant(tenant.id)"
          >
            <template #icon><BankOutlined /></template>
            {{ tenant.name }} ({{ tenant.code }})
          </a-button>
        </div>
      </template>
    </a-alert>

    <a-alert
      type="info"
      show-icon
      :message="t('iam.dataScopes.precedenceHint')"
    >
      <template #icon><LockOutlined /></template>
    </a-alert>

    <div class="b2b-card filter-toolbar">
      <div class="filter-left">
        <FilterOutlined class="filter-icon" />
        <span class="filter-label">{{ t('iam.dataScopes.subjectType') }}:</span>
        <a-radio-group
          v-model:value="filterSubjectType"
          size="small"
          button-style="solid"
          :disabled="requiresTenantContext"
          @change="handleFilterChange"
        >
          <a-radio-button :value="undefined">{{ t('common.all') }}</a-radio-button>
          <a-radio-button value="role">{{ t('iam.dataScopes.roleSubject') }}</a-radio-button>
          <a-radio-button value="department">{{ t('iam.dataScopes.departmentSubject') }}</a-radio-button>
          <a-radio-button value="user">{{ t('iam.dataScopes.userSubject') }}</a-radio-button>
        </a-radio-group>
      </div>
    </div>

    <div class="b2b-card table-card">
      <a-table
        size="small"
        row-key="id"
        :columns="columns"
        :data-source="dataScopes"
        :loading="loading"
        :pagination="tablePagination"
        :scroll="{ x: 1400 }"
        @change="handleTableChange"
      >
        <template #emptyText>
          <a-empty :description="t('common.noData')" />
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'subject_type'">
            <a-tag :color="getSubjectTypeColor(record.subject_type)">
              {{ getSubjectTypeLabel(record.subject_type) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'subject'">
            <div class="subject-cell">
              <span class="subject-name">{{ resolveSubjectDisplay(record) }}</span>
              <span class="subject-id mono-text">#{{ record.subject_id }}</span>
            </div>
          </template>

          <template v-else-if="column.key === 'scope_mode'">
            <a-tag :color="record.scope_mode === 'all' ? 'success' : 'warning'">
              {{
                record.scope_mode === 'all'
                  ? t('iam.dataScopes.modeAll')
                  : t('iam.dataScopes.modeCustom')
              }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'platforms'">
            <a-tag v-if="record.scope_mode === 'all'" color="success" class="compact-tag">
              {{ t('overview.scopeUnrestricted') }}
            </a-tag>
            <div v-else-if="record.platform_ids?.length" class="tags-wrap">
              <a-tag
                v-for="pid in record.platform_ids"
                :key="pid"
                color="blue"
                class="compact-tag"
              >
                {{ platformMap[pid] ? platformMap[pid].name : `#${pid}` }}
              </a-tag>
            </div>
            <span v-else class="muted-cell">--</span>
          </template>

          <template v-else-if="column.key === 'stores'">
            <a-tag v-if="record.scope_mode === 'all'" color="success" class="compact-tag">
              {{ t('overview.scopeUnrestricted') }}
            </a-tag>
            <div v-else-if="record.store_ids?.length" class="tags-wrap">
              <a-tag
                v-for="sid in record.store_ids"
                :key="sid"
                color="cyan"
                class="compact-tag mono-text"
              >
                {{ storeMap[sid] ? storeMap[sid].code : `Store #${sid}` }}
              </a-tag>
            </div>
            <span v-else class="muted-cell">--</span>
          </template>

          <template v-else-if="column.key === 'ad_accounts'">
            <a-tag v-if="record.scope_mode === 'all'" color="success" class="compact-tag">
              {{ t('overview.scopeUnrestricted') }}
            </a-tag>
            <div v-else-if="record.ad_account_ids?.length" class="tags-wrap">
              <a-tag
                v-for="aid in record.ad_account_ids"
                :key="aid"
                color="geekblue"
                class="compact-tag mono-text"
              >
                {{ adAccountMap[aid] ? adAccountMap[aid].external_id : `Account #${aid}` }}
              </a-tag>
            </div>
            <span v-else class="muted-cell">--</span>
          </template>

          <template v-else-if="column.key === 'fine_grained'">
            <a-tag v-if="record.scope_mode === 'all'" color="success" class="compact-tag">
              {{ t('overview.scopeUnrestricted') }}
            </a-tag>
            <div
              v-else-if="record.sku_list?.length || record.campaign_ids?.length"
              class="fine-scope-cell"
            >
              <div v-if="record.sku_list?.length" class="fine-scope-group">
                <span class="fine-scope-label tabular-nums">
                  {{ t('fineDataScopes.skuCount', { count: record.sku_list.length }) }}
                </span>
                <div class="tags-wrap">
                  <a-tooltip
                    v-for="sku in record.sku_list"
                    :key="`sku-${sku}`"
                    :title="skuMap[sku]?.title ? `${sku} · ${skuMap[sku].title}` : sku"
                  >
                    <a-tag color="orange" class="compact-tag mono-text">
                      {{ sku }}
                    </a-tag>
                  </a-tooltip>
                </div>
              </div>

              <div v-if="record.campaign_ids?.length" class="fine-scope-group">
                <span class="fine-scope-label tabular-nums">
                  {{ t('fineDataScopes.campaignCount', { count: record.campaign_ids.length }) }}
                </span>
                <div class="tags-wrap">
                  <a-tooltip
                    v-for="cid in record.campaign_ids"
                    :key="`cmp-${cid}`"
                    :title="
                      campaignMap[cid]
                        ? `${campaignMap[cid].external_id} · ${campaignMap[cid].name} (${campaignMap[cid].campaign_type})`
                        : `Campaign #${cid}`
                    "
                  >
                    <a-tag color="purple" class="compact-tag">
                      {{
                        campaignMap[cid]
                          ? `${campaignMap[cid].external_id} · ${campaignMap[cid].name}`
                          : `#${cid}`
                      }}
                    </a-tag>
                  </a-tooltip>
                </div>
              </div>
            </div>
            <span v-else class="muted-cell">
              {{ t('fineDataScopes.allCampaignsOption') }} · {{ t('fineDataScopes.allSkusOption') }}
            </span>
          </template>

          <template v-else-if="column.key === 'updated_at'">
            <span class="tabular-nums">{{ formatDateTime(record.updated_at, appStore.timezone) }}</span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <span v-permission="'iam.data_scopes.manage'" class="inline-action">
              <a-button type="link" size="small" @click="openEditDrawer(record)">
                <template #icon><EditOutlined /></template>
                {{ t('common.edit') }}
              </a-button>
            </span>
          </template>
        </template>
      </a-table>
    </div>

    <a-drawer
      v-model:open="drawerOpen"
      :title="t('iam.dataScopes.addOrEdit')"
      :width="600"
      :destroy-on-close="false"
    >
      <a-form ref="formRef" layout="vertical" :model="formState">
        <a-form-item
          name="subject_type"
          :label="t('iam.dataScopes.subjectType')"
          :rules="[{ required: true, message: t('iam.dataScopes.subjectType') }]"
        >
          <a-radio-group
            v-model:value="formState.subject_type"
            :disabled="isEditingExisting"
            :options="subjectTypeOptions"
            @change="handleSubjectTypeSwitch"
          />
        </a-form-item>

        <a-form-item
          name="subject_id"
          :label="t('iam.dataScopes.subject')"
          :rules="[{ required: true, message: t('iam.dataScopes.selectSubjectPlaceholder') }]"
        >
          <a-select
            v-model:value="formState.subject_id"
            show-search
            option-filter-prop="label"
            :disabled="isEditingExisting"
            :options="subjectOptions"
            :placeholder="t('iam.dataScopes.selectSubjectPlaceholder')"
            @change="handleSubjectSelect"
          />
        </a-form-item>

        <a-form-item name="scope_mode" :label="t('iam.dataScopes.scopeMode')">
          <a-radio-group v-model:value="formState.scope_mode">
            <a-radio value="all">{{ t('iam.dataScopes.modeAll') }}</a-radio>
            <a-radio value="custom">{{ t('iam.dataScopes.modeCustom') }}</a-radio>
          </a-radio-group>
        </a-form-item>

        <template v-if="formState.scope_mode === 'custom'">
          <a-form-item name="platform_ids" :label="t('iam.dataScopes.platforms')">
            <a-select
              v-model:value="formState.platform_ids"
              mode="multiple"
              allow-clear
              show-search
              option-filter-prop="label"
              :options="platformOptions"
              :placeholder="t('iam.dataScopes.platforms')"
            />
          </a-form-item>

          <a-form-item name="store_ids" :label="t('iam.dataScopes.stores')">
            <a-select
              v-model:value="formState.store_ids"
              mode="multiple"
              allow-clear
              show-search
              option-filter-prop="label"
              :options="storeOptions"
              :placeholder="t('iam.dataScopes.stores')"
            />
          </a-form-item>

          <a-form-item name="ad_account_ids" :label="t('iam.dataScopes.adAccounts')">
            <a-select
              v-model:value="formState.ad_account_ids"
              mode="multiple"
              allow-clear
              show-search
              option-filter-prop="label"
              :options="adAccountOptions"
              :placeholder="t('iam.dataScopes.adAccounts')"
            />
          </a-form-item>

          <div class="fine-drawer-section">
            <div class="fine-drawer-header">
              <span class="fine-drawer-title">{{ t('fineDataScopes.title') }}</span>
              <a-tag color="purple" class="compact-tag">
                {{ t('fineDataScopes.fineGrainedTag') }}
              </a-tag>
            </div>
            <p class="fine-drawer-subtitle">{{ t('fineDataScopes.subtitle') }}</p>

            <a-alert
              type="info"
              show-icon
              :message="t('fineDataScopes.precedenceNote')"
              class="fine-precedence-alert"
            />

            <a-form-item
              name="sku_list"
              :label="t('fineDataScopes.skusLabel')"
              :extra="t('fineDataScopes.skusHint')"
            >
              <a-select
                v-model:value="formState.sku_list"
                mode="tags"
                allow-clear
                show-search
                option-filter-prop="label"
                :options="skuOptions"
                :token-separators="[',', ' ']"
                :placeholder="t('fineDataScopes.skusPlaceholder')"
              />
            </a-form-item>

            <a-form-item
              name="campaign_ids"
              :label="t('fineDataScopes.campaignsLabel')"
              :extra="t('fineDataScopes.campaignsHint')"
            >
              <a-select
                v-model:value="formState.campaign_ids"
                mode="multiple"
                allow-clear
                show-search
                option-filter-prop="label"
                :options="campaignOptions"
                :placeholder="t('fineDataScopes.campaignsPlaceholder')"
              />
            </a-form-item>
          </div>
        </template>

        <a-alert
          v-else
          type="success"
          show-icon
          :message="t('overview.scopeUnrestricted')"
        />
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <span v-permission="'iam.data_scopes.manage'" class="inline-action">
            <a-button type="primary" :loading="saving" @click="handleSubmit">
              {{ t('iam.dataScopes.saveScope') }}
            </a-button>
          </span>
        </div>
      </template>
    </a-drawer>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.inline-action {
  display: inline-flex;
  align-items: center;
}

.tenant-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 6px;
}

.filter-left {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.filter-icon {
  color: var(--text-muted);
}

.filter-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-secondary);
}

.subject-cell {
  display: flex;
  align-items: baseline;
  gap: 6px;
  flex-wrap: wrap;
}

.subject-name {
  font-weight: 600;
  color: var(--text-primary);
}

.subject-id {
  font-size: 11px;
  color: var(--text-muted);
}

.tags-wrap {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.compact-tag {
  margin: 0;
  font-size: 11px;
}

.muted-cell {
  color: var(--text-muted);
}

.fine-scope-cell {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.fine-scope-group {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.fine-scope-label {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
}

.fine-drawer-section {
  margin-top: 4px;
  padding: 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.fine-drawer-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.fine-drawer-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}

.fine-drawer-subtitle {
  margin: 0;
  font-size: 11px;
  color: var(--text-secondary);
}

.fine-precedence-alert {
  margin-bottom: 4px;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
