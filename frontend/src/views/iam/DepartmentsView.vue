<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message, type FormInstance, type TableColumnsType } from 'ant-design-vue';
import type { Key } from 'ant-design-vue/es/_util/type';
import {
  ApartmentOutlined,
  BankOutlined,
  DeleteOutlined,
  EditOutlined,
  MinusSquareOutlined,
  PlusOutlined,
  PlusSquareOutlined,
  ReloadOutlined,
  UserOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import {
  createDepartment,
  deleteDepartment,
  fetchDepartments,
  fetchUsers,
  updateDepartment,
} from '@/api/iam';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { DepartmentItem, DepartmentUpsertPayload, UserProfile } from '@/types/phase1';
import { formatDateTime } from '@/utils/dayjs';

interface DepartmentTreeSelectOption {
  value: number;
  title: string;
  key: number;
  children?: DepartmentTreeSelectOption[];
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
const editingDepartment = ref<DepartmentItem | null>(null);
const formRef = ref<FormInstance>();

const departmentTree = ref<DepartmentItem[]>([]);
const flatDepartments = ref<DepartmentItem[]>([]);
const expandedRowKeys = ref<Key[]>([]);
const userOptions = ref<UserProfile[]>([]);

const formState = reactive<{
  name: string;
  parent_id: number | undefined;
  leader_user_id: number | undefined;
  sort_order: number;
}>({
  name: '',
  parent_id: undefined,
  leader_user_id: undefined,
  sort_order: 0,
});

const userMap = computed<Record<number, UserProfile>>(() => {
  const map: Record<number, UserProfile> = {};
  for (const item of userOptions.value) {
    map[item.id] = item;
  }
  return map;
});

const allExpandableKeys = computed<number[]>(() => {
  const keys: number[] = [];
  const walk = (nodes: DepartmentItem[]) => {
    for (const node of nodes) {
      if (node.children && node.children.length > 0) {
        keys.push(node.id);
        walk(node.children);
      }
    }
  };
  walk(departmentTree.value);
  return keys;
});

const parentTreeOptions = computed<DepartmentTreeSelectOption[]>(() => {
  const excludedId = editingDepartment.value?.id ?? null;

  const mapNodes = (nodes: DepartmentItem[]): DepartmentTreeSelectOption[] => {
    const result: DepartmentTreeSelectOption[] = [];
    for (const node of nodes) {
      if (excludedId !== null && node.id === excludedId) {
        continue;
      }
      const children = node.children ? mapNodes(node.children) : [];
      result.push({
        value: node.id,
        key: node.id,
        title: node.name,
        children: children.length > 0 ? children : undefined,
      });
    }
    return result;
  };

  return mapNodes(departmentTree.value);
});

const leaderSelectOptions = computed(() => {
  const base = userOptions.value.map((u) => ({
    value: u.id,
    label: `${u.name} (${u.email})`,
  }));

  const currentLeaderId = editingDepartment.value?.leader_user_id;
  if (
    currentLeaderId !== null &&
    currentLeaderId !== undefined &&
    !base.some((opt) => opt.value === currentLeaderId)
  ) {
    base.unshift({
      value: currentLeaderId,
      label: editingDepartment.value?.leader_name || `User #${currentLeaderId}`,
    });
  }

  return base;
});

const columns = computed<TableColumnsType<DepartmentItem>>(() => [
  {
    title: t('iam.departments.name'),
    dataIndex: 'name',
    key: 'name',
  },
  {
    title: t('iam.departments.leader'),
    dataIndex: 'leader_name',
    key: 'leader',
    width: 200,
  },
  {
    title: t('iam.departments.usersCount'),
    dataIndex: 'users_count',
    key: 'users_count',
    width: 110,
    align: 'right',
    className: 'num-col',
  },
  {
    title: t('iam.departments.sortOrder'),
    dataIndex: 'sort_order',
    key: 'sort_order',
    width: 110,
    align: 'right',
    className: 'num-col',
  },
  {
    title: t('common.updatedAt'),
    dataIndex: 'updated_at',
    key: 'updated_at',
    width: 185,
  },
  {
    title: t('common.actions'),
    key: 'actions',
    width: 180,
  },
]);

function flattenDepartmentItems(items: DepartmentItem[], inheritedParentId: number | null = null): DepartmentItem[] {
  const result: DepartmentItem[] = [];
  for (const item of items) {
    const resolvedParentId = item.parent_id ?? inheritedParentId;
    result.push({
      ...item,
      parent_id: resolvedParentId,
      children: undefined,
    });
    if (Array.isArray(item.children) && item.children.length > 0) {
      result.push(...flattenDepartmentItems(item.children, item.id));
    }
  }
  return result;
}

function buildDepartmentTree(rawItems: DepartmentItem[]): {
  tree: DepartmentItem[];
  flat: DepartmentItem[];
} {
  const flattened = flattenDepartmentItems(rawItems);
  const dedupedMap = new Map<number, DepartmentItem>();

  for (const item of flattened) {
    dedupedMap.set(item.id, { ...item, children: [] });
  }

  const roots: DepartmentItem[] = [];
  for (const node of dedupedMap.values()) {
    if (node.parent_id !== null && dedupedMap.has(node.parent_id) && node.parent_id !== node.id) {
      dedupedMap.get(node.parent_id)!.children!.push(node);
    } else {
      roots.push(node);
    }
  }

  const sortTree = (nodes: DepartmentItem[]): DepartmentItem[] =>
    [...nodes]
      .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || a.id - b.id)
      .map((node) => {
        const sortedChildren = node.children ? sortTree(node.children) : [];
        return {
          ...node,
          children: sortedChildren.length > 0 ? sortedChildren : undefined,
        };
      });

  const sortedTree = sortTree(roots);
  return {
    tree: sortedTree,
    flat: Array.from(dedupedMap.values()),
  };
}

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

function resolveLeaderDisplay(record: DepartmentItem): string {
  if (record.leader_name) {
    return record.leader_name;
  }
  if (record.leader_user_id && userMap.value[record.leader_user_id]) {
    return userMap.value[record.leader_user_id].name;
  }
  if (record.leader_user_id) {
    return `#${record.leader_user_id}`;
  }
  return '--';
}

function expandAll(): void {
  expandedRowKeys.value = [...allExpandableKeys.value];
}

function collapseAll(): void {
  expandedRowKeys.value = [];
}

async function loadData(): Promise<void> {
  if (requiresTenantContext.value) {
    departmentTree.value = [];
    flatDepartments.value = [];
    expandedRowKeys.value = [];
    return;
  }

  loading.value = true;
  try {
    const usersPromise = authStore.hasPermission('iam.users.view')
      ? fetchUsers({ per_page: 200 })
      : Promise.resolve(null);

    const [deptResult, usersResult] = await Promise.allSettled([fetchDepartments(), usersPromise]);

    if (deptResult.status === 'fulfilled') {
      const normalized = buildDepartmentTree(deptResult.value);
      departmentTree.value = normalized.tree;
      flatDepartments.value = normalized.flat;
      if (expandedRowKeys.value.length === 0) {
        expandedRowKeys.value = [...allExpandableKeys.value];
      }
    } else {
      message.error(formatErrorMessage(deptResult.reason));
    }

    if (usersResult.status === 'fulfilled' && usersResult.value) {
      userOptions.value = usersResult.value.items;
    }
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

function openCreateDrawer(parentId?: number): void {
  editingDepartment.value = null;
  formState.name = '';
  formState.parent_id = parentId;
  formState.leader_user_id = undefined;
  formState.sort_order = 0;
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditDrawer(record: DepartmentItem): void {
  editingDepartment.value = record;
  formState.name = record.name;
  formState.parent_id = record.parent_id ?? undefined;
  formState.leader_user_id = record.leader_user_id ?? undefined;
  formState.sort_order = record.sort_order ?? 0;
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
    const payload: DepartmentUpsertPayload = {
      name: formState.name.trim(),
      parent_id: formState.parent_id ?? null,
      leader_user_id: formState.leader_user_id ?? null,
      sort_order: Number.isFinite(formState.sort_order) ? formState.sort_order : 0,
    };

    if (editingDepartment.value) {
      await updateDepartment(editingDepartment.value.id, payload);
      message.success(t('common.updateSuccess'));
    } else {
      await createDepartment(payload);
      message.success(t('common.createSuccess'));
    }

    drawerOpen.value = false;
    await loadData();
    expandAll();
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: DepartmentItem): Promise<void> {
  try {
    await deleteDepartment(record.id);
    message.success(t('common.deleteSuccess'));
    await loadData();
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  }
}

onMounted(() => {
  void loadData();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('iam.departments.title') }}</h1>
        <p class="page-header-subtitle">{{ t('iam.departments.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button
          size="small"
          :disabled="requiresTenantContext || allExpandableKeys.length === 0"
          @click="expandAll"
        >
          <template #icon><PlusSquareOutlined /></template>
          {{ t('iam.departments.expandAll') }}
        </a-button>
        <a-button
          size="small"
          :disabled="requiresTenantContext || expandedRowKeys.length === 0"
          @click="collapseAll"
        >
          <template #icon><MinusSquareOutlined /></template>
          {{ t('iam.departments.collapseAll') }}
        </a-button>
        <a-button size="small" :loading="loading" :disabled="requiresTenantContext" @click="loadData">
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <span v-permission="'iam.departments.manage'" class="inline-action">
          <a-button
            id="dept-create-btn"
            type="primary"
            size="small"
            :disabled="requiresTenantContext"
            @click="openCreateDrawer()"
          >
            <template #icon><PlusOutlined /></template>
            {{ t('iam.departments.create') }}
          </a-button>
        </span>
      </div>
    </div>

    <a-alert
      v-if="requiresTenantContext"
      type="warning"
      show-icon
      :message="isZh ? '请先在顶部切换并选定一个具体租户，再管理部门架构。' : 'Select an active tenant in the header before managing tenant departments.'"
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

    <div class="b2b-card table-card">
      <a-table
        v-model:expandedRowKeys="expandedRowKeys"
        size="small"
        row-key="id"
        :columns="columns"
        :data-source="departmentTree"
        :loading="loading"
        :pagination="false"
        :scroll="{ x: 920 }"
      >
        <template #emptyText>
          <a-empty :description="t('common.noData')" />
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <span class="dept-name-cell">
              <ApartmentOutlined class="dept-icon" />
              <span class="dept-name-text">{{ record.name }}</span>
            </span>
          </template>

          <template v-else-if="column.key === 'leader'">
            <span v-if="record.leader_user_id || record.leader_name" class="leader-cell">
              <UserOutlined class="leader-icon" />
              <span>{{ resolveLeaderDisplay(record) }}</span>
            </span>
            <span v-else class="muted-cell">--</span>
          </template>

          <template v-else-if="column.key === 'users_count'">
            <span class="tabular-nums">{{ record.users_count ?? 0 }}</span>
          </template>

          <template v-else-if="column.key === 'sort_order'">
            <span class="tabular-nums">{{ record.sort_order ?? 0 }}</span>
          </template>

          <template v-else-if="column.key === 'updated_at'">
            <span class="tabular-nums">{{ formatDateTime(record.updated_at, appStore.timezone) }}</span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <span v-permission="'iam.departments.manage'" class="inline-action">
                <a-button type="link" size="small" @click="openEditDrawer(record)">
                  <template #icon><EditOutlined /></template>
                  {{ t('common.edit') }}
                </a-button>
              </span>

              <span v-permission="'iam.departments.manage'" class="inline-action">
                <a-popconfirm
                  :title="t('common.confirmDelete', { name: record.name })"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  @confirm="handleDelete(record)"
                >
                  <a-button type="link" size="small" danger>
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
      :title="editingDepartment ? t('iam.departments.edit') : t('iam.departments.create')"
      :width="460"
      :destroy-on-close="false"
    >
      <a-form ref="formRef" layout="vertical" :model="formState">
        <a-form-item
          name="name"
          :label="t('iam.departments.name')"
          :rules="[{ required: true, whitespace: true, message: t('iam.departments.namePlaceholder') }]"
        >
          <a-input
            v-model:value="formState.name"
            :maxlength="128"
            :placeholder="t('iam.departments.namePlaceholder')"
          />
        </a-form-item>

        <a-form-item name="parent_id" :label="t('iam.departments.parent')">
          <a-tree-select
            v-model:value="formState.parent_id"
            allow-clear
            show-search
            tree-default-expand-all
            tree-node-filter-prop="title"
            :tree-data="parentTreeOptions"
            :placeholder="t('iam.departments.rootOption')"
          />
        </a-form-item>

        <a-form-item name="leader_user_id" :label="t('iam.departments.leader')">
          <a-select
            v-model:value="formState.leader_user_id"
            allow-clear
            show-search
            option-filter-prop="label"
            :options="leaderSelectOptions"
            :placeholder="t('iam.departments.leaderPlaceholder')"
          />
        </a-form-item>

        <a-form-item name="sort_order" :label="t('iam.departments.sortOrder')">
          <a-input-number
            v-model:value="formState.sort_order"
            :min="0"
            :max="99999"
            :precision="0"
            style="width: 100%"
          />
        </a-form-item>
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

.dept-name-cell {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.dept-icon {
  color: var(--accent-primary);
}

.dept-name-text {
  font-weight: 600;
  color: var(--text-primary);
}

.leader-cell {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.leader-icon {
  color: var(--text-muted);
}

.muted-cell {
  color: var(--text-muted);
}

.row-actions {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
