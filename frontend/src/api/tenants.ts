import {
  normalizePaginatedResponse,
  requestDelete,
  requestGet,
  requestPost,
  requestPut,
} from './http';
import type {
  ListQueryParams,
  PaginatedResponse,
  TenantItem,
  TenantUpsertPayload,
} from '@/types/phase1';

export async function fetchTenants(params?: ListQueryParams): Promise<PaginatedResponse<TenantItem>> {
  const data = await requestGet<unknown>('/admin/tenants', params);
  return normalizePaginatedResponse<TenantItem>(data);
}

export async function fetchTenant(id: number): Promise<TenantItem> {
  return requestGet<TenantItem>(`/admin/tenants/${id}`);
}

export async function createTenant(payload: TenantUpsertPayload): Promise<TenantItem> {
  return requestPost<TenantItem>('/admin/tenants', payload);
}

export async function updateTenant(
  id: number,
  payload: Partial<TenantUpsertPayload>,
): Promise<TenantItem> {
  return requestPut<TenantItem>(`/admin/tenants/${id}`, payload);
}

export async function deleteTenant(id: number): Promise<void> {
  await requestDelete(`/admin/tenants/${id}`);
}
