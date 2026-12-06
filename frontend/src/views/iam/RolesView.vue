<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message, type FormInstance, type TableColumnsType, type TablePaginationConfig } from 'ant-design-vue';
import type { Key } from 'ant-design-vue/es/_util/type';
import type { DataNode } from 'ant-design-vue/es/vc-tree/interface';
import type { CheckInfo } from 'ant-design-vue/es/vc-tree/props';
import {
  BankOutlined,
  CheckSquareOutlined,
  ClearOutlined,
  DeleteOutlined,
  EditOutlined,
  MinusSquareOutlined,
  PlusOutlined,
  PlusSquareOutlined,
  ReloadOutlined,
  SafetyCertificateOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import {
  createRole,
  deleteRole,
  fetchPermissionsTree,
  fetchRole,
  fetchRoles,
  updateRole,
} from '@/api/iam';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { PermissionTreeNode, RoleItem, RoleUpsertPayload } from '@/types/phase1';

interface PermissionDataNode extends DataNode {
  key: number;
  permName: string;
  permLabel: string;
  permType: 'menu' | 'button' | 'api';
  children?: PermissionDataNode[];
}

const { t, te, tm } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const requiresTenantContext = computed(() => authStore.isPlatformAdmin && !authStore.activeTenant);

const loading = ref(false);
const saving = ref(false);
const loadingDetail = ref(false);
const drawerOpen = ref(false);
const editingRole = ref<RoleItem | null>(null);
const formRef = ref<FormInstance>();

const roles = ref<RoleItem[]>([]);
const permissionsTree = ref<PermissionTreeNode[]>([]);
const checkedPermissionIds = ref<number[]>([]);
const expandedTreeKeys = ref<Key[]>([]);

const pagination = reactive({
  current: 1,
  pageSize: 20,
  total: 0,
});

const formState = reactive<{
  name: string;
  display_name: string;
  description: string;
}>({
  name: '',
  display_name: '',
  description: '',
});

const permissionIndex = computed(() => {
  const nodeById = new Map<number, PermissionTreeNode>();
  const idByName = new Map<string, number>();
  const parentMap = new Map<number, number | null>();
  const descendantsMap = new Map<number, number[]>();
  const allIds: number[] = [];
  const selectableIds: number[] = [];

  const isPlatformOnly = (name: string): boolean => name.startsWith('platform.tenants');

  const walk = (nodes: PermissionTreeNode[], parentId: number | null): number[] => {
    const collected: number[] = [];
    const sorted = [...nodes].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || a.id - b.id);

    for (const node of sorted) {
      nodeById.set(node.id, node);
      idByName.set(node.name, node.id);
      parentMap.set(node.id, node.parent_id ?? parentId);
      allIds.push(node.id);
      if (!isPlatformOnly(node.name)) {
        selectableIds.push(node.id);
        collected.push(node.id);
      }

      const childDescendants = node.children && node.children.length > 0 ? walk(node.children, node.id) : [];
      descendantsMap.set(node.id, childDescendants);
      collected.push(...childDescendants);
    }

    return collected;
  };

  walk(permissionsTree.value, null);

  return {
    nodeById,
    idByName,
    parentMap,
    descendantsMap,
    allIds,
    selectableIds,
  };
});

function resolvePermissionLabel(node: PermissionTreeNode): string {
  if (node.i18n_key && te(node.i18n_key) && typeof tm(node.i18n_key) === 'string') {
    return t(node.i18n_key);
  }
  return node.name;
}

const antTreeData = computed<PermissionDataNode[]>(() => {
  const mapNodes = (nodes: PermissionTreeNode[]): PermissionDataNode[] =>
    [...nodes]
      .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || a.id - b.id)
      .map((node) => {
        const children = node.children && node.children.length > 0 ? mapNodes(node.children) : undefined;
        const platformRestricted = node.name.startsWith('platform.tenants');
        return {
          key: node.id,
          title: resolvePermissionLabel(node),
          permName: node.name,
          permLabel: resolvePermissionLabel(node),
          permType: node.type,
          disableCheckbox: platformRestricted,
          children,
        };
      });

  return mapNodes(permissionsTree.value);
});

const checkedKeysProp = computed(() => ({
  checked: checkedPermissionIds.value as Key[],
  halfChecked: [] as Key[],
}));

const tablePagination = computed<TablePaginationConfig>(() => ({
  current: pagination.current,
  pageSize: pagination.pageSize,
  total: pagination.total,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (total: number) => t('common.total', { total }),
}));

const columns = computed<TableColumnsType<RoleItem>>(() => [
  {
    title: t('iam.roles.name'),
    dataIndex: 'name',
    key: 'name',
    width: 180,
  },
  {
    title: t('iam.roles.displayName'),
    dataIndex: 'display_name',
    key: 'display_name',
    width: 180,
  },
  {
    title: t('iam.roles.description'),
    dataIndex: 'description',
    key: 'description',
    ellipsis: true,
  },
  {
    title: isZh.value ? '类型' : 'Type',
    dataIndex: 'is_system',
    key: 'is_system',
    width: 120,
  },
  {
    title: t('iam.roles.permissions'),
    key: 'permissions_count',
    width: 110,
    align: 'right',
    className: 'num-col',
  },
  {
    title: t('iam.roles.usersCount'),
    dataIndex: 'users_count',
    key: 'users_count',
    width: 110,
    align: 'right',
    className: 'num-col',
  },
  {
    title: t('common.actions'),
    key: 'actions',
    width: 165,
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

function getPermissionTypeLabel(type: PermissionTreeNode['type']): string {
  switch (type) {
    case 'menu':
      return t('iam.roles.typeMenu');
    case 'button':
      return t('iam.roles.typeButton');
    case 'api':
      return t('iam.roles.typeApi');
    default:
      return type;
  }
}

function getPermissionTypeColor(type: PermissionTreeNode['type']): string {
  switch (type) {
    case 'menu':
      return 'blue';
    case 'button':
      return 'orange';
    case 'api':
      return 'purple';
    default:
      return 'default';
  }
}

function isGroupContainerNode(node: PermissionTreeNode | undefined): boolean {
  if (!node) {
    return false;
  }
  return node.type === 'menu' && !node.component && Boolean(node.children && node.children.length > 0);
}

function addAncestors(set: Set<number>, nodeId: number): void {
  let cursor = permissionIndex.value.parentMap.get(nodeId) ?? null;
  const visited = new Set<number>([nodeId]);
  while (cursor !== null && !visited.has(cursor)) {
    visited.add(cursor);
    set.add(cursor);
    cursor = permissionIndex.value.parentMap.get(cursor) ?? null;
  }
}

function extractPermissionIdsFromRole(role: RoleItem): number[] {
  const idSet = new Set<number>();

  if (Array.isArray(role.permission_ids) && role.permission_ids.length > 0) {
    for (const id of role.permission_ids) {
      if (Number.isInteger(id) && id > 0) {
        idSet.add(id);
      }
    }
  } else if (Array.isArray(role.permissions)) {
    for (const permName of role.permissions) {
      const matchedId = permissionIndex.value.idByName.get(permName);
      if (matchedId) {
        idSet.add(matchedId);
      }
    }
  }

  return Array.from(idSet).sort((a, b) => a - b);
}

function handleTreeCheck(
  _checked: Key[] | { checked: Key[]; halfChecked: Key[] },
  info: CheckInfo,
): void {
  const targetId = Number(info.node.key);
  if (!Number.isInteger(targetId)) {
    return;
  }

  const targetNode = permissionIndex.value.nodeById.get(targetId);
  if (targetNode?.name.startsWith('platform.tenants')) {
    return;
  }

  const nextSet = new Set<number>(checkedPermissionIds.value);

  if (info.checked) {
    nextSet.add(targetId);
    addAncestors(nextSet, targetId);

    if (isGroupContainerNode(targetNode)) {
      const descendants = permissionIndex.value.descendantsMap.get(targetId) ?? [];
      for (const childId of descendants) {
        nextSet.add(childId);
      }
    }
  } else {
    nextSet.delete(targetId);
    const descendants = permissionIndex.value.descendantsMap.get(targetId) ?? [];
    for (const childId of descendants) {
      nextSet.delete(childId);
    }
  }

  checkedPermissionIds.value = Array.from(nextSet).sort((a, b) => a - b);
}

function selectAllPermissions(): void {
  checkedPermissionIds.value = [...permissionIndex.value.selectableIds].sort((a, b) => a - b);
}

function clearAllPermissions(): void {
  checkedPermissionIds.value = [];
}

function expandAllTree(): void {
  expandedTreeKeys.value = [...permissionIndex.value.allIds];
}

function collapseAllTree(): void {
  expandedTreeKeys.value = [];
}

async function loadPermissions(): Promise<void> {
  if (requiresTenantContext.value) {
    permissionsTree.value = [];
    return;
  }
  try {
    const tree = await fetchPermissionsTree();
    permissionsTree.value = tree;
    expandedTreeKeys.value = [...permissionIndex.value.allIds];
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  }
}

async function loadRoles(): Promise<void> {
  if (requiresTenantContext.value) {
    roles.value = [];
    pagination.total = 0;
    return;
  }

  loading.value = true;
  try {
    const res = await fetchRoles({
      page: pagination.current,
      per_page: pagination.pageSize,
    });
    roles.value = res.items;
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

function handleTableChange(pag: TablePaginationConfig): void {
  pagination.current = pag.current ?? 1;
  pagination.pageSize = pag.pageSize ?? 20;
  void loadRoles();
}

function openCreateDrawer(): void {
  editingRole.value = null;
  formState.name = '';
  formState.display_name = '';
  formState.description = '';
  checkedPermissionIds.value = [];
  expandAllTree();
  drawerOpen.value = true;
  formRef.value?.clearValidate();
}

async function openEditDrawer(record: RoleItem): Promise<void> {
  editingRole.value = record;
  formState.name = record.name;
  formState.display_name = record.display_name ?? '';
  formState.description = record.description ?? '';
  checkedPermissionIds.value = extractPermissionIdsFromRole(record);
  expandAllTree();
  drawerOpen.value = true;
  formRef.value?.clearValidate();

  loadingDetail.value = true;
  try {
    const fresh = await fetchRole(record.id);
    if (editingRole.value?.id === record.id) {
      editingRole.value = fresh;
      formState.name = fresh.name;
      formState.display_name = fresh.display_name ?? '';
      formState.description = fresh.description ?? '';
      checkedPermissionIds.value = extractPermissionIdsFromRole(fresh);
    }
  } catch {
    // Keep table record snapshot if detail endpoint is unavailable
  } finally {
    loadingDetail.value = false;
  }
}

async function handleSubmit(): Promise<void> {
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }

  // Ensure ancestor menu nodes are included whenever any child permission is selected
  const finalSet = new Set<number>(checkedPermissionIds.value);
  for (const id of checkedPermissionIds.value) {
    addAncestors(finalSet, id);
  }
  const finalIds = Array.from(finalSet).sort((a, b) => a - b);

  saving.value = true;
  try {
    if (editingRole.value) {
      const payload: Partial<RoleUpsertPayload> = {
        display_name: formState.display_name.trim() || null,
        description: formState.description.trim() || null,
        permission_ids: finalIds,
      };
      if (!editingRole.value.is_system) {
        payload.name = formState.name.trim();
      }
      await updateRole(editingRole.value.id, payload);
      message.success(t('common.updateSuccess'));
    } else {
      const payload: RoleUpsertPayload = {
        name: formState.name.trim(),
        display_name: formState.display_name.trim() || null,
        description: formState.description.trim() || null,
        permission_ids: finalIds,
      };
      await createRole(payload);
      message.success(t('common.createSuccess'));
    }

    drawerOpen.value = false;
    await loadRoles();
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: RoleItem): Promise<void> {
  if (record.is_system) {
    message.warning(t('iam.roles.systemLocked'));
    return;
  }
  try {
    await deleteRole(record.id);
    message.success(t('common.deleteSuccess'));
    await loadRoles();
  } catch (err: unknown) {
    message.error(formatErrorMessage(err));
  }
}

onMounted(async () => {
  await Promise.all([loadPermissions(), loadRoles()]);
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('iam.roles.title') }}</h1>
        <p class="page-header-subtitle">{{ t('iam.roles.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button size="small" :loading="loading" :disabled="requiresTenantContext" @click="loadRoles">
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <span v-permission="'iam.roles.manage'" class="inline-action">
          <a-button
            id="role-create-btn"
            type="primary"
            size="small"
            :disabled="requiresTenantContext"
            @click="openCreateDrawer"
          >
            <template #icon><PlusOutlined /></template>
            {{ t('iam.roles.create') }}
          </a-button>
        </span>
      </div>
    </div>

    <a-alert
      v-if="requiresTenantContext"
      type="warning"
      show-icon
      :message="isZh ? '请先在顶部切换并选定一个具体租户，再配置租户角色与权限树。' : 'Select an active tenant in the header before managing tenant roles.'"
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
        size="small"
        row-key="id"
        :columns="columns"
        :data-source="roles"
        :loading="loading"
        :pagination="tablePagination"
        :scroll="{ x: 960 }"
        @change="handleTableChange"
      >
        <template #emptyText>
          <a-empty :description="t('common.noData')" />
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <span class="role-code-cell mono-text">
              <SafetyCertificateOutlined class="role-icon" />
              <span>{{ record.name }}</span>
            </span>
          </template>

          <template v-else-if="column.key === 'display_name'">
            <span>{{ record.display_name || '--' }}</span>
          </template>

          <template v-else-if="column.key === 'description'">
            <span>{{ record.description || '--' }}</span>
          </template>

          <template v-else-if="column.key === 'is_system'">
            <a-tag :color="record.is_system ? 'purple' : 'default'">
              {{ record.is_system ? t('iam.roles.isSystem') : t('iam.roles.customRole') }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'permissions_count'">
            <span class="tabular-nums">
              {{ record.permissions?.length ?? record.permission_ids?.length ?? 0 }}
            </span>
          </template>

          <template v-else-if="column.key === 'users_count'">
            <span class="tabular-nums">{{ record.users_count ?? 0 }}</span>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <span v-permission="'iam.roles.manage'" class="inline-action">
                <a-button type="link" size="small" @click="openEditDrawer(record)">
                  <template #icon><EditOutlined /></template>
                  {{ t('common.edit') }}
                </a-button>
              </span>

              <span v-permission="'iam.roles.manage'" class="inline-action">
                <a-popconfirm
                  :title="t('common.confirmDelete', { name: record.display_name || record.name })"
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  :disabled="Boolean(record.is_system)"
                  @confirm="handleDelete(record)"
                >
                  <a-button
                    type="link"
                    size="small"
                    danger
                    :disabled="Boolean(record.is_system)"
                    :title="record.is_system ? t('iam.roles.systemLocked') : undefined"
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
      :title="editingRole ? t('iam.roles.edit') : t('iam.roles.create')"
      :width="600"
      :destroy-on-close="false"
    >
      <a-spin :spinning="loadingDetail">
        <a-form ref="formRef" layout="vertical" :model="formState">
          <div class="form-two-col">
            <a-form-item
              name="name"
              :label="t('iam.roles.name')"
              :extra="editingRole?.is_system ? t('iam.roles.systemLocked') : undefined"
              :rules="[
                { required: true, whitespace: true, message: t('iam.roles.namePlaceholder') },
                {
                  pattern: /^[a-zA-Z0-9_.-]+$/,
                  message: t('iam.roles.namePlaceholder'),
                },
              ]"
            >
              <a-input
                v-model:value="formState.name"
                class="mono-text"
                :maxlength="64"
                :disabled="Boolean(editingRole?.is_system)"
                :placeholder="t('iam.roles.namePlaceholder')"
              />
            </a-form-item>

            <a-form-item name="display_name" :label="t('iam.roles.displayName')">
              <a-input
                v-model:value="formState.display_name"
                :maxlength="128"
                :placeholder="t('iam.roles.displayNamePlaceholder')"
              />
            </a-form-item>
          </div>

          <a-form-item name="description" :label="t('iam.roles.description')">
            <a-textarea
              v-model:value="formState.description"
              :rows="2"
              :maxlength="255"
              :placeholder="t('iam.roles.descriptionPlaceholder')"
            />
          </a-form-item>

          <div class="perm-tree-section">
            <div class="perm-tree-header">
              <div class="perm-tree-title-group">
                <span class="perm-tree-title">{{ t('iam.roles.permissions') }}</span>
                <a-tag color="blue" class="tabular-nums">
                  {{ t('iam.roles.permissionCount', { count: checkedPermissionIds.length }) }}
                </a-tag>
              </div>

              <div class="perm-tree-tools">
                <a-button size="small" @click="selectAllPermissions">
                  <template #icon><CheckSquareOutlined /></template>
                  {{ isZh ? '全选' : 'Select All' }}
                </a-button>
                <a-button size="small" @click="clearAllPermissions">
                  <template #icon><ClearOutlined /></template>
                  {{ isZh ? '清空' : 'Clear' }}
                </a-button>
                <a-button size="small" @click="expandAllTree">
                  <template #icon><PlusSquareOutlined /></template>
                  {{ t('iam.departments.expandAll') }}
                </a-button>
                <a-button size="small" @click="collapseAllTree">
                  <template #icon><MinusSquareOutlined /></template>
                  {{ t('iam.departments.collapseAll') }}
                </a-button>
              </div>
            </div>

            <div class="perm-tree-box">
              <a-tree
                v-if="antTreeData.length > 0"
                v-model:expandedKeys="expandedTreeKeys"
                checkable
                check-strictly
                block-node
                :selectable="false"
                :tree-data="antTreeData"
                :checked-keys="checkedKeysProp"
                @check="handleTreeCheck"
              >
                <template #title="slotProps">
                  <span class="tree-node-row">
                    <span class="tree-node-label">{{ slotProps.permLabel }}</span>
                    <a-tag
                      :color="getPermissionTypeColor(slotProps.permType)"
                      class="compact-tag"
                    >
                      {{ getPermissionTypeLabel(slotProps.permType) }}
                    </a-tag>
                    <span
                      v-if="slotProps.permLabel !== slotProps.permName"
                      class="tree-node-code mono-text"
                    >
                      {{ slotProps.permName }}
                    </span>
                  </span>
                </template>
              </a-tree>
              <a-empty v-else :description="t('common.noData')" />
            </div>
          </div>
        </a-form>
      </a-spin>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="drawerOpen = false">{{ t('common.cancel') }}</a-button>
          <span v-permission="'iam.roles.manage'" class="inline-action">
            <a-button type="primary" :loading="saving" @click="handleSubmit">
              {{ t('common.save') }}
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

.role-code-cell {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-weight: 600;
  color: var(--text-primary);
}

.role-icon {
  color: var(--accent-primary);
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

.perm-tree-section {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.perm-tree-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.perm-tree-title-group {
  display: flex;
  align-items: center;
  gap: 8px;
}

.perm-tree-title {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.perm-tree-tools {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.perm-tree-box {
  padding: 10px 12px;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
  background-color: var(--bg-surface-subtle);
  max-height: 420px;
  overflow-y: auto;
}

.tree-node-row {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.tree-node-label {
  font-weight: 500;
  color: var(--text-primary);
}

.compact-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
}

.tree-node-code {
  font-size: 11px;
  color: var(--text-muted);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 640px) {
  .form-two-col {
    grid-template-columns: 1fr;
  }
}
</style>
