import {
  normalizeArrayResponse,
  normalizePaginatedResponse,
  requestDelete,
  requestGet,
  requestPost,
  requestPut,
} from './http';
import type {
  AuditLogItem,
  AuditLogQuery,
  DataScopeItem,
  DataScopeQuery,
  DataScopeUpsertPayload,
  DepartmentItem,
  DepartmentUpsertPayload,
  ListQueryParams,
  PaginatedResponse,
  PermissionTreeNode,
  RoleItem,
  RoleUpsertPayload,
  UserCreatePayload,
  UserListQuery,
  UserProfile,
  UserUpdatePayload,
} from '@/types/phase1';

export async function fetchDepartments(
  params?: Record<string, unknown>,
): Promise<DepartmentItem[]> {
  const data = await requestGet<unknown>('/iam/departments', params);
  return normalizeArrayResponse<DepartmentItem>(data);
}

export async function fetchDepartment(id: number): Promise<DepartmentItem> {
  return requestGet<DepartmentItem>(`/iam/departments/${id}`);
}

export async function createDepartment(payload: DepartmentUpsertPayload): Promise<DepartmentItem> {
  return requestPost<DepartmentItem>('/iam/departments', payload);
}

export async function updateDepartment(
  id: number,
  payload: Partial<DepartmentUpsertPayload>,
): Promise<DepartmentItem> {
  return requestPut<DepartmentItem>(`/iam/departments/${id}`, payload);
}

export async function deleteDepartment(id: number): Promise<void> {
  await requestDelete(`/iam/departments/${id}`);
}

export async function fetchUsers(params?: UserListQuery): Promise<PaginatedResponse<UserProfile>> {
  const data = await requestGet<unknown>('/iam/users', params);
  return normalizePaginatedResponse<UserProfile>(data);
}

export async function fetchUser(id: number): Promise<UserProfile> {
  return requestGet<UserProfile>(`/iam/users/${id}`);
}

export async function createUser(payload: UserCreatePayload): Promise<UserProfile> {
  return requestPost<UserProfile>('/iam/users', payload);
}

export async function updateUser(
  id: number,
  payload: UserUpdatePayload,
): Promise<UserProfile> {
  return requestPut<UserProfile>(`/iam/users/${id}`, payload);
}

export async function deleteUser(id: number): Promise<void> {
  await requestDelete(`/iam/users/${id}`);
}

export async function fetchRoles(params?: ListQueryParams): Promise<PaginatedResponse<RoleItem>> {
  const data = await requestGet<unknown>('/iam/roles', params);
  return normalizePaginatedResponse<RoleItem>(data);
}

export async function fetchRole(id: number): Promise<RoleItem> {
  return requestGet<RoleItem>(`/iam/roles/${id}`);
}

export async function createRole(payload: RoleUpsertPayload): Promise<RoleItem> {
  return requestPost<RoleItem>('/iam/roles', payload);
}

export async function updateRole(
  id: number,
  payload: Partial<RoleUpsertPayload>,
): Promise<RoleItem> {
  return requestPut<RoleItem>(`/iam/roles/${id}`, payload);
}

export async function deleteRole(id: number): Promise<void> {
  await requestDelete(`/iam/roles/${id}`);
}

export async function fetchPermissionsTree(): Promise<PermissionTreeNode[]> {
  const data = await requestGet<unknown>('/iam/permissions/tree');
  return normalizeArrayResponse<PermissionTreeNode>(data);
}

export async function fetchDataScopes(
  params?: DataScopeQuery,
): Promise<PaginatedResponse<DataScopeItem>> {
  const data = await requestGet<unknown>('/iam/data-scopes', params);
  return normalizePaginatedResponse<DataScopeItem>(data);
}

export async function upsertDataScope(payload: DataScopeUpsertPayload): Promise<DataScopeItem> {
  return requestPut<DataScopeItem>('/iam/data-scopes', payload);
}

export async function fetchAuditLogs(
  params?: AuditLogQuery,
): Promise<PaginatedResponse<AuditLogItem>> {
  const data = await requestGet<unknown>('/audit-logs', params);
  return normalizePaginatedResponse<AuditLogItem>(data);
}

export async function fetchAuditLog(id: number): Promise<AuditLogItem> {
  return requestGet<AuditLogItem>(`/audit-logs/${id}`);
}
