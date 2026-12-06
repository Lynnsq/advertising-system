import {
  normalizeArrayResponse,
  normalizePaginatedResponse,
  requestDelete,
  requestGet,
  requestPatch,
  requestPost,
  requestPut,
} from './http';
import type {
  AdAccountItem,
  AdAccountListQuery,
  AdAccountUpsertPayload,
  AdPlatformItem,
  AdPlatformUpdatePayload,
  CredentialListQuery,
  CredentialTestResult,
  CredentialUpsertPayload,
  DictionaryListQuery,
  DictionaryUpsertPayload,
  ExchangeRateItem,
  ExchangeRateListQuery,
  ExchangeRateUpsertPayload,
  PaginatedResponse,
  PlatformCredentialItem,
  StoreItem,
  StoreListQuery,
  StoreUpsertPayload,
  SystemDictionaryItem,
  TenantItem,
  TenantSettingsUpdatePayload,
} from '@/types/phase1';

export async function fetchPlatforms(
  params?: Record<string, unknown>,
): Promise<AdPlatformItem[]> {
  const data = await requestGet<unknown>('/settings/platforms', params);
  return normalizeArrayResponse<AdPlatformItem>(data);
}

export async function updatePlatform(
  id: number,
  payload: AdPlatformUpdatePayload,
): Promise<AdPlatformItem> {
  return requestPatch<AdPlatformItem>(`/settings/platforms/${id}`, payload);
}

export async function fetchStores(
  params?: StoreListQuery,
): Promise<PaginatedResponse<StoreItem>> {
  const data = await requestGet<unknown>('/settings/stores', params);
  return normalizePaginatedResponse<StoreItem>(data);
}

export async function fetchStore(id: number): Promise<StoreItem> {
  return requestGet<StoreItem>(`/settings/stores/${id}`);
}

export async function createStore(payload: StoreUpsertPayload): Promise<StoreItem> {
  return requestPost<StoreItem>('/settings/stores', payload);
}

export async function updateStore(
  id: number,
  payload: Partial<StoreUpsertPayload>,
): Promise<StoreItem> {
  return requestPut<StoreItem>(`/settings/stores/${id}`, payload);
}

export async function deleteStore(id: number): Promise<void> {
  await requestDelete(`/settings/stores/${id}`);
}

export async function fetchCredentials(
  params?: CredentialListQuery,
): Promise<PaginatedResponse<PlatformCredentialItem>> {
  const data = await requestGet<unknown>('/settings/credentials', params);
  return normalizePaginatedResponse<PlatformCredentialItem>(data);
}

export async function fetchCredential(id: number): Promise<PlatformCredentialItem> {
  return requestGet<PlatformCredentialItem>(`/settings/credentials/${id}`);
}

export async function createCredential(
  payload: CredentialUpsertPayload,
): Promise<PlatformCredentialItem> {
  return requestPost<PlatformCredentialItem>('/settings/credentials', payload);
}

export async function updateCredential(
  id: number,
  payload: Partial<CredentialUpsertPayload>,
): Promise<PlatformCredentialItem> {
  return requestPut<PlatformCredentialItem>(`/settings/credentials/${id}`, payload);
}

export async function deleteCredential(id: number): Promise<void> {
  await requestDelete(`/settings/credentials/${id}`);
}

export async function testCredential(id: number): Promise<CredentialTestResult> {
  return requestPost<CredentialTestResult>(`/settings/credentials/${id}/test`);
}

export async function fetchAdAccounts(
  params?: AdAccountListQuery,
): Promise<PaginatedResponse<AdAccountItem>> {
  const data = await requestGet<unknown>('/settings/ad-accounts', params);
  return normalizePaginatedResponse<AdAccountItem>(data);
}

export async function fetchAdAccount(id: number): Promise<AdAccountItem> {
  return requestGet<AdAccountItem>(`/settings/ad-accounts/${id}`);
}

export async function createAdAccount(
  payload: AdAccountUpsertPayload,
): Promise<AdAccountItem> {
  return requestPost<AdAccountItem>('/settings/ad-accounts', payload);
}

export async function updateAdAccount(
  id: number,
  payload: Partial<AdAccountUpsertPayload>,
): Promise<AdAccountItem> {
  return requestPut<AdAccountItem>(`/settings/ad-accounts/${id}`, payload);
}

export async function deleteAdAccount(id: number): Promise<void> {
  await requestDelete(`/settings/ad-accounts/${id}`);
}

export async function fetchExchangeRates(
  params?: ExchangeRateListQuery,
): Promise<PaginatedResponse<ExchangeRateItem>> {
  const data = await requestGet<unknown>('/settings/exchange-rates', params);
  return normalizePaginatedResponse<ExchangeRateItem>(data);
}

export async function upsertExchangeRate(
  payload: ExchangeRateUpsertPayload,
): Promise<ExchangeRateItem> {
  return requestPut<ExchangeRateItem>('/settings/exchange-rates', payload);
}

export async function deleteExchangeRate(id: number): Promise<void> {
  await requestDelete(`/settings/exchange-rates/${id}`);
}

export async function fetchTenantSettings(): Promise<TenantItem> {
  return requestGet<TenantItem>('/settings/tenant');
}

export async function updateTenantSettings(
  payload: TenantSettingsUpdatePayload,
): Promise<TenantItem> {
  return requestPut<TenantItem>('/settings/tenant', payload);
}

export async function fetchDictionaries(
  params?: DictionaryListQuery,
): Promise<PaginatedResponse<SystemDictionaryItem>> {
  const data = await requestGet<unknown>('/settings/dictionaries', params);
  return normalizePaginatedResponse<SystemDictionaryItem>(data);
}

export async function createDictionary(
  payload: DictionaryUpsertPayload,
): Promise<SystemDictionaryItem> {
  return requestPost<SystemDictionaryItem>('/settings/dictionaries', payload);
}

export async function updateDictionary(
  id: number,
  payload: Partial<DictionaryUpsertPayload>,
): Promise<SystemDictionaryItem> {
  return requestPut<SystemDictionaryItem>(`/settings/dictionaries/${id}`, payload);
}

export async function deleteDictionary(id: number): Promise<void> {
  await requestDelete(`/settings/dictionaries/${id}`);
}
