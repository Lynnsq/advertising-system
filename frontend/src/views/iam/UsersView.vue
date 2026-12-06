<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message, type FormInstance, type TableColumnsType, type TablePaginationConfig } from 'ant-design-vue';
import type { Rule } from 'ant-design-vue/es/form';
import {
  BankOutlined,
  DeleteOutlined,
  EditOutlined,
  PlusOutlined,
  ReloadOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import {
  createUser,
  deleteUser,
  fetchDepartments,
  fetchRoles,
  fetchUsers,
  updateUser,
} from '@/api/iam';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type {
  DepartmentItem,
  RoleItem,
  UserCreatePayload,
  UserListQuery,
  UserProfile,
  UserRoleRef,
  UserUpdatePayload,
} from '@/types/phase1';
import { TIMEZONE_OPTIONS, formatDateTime } from '@/utils/dayjs';

interface DepartmentTreeNodeOption {
  value: number;
  key: number;
  title: string;
  children?: DepartmentTreeNodeOption[];
}

const { t } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const requiresTenantContext = computed(() => authStore.isPlatformAdmin && !authStore.activeTenant);

const loading = ref(false);
const saving = ref(false);
const drawerOpen = ref(false);
const editingUser = ref<UserProfile | null>(null);
const formRef = ref<FormInstance>();

const users = ref<UserProfile[]>([]);
const departments = ref<DepartmentItem[]>([]);
const roles = ref<RoleItem[]>([]);

const pagination = reactive({
  current: 1,
  pageSize: 20,
  total: 0,
});

const filters = reactive<{
  keyword: string;
  status: string | undefined;
  department_id: number | undefined;
  role_id: number | undefined;
}>({
  keyword: '',
  status: undefined,
  department_id: undefined,
  role_id: undefined,
});

const formState = reactive<{
  name: string;
  email: string;
  password: string;
  department_id: number | undefined;
  role_ids: number[];
  status: 'active' | 'inactive';
  locale: 'zh-CN' | 'en-US';
  theme: 'light' | 'dark';
  timezone: string;
}>({
  name: '',
  email: '',
  password: '',
  department_id: undefined,
  role_ids: [],
  status: 'active',
  locale: 'zh-CN',
  theme: 'light',
  timezone: 'America/Los_Angeles',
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

const departmentNameMap = computed<Record<number, string>>(() => {
  const map: Record<number, string> = {};
  for (const dept of flatDepartments.value) {
    map[dept.id] = dept.name;
  }
  return map;
});

const departmentTreeOptions = computed<DepartmentTreeNodeOption[]>(() => {
  const map = new Map<number, DepartmentItem>();
  for (const item of flatDepartments.value) {
    map.set(item.id, { ...item, children: [] });
  }
  const roots: DepartmentItem[] = [];
  for (const node of map.values()) {
    if (node.parent_id !== null && map.has(node.parent_id) && node.parent_id !== node.id) {
      map.get(node.parent_id)!.children!.push(node);
    } else {
      roots.push(node);
    }
  }
  const toSelectTree = (nodes: DepartmentItem[]): DepartmentTreeNodeOption[] =>
    [...nodes]
      .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || a.id - b.id)
      .map((node) => {
        const children = node.children ? toSelectTree(node.children) : [];
        return {
          value: node.id,
          key: node.id,
          title: node.name,
          children: children.length > 0 ? children : undefined,
        };
      });
  return toSelectTree(roots);
});

const roleOptions = computed(() =>
  roles.value.map((role) => ({
    value: role.id,
    label: role.display_name ? `${role.display_name} (${role.name})` : role.name,
  })),
);

const roleNameToIdMap = computed<Record<string, number>>(() => {
  const map: Record<string, number> = {};
  for (const role of roles.value) {
    map[role.name] = role.id;
  }
  return map;
});

const timezoneOptions = computed(() =>
  TIMEZONE_OPTIONS.map((tz) => ({
    value: tz.value,
    label: isZh.value ? tz.labelZh : tz.labelEn,
  })),
);

const statusOptions = computed(() => [
  { value: 'active', label: t('common.active') },
  { value: 'inactive', label: t('common.inactive') },
]);

const tablePagination = computed<TablePaginationConfig>(() => ({
  current: pagination.current,
  pageSize: pagination.pageSize,
  total: pagination.total,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (total: number) => t('common.total', { total }),
}));

const columns = computed<TableColumnsType<UserProfile>>(() => [
  {
    title: t('iam.users.name'),
    dataIndex: 'name',
    key: 'name',
    width: 170,
  },
  {
    title: t('iam.users.email'),
    dataIndex: 'email',
    key: 'email',
    width: 210,
  },
  {
    title: t('common.status'),
    dataIndex: 'status',
    key: 'status',
    width: 96,
  },
  {
    title: t('iam.users.department'),
    dataIndex: 'department_name',
    key: 'department',
    width: 170,
  },
  {
    title: t('iam.users.roles'),
    dataIndex: 'roles',
    key: 'roles',
    width: 210,
  },
  {
    title: isZh.value ? '界面偏好' : 'Preferences',
    key: 'preferences',
    width: 230,
  },
  {
    title: t('iam.users.lastLogin'),
    dataIndex: 'last_login_at',
    key: 'last_login_at',
    width: 175,
  },
  {
    title: t('common.actions'),
    key: 'actions',
    width: 155,
    fixed: 'right',
  },
]);

const passwordRules = computed<Rule[]>(() => {
  if (!editingUser.value) {
    return [
      { required: true, message: t('iam.users.passwordPlaceholder') },
      { min: 8, message: t('iam.users.passwordPlaceholder') },
    ];
  }
  return [
    {
      validator: (_rule: unknown, value: string) => {
        if (!value || value.trim() === '') {
          return Promise.resolve();
        }
        if (value.trim().length < 8) {
          return Promise.reject(new Error(t('iam.users.passwordPlaceholder')));
        }
        return Promise.resolve();
      },
    },
  ];
});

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

function resolveUserRoles(record: UserProfile): Array<{ key: string; label: string }> {
  if (!Array.isArray(record.roles)) {
    return [];
  }
  return record.roles.map((item: UserRoleRef | string, idx: number) => {
    if (typeof item === 'string') {
      return { key: `${idx}-${item}`, label: item };
    }
    return {
      key: `${item.id}-${item.name}`,
      label: item.display_name ? `${item.display_name} (${item.name})` : item.name,
    };
  });
}

function extractRoleIdsFromUser(record: UserProfile): number[] {
  if (Array.isArray(record.role_ids) && record.role_ids.length > 0) {
    return record.role_ids.filter((id) => Number.isInteger(id) && id > 0);
  }
  if (!Array.isArray(record.roles)) {
    return [];
  }
  const ids: number[] = [];
  for (const item of record.roles) {
    if (typeof item === 'string') {
      const matched = roleNameToIdMap.value[item];
      if (matched) {
        ids.push(matched);
      }
    } else if (typeof item.id === 'number' && item.id > 0) {
      ids.push(item.id);
    }
  }
  return Array.from(new Set(ids));
}

function isSelfUser(record: UserProfile): boolean {
  return authStore.user?.id === record.id;
}

async function loadOptions(): Promise<void> {
  if (requiresTenantContext.value) {
    departments.value = [];
    roles.value = [];
    return;
  }

  const deptPromise = authStore.hasPermission('iam.departments.view')
    ? fetchDepartments()
    : Promise.resolve<DepartmentItem[]>([]);
  const rolesPromise = authStore.hasPermission('iam.roles.view')
    ? fetchRoles({ per_page: 200 })
    : Promise.resolve(null);

  const [deptRes, rolesRes] = await Promise.allSettled([deptPromise, rolesPromise]);
  if (deptRes.status === 'fulfilled') {
    departments.value = deptRes.value;
  }
  if (rolesRes.status === 'fulfilled' && rolesRes.value) {
    roles.value = rolesRes.value.items;
  }
}

async function loadUsers(): Promise<void> {
  if (requiresTenantContext.value) {
    users.value = [];
    pagination.total = 0;
    return;
  }

  loading.value = true;
  try {
    const query: UserListQuery = {
      page: pagination.current,
      per_page: pagination.pageSize,
    };
    if (filters.keyword.trim()) {
      query.keyword = filters.keyword.trim();
    }
    if (filters.status) {
      query.status = filters.status;
    }
    if (filters.department_id !== undefined) {
      query.department_id = filters.department_id;
    }
    if (filters.role_id !== undefined) {
      query.role_id = filters.role_id;
    }

    const res = await fetchUsers(query);
    users.value = res.items;
    pagination.total = res.pagination.total;
    pagination.current = res.pagination.current_page;
    pagination.pageSize = res.pagination.per_page;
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

function handleSearch(): void {
  pagination.current = 1;
  void loadUsers();
}

function handleReset(): void {
  filters.keyword = '';
  filters.status = undefined;
  filters.department_id = undefined;
  filters.role_id = undefined;
  pagination.current = 1;
  void loadUsers();
}

function handleTableChange(pag: TablePaginationConfig): void {
  pagination.current = pag.current ?? 1;
  pagination.pageSize = pag.pageSize ?? 20;
  void loadUsers();
}

function openCreateDrawer(): void {
  editingUser.value = null;
  formState.name = '';
  formState.email = '';
  formState.password = '';
  formState.department_id = undefined;
  formState.role_ids = [];
  formState.status = 'active';
  formState.locale = 'zh-CN';
  formState.theme = 'light';
  formState.timezone = authStore.activeTenant?.default_timezone || 'America/Los_Angeles';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: UserProfile): void {
  editingUser.value = record;
  formState.name = record.name;
  formState.email = record.email;
  formState.password = '';
  formState.department_id = record.department_id ?? undefined;
  formState.role_ids = extractRoleIdsFromUser(record);
  formState.status = record.status === 'inactive' ? 'inactive' : 'active';
  formState.locale = record.locale === 'en-US' ? 'en-US' : 'zh-CN';
  formState.theme = record.theme === 'dark' ? 'dark' : 'light';
  formState.timezone = record.timezone || 'America/Los_Angeles';
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

async function handleSubmit(): Promise<void> {
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }

  saving.value = true;
  try {
    if (editingUser.value) {
      const payload: UserUpdatePayload = {
        name: formState.name.trim(),
        email: formState.email.trim(),
        department_id: formState.department_id ?? null,
        status: formState.status,
        locale: formState.locale,
        theme: formState.theme,
        timezone: formState.timezone,
        role_ids: [...formState.role_ids],
      };

      const trimmedPassword = formState.password.trim();
      if (trimmedPassword !== '') {
        payload.password = trimmedPassword;
      }

      await updateUser(editingUser.value.id, payload);
      message.success(t('common.updateSuccess'));
    } else {
      const payload: UserCreatePayload = {
        name: formState.name.trim(),
        email: formState.email.trim(),
        password: formState.password.trim(),
        department_id: formState.department_id ?? null,
        status: formState.status,
        locale: formState.locale,
        theme: formState.theme,
        timezone: formState.timezone,
        role_ids: [...formState.role_ids],
      };

      await createUser(payload);
      message.success(t('common.createSuccess'));
    }

    drawerOpen.value = false;
    await loadUsers();
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: UserProfile): Promise<void> {
  if (isSelfUser(record)) {
    message.warning(isZh.value ? '不能删除当前登录账号本身' : 'Cannot delete your own active account');
    return;
  }
  try {
    await deleteUser(record.id);
    message.success(t('common.deleteSuccess'));
    await loadUsers();
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  }
}

onMounted(async () => {
  await loadOptions();
  await loadUsers();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('iam.users.title') }}</h1>
        <p class="page-header-subtitle">{{ t('iam.users.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button size="small" :loading="loading" :disabled="requiresTenantContext" @click="loadUsers">
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <span v-permission="'iam.users.manage'" class="inline-action">
          <a-button
            id="user-create-btn"
            type="primary"
            size="small"
            :disabled="requiresTenantContext"
            @click="openCreateDrawer"
          >
            <template #icon><PlusOutlined /></template>
            {{ t('iam.users.create') }}
          </a-button>
        </span>
      </div>
    </div>

    <a-alert
      v-if="requiresTenantContext"
      type="warning"
      show-icon
      :message="isZh ? '请先在顶部切换并选定一个具体租户，再管理租户成员。' : 'Select an active tenant in the header before managing tenant users.'"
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

    <div class="b2b-card filter-toolbar">
      <div class="filters-grid">
        <a-input
          v-model:value="filters.keyword"
          allow-clear
          size="small"
          class="filter-input"
          :placeholder="t('iam.users.filterKeyword')"
          @press-enter="handleSearch"
        >
          <template #prefix><SearchOutlined /></template>
        </a-input>

        <a-select
          v-model:value="filters.status"
          allow-clear
          size="small"
          class="filter-select"
          :options="statusOptions"
          :placeholder="t('iam.users.filterStatus')"
        />

        <a-tree-select
          v-model:value="filters.department_id"
          allow-clear
          show-search
          tree-default-expand-all
          tree-node-filter-prop="title"
          size="small"
          class="filter-tree-select"
          :tree-data="departmentTreeOptions"
          :placeholder="t('iam.users.filterDepartment')"
        />

        <a-select
          v-model:value="filters.role_id"
          allow-clear
          show-search
          option-filter-prop="label"
          size="small"
          class="filter-select-wide"
          :options="roleOptions"
          :placeholder="t('iam.users.roles')"
        />
      </div>

      <div class="filter-buttons">
        <a-button type="primary" size="small" :disabled="requiresTenantContext" @click="handleSearch">
          <template #icon><SearchOutlined /></template>
          {{ t('common.search') }}
        </a-button>
        <a-button size="small" :disabled="requiresTenantContext" @click="handleReset">
          {{ t('common.reset') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card table-card">
      <a-table
        size="small"
        row-key="id"
        :columns="columns"
        :data-source="users"
        :loading="loading"
        :pagination="tablePagination"
        :scroll="{ x: 1120 }"
        @change="handleTableChange"
      >
        <template #emptyText>
          <a-empty :description="t('common.noData')" />
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <div class="user-name-cell">
              <span class="user-name-text">{{ record.name }}</span>
              <a-tag v-if="record.is_platform_admin" color="purple" class="compact-tag">
                {{ t('iam.users.platformAdmin') }}
              </a-tag>
            </div>
          </template>

          <template v-else-if="column.key === 'email'">
            <span class="mono-text">{{ record.email }}</span>
          </template>

          <template v-else-if="column.key === 'status'">
            <a-tag :color="record.status === 'active' ? 'success' : 'default'">
              {{ record.status === 'active' ? t('common.active') : t('common.inactive') }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'department'">
            <span v-if="record.department_name || (record.department_id && departmentNameMap[record.department_id])">
              {{ record.department_name || departmentNameMap[record.department_id!] }}
            </span>
            <span v-else class="muted-cell">{{ t('layout.noDepartment') }}</span>
          </template>

          <template v-else-if="column.key === 'roles'">
            <div class="roles-wrap">
              <a-tag
                v-for="role in resolveUserRoles(record)"
                :key="role.key"
                color="blue"
                class="compact-tag"
              >
                {{ role.label }}
              </a-tag>
              <span v-if="resolveUserRoles(record).length === 0" class="muted-cell">
                {{ t('common.none') }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'preferences'">
            <span class="pref-text mono-text">
              {{ record.locale }} · {{ record.theme }} · {{ record.timezone }}
            </span>
          </template>

          <template v-else-if="column.key === 'last_login_at'">
            <span class="tabular-nums">{{ formatDateTime(record.last_login_at, appStore.timezone) }}</span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <span v-permission="'iam.users.manage'" class="inline-action">
                <a-button type="link" size="small" @click="openEditDrawer(record)">
                  <template #icon><EditOutlined /></template>
                  {{ t('common.edit') }}
                </a-button>
              </span>

              <span v-permission="'iam.users.manage'" class="inline-action">
                <a-popconfirm
                  :title="t('common.confirmDelete', { name: record.name })"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  :disabled="isSelfUser(record)"
                  @confirm="handleDelete(record)"
                >
                  <a-button type="link" size="small" danger :disabled="isSelfUser(record)">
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
      :title="editingUser ? t('iam.users.edit') : t('iam.users.create')"
      :width="520"
      :destroy-on-close="false"
    >
      <a-form ref="formRef" layout="vertical" :model="formState">
        <div class="form-two-col">
          <a-form-item
            name="name"
            :label="t('iam.users.name')"
            :rules="[{ required: true, whitespace: true, message: t('iam.users.namePlaceholder') }]"
          >
            <a-input
              v-model:value="formState.name"
              :maxlength="128"
              :placeholder="t('iam.users.namePlaceholder')"
            />
          </a-form-item>

          <a-form-item
            name="email"
            :label="t('iam.users.email')"
            :rules="[
              { required: true, message: t('auth.emailRequired') },
              { type: 'email', message: t('auth.emailInvalid') },
            ]"
          >
            <a-input
              v-model:value="formState.email"
              :maxlength="191"
              :placeholder="t('iam.users.emailPlaceholder')"
            />
          </a-form-item>
        </div>

        <a-form-item
          name="password"
          :label="t('iam.users.password')"
          :rules="passwordRules"
          :extra="editingUser ? t('iam.users.passwordOptionalHint') : undefined"
        >
          <a-input-password
            v-model:value="formState.password"
            autocomplete="new-password"
            :placeholder="t('iam.users.passwordPlaceholder')"
          />
        </a-form-item>

        <div class="form-two-col">
          <a-form-item name="department_id" :label="t('iam.users.department')">
            <a-tree-select
              v-model:value="formState.department_id"
              allow-clear
              show-search
              tree-default-expand-all
              tree-node-filter-prop="title"
              :tree-data="departmentTreeOptions"
              :placeholder="t('iam.users.departmentPlaceholder')"
            />
          </a-form-item>

          <a-form-item name="status" :label="t('common.status')">
            <a-select v-model:value="formState.status" :options="statusOptions" />
          </a-form-item>
        </div>

        <a-form-item name="role_ids" :label="t('iam.users.roles')">
          <a-select
            v-model:value="formState.role_ids"
            mode="multiple"
            allow-clear
            show-search
            option-filter-prop="label"
            :options="roleOptions"
            :placeholder="t('iam.users.rolesPlaceholder')"
          />
        </a-form-item>

        <div class="form-three-col">
          <a-form-item name="locale" :label="t('iam.users.locale')">
            <a-select
              v-model:value="formState.locale"
              :options="[
                { value: 'zh-CN', label: t('controls.zhLabel') + ' (zh-CN)' },
                { value: 'en-US', label: t('controls.enLabel') + ' (en-US)' },
              ]"
            />
          </a-form-item>

          <a-form-item name="theme" :label="t('iam.users.theme')">
            <a-select
              v-model:value="formState.theme"
              :options="[
                { value: 'light', label: t('controls.themeLight') },
                { value: 'dark', label: t('controls.themeDark') },
              ]"
            />
          </a-form-item>

          <a-form-item name="timezone" :label="t('iam.users.timezone')">
            <a-select v-model:value="formState.timezone" :options="timezoneOptions" />
          </a-form-item>
        </div>
      </a-form>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <a-button type="primary" :loading="saving" @click="handleSubmit">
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

.filters-grid {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.filter-input {
  width: 210px;
}

.filter-select {
  width: 130px;
}

.filter-select-wide {
  width: 190px;
}

.filter-tree-select {
  width: 185px;
}

.filter-buttons {
  display: flex;
  align-items: center;
  gap: 8px;
}

.user-name-cell {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.user-name-text {
  font-weight: 600;
  color: var(--text-primary);
}

.roles-wrap {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.compact-tag {
  margin: 0;
  font-size: 11px;
}

.pref-text {
  font-size: 11px;
  color: var(--text-secondary);
}

.muted-cell {
  color: var(--text-muted);
}

.row-actions {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.form-two-col {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.form-three-col {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 640px) {
  .form-two-col,
  .form-three-col {
    grid-template-columns: 1fr;
  }
}
</style>
