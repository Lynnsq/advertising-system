import {
  buildRequestConfig,
  newIdempotencyKey,
  normalizePaginatedResponse,
  requestDelete,
  requestGet,
  requestPatch,
  requestPost,
  requestPut,
} from './http';
import type { PaginatedResponse } from '@/types/phase1';
import type {
  AdCampaignItem,
  AdEntityListQuery,
  AdGroupCreatePayload,
  AdGroupItem,
  AdGroupListQuery,
  AdGroupUpdatePayload,
  AdItemCreatePayload,
  AdItemListQuery,
  AdItemRecord,
  AdItemUpdatePayload,
  AdKeywordCreatePayload,
  AdKeywordItem,
  AdKeywordListQuery,
  AdKeywordUpdatePayload,
  AdNegativeKeywordCreatePayload,
  AdNegativeKeywordItem,
  AdNegativeKeywordListQuery,
  AdNegativeKeywordUpdatePayload,
  ApiRequestOptions,
  BatchMutationPayload,
  BatchMutationResponse,
  CampaignClonePayload,
  CampaignCreatePayload,
  CampaignListQuery,
  CampaignMultipliersPayload,
  CampaignUpdatePayload,
  InlineEditInput,
  InlineEditPayload,
  MultiplierMatrixResult,
  SearchTermActionResponse,
  SearchTermHarvestPayload,
  SearchTermItem,
  SearchTermNegatePayload,
  SearchTermQuery,
} from '@/types/phase2';

function buildListParams(
  params?: AdEntityListQuery | SearchTermQuery,
  options?: ApiRequestOptions,
): Record<string, unknown> {
  return {
    ...(params ?? {}),
    ...(options?.attributionWindow && !params?.attribution_window
      ? { attribution_window: options.attributionWindow }
      : {}),
    ...(options?.displayCurrency && !params?.display_currency
      ? { display_currency: options.displayCurrency }
      : {}),
  };
}

function resolveInlineMutation(
  payload: InlineEditInput,
  options?: ApiRequestOptions,
): { body: InlineEditPayload; optionsWithKey: ApiRequestOptions } {
  const key = payload.idempotency_key?.trim() || options?.idempotencyKey?.trim() || newIdempotencyKey();
  return {
    body: {
      field: payload.field,
      value: payload.value,
      idempotency_key: key,
    },
    optionsWithKey: {
      ...(options ?? {}),
      idempotencyKey: key,
    },
  };
}

function resolveBatchMutation(
  payload: BatchMutationPayload,
  options?: ApiRequestOptions,
): { body: BatchMutationPayload; optionsWithKey: ApiRequestOptions } {
  const key = payload.idempotency_key?.trim() || options?.idempotencyKey?.trim() || newIdempotencyKey();
  return {
    body: {
      ...payload,
      idempotency_key: key,
    },
    optionsWithKey: {
      ...(options ?? {}),
      idempotencyKey: key,
    },
  };
}

// ============================
// Campaigns
// ============================

export async function fetchCampaigns(
  params?: CampaignListQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AdCampaignItem>> {
  const data = await requestGet<unknown>(
    '/ads/campaigns',
    buildListParams(params, options),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AdCampaignItem>(data);
}

export async function fetchCampaign(
  id: number,
  params?: Pick<CampaignListQuery, 'attribution_window' | 'display_currency'>,
  options?: ApiRequestOptions,
): Promise<AdCampaignItem> {
  return requestGet<AdCampaignItem>(
    `/ads/campaigns/${id}`,
    buildListParams(params, options),
    buildRequestConfig(options),
  );
}

export async function createCampaign(
  payload: CampaignCreatePayload,
  options?: ApiRequestOptions,
): Promise<AdCampaignItem> {
  return requestPost<AdCampaignItem>(
    '/ads/campaigns',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateCampaign(
  id: number,
  payload: CampaignUpdatePayload,
  options?: ApiRequestOptions,
): Promise<AdCampaignItem> {
  return requestPut<AdCampaignItem>(
    `/ads/campaigns/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteCampaign(id: number, options?: ApiRequestOptions): Promise<void> {
  await requestDelete(`/ads/campaigns/${id}`, buildRequestConfig(options, undefined, true));
}

export async function inlineUpdateCampaign(
  id: number,
  payload: InlineEditInput,
  options?: ApiRequestOptions,
): Promise<AdCampaignItem> {
  const { body, optionsWithKey } = resolveInlineMutation(payload, options);
  return requestPatch<AdCampaignItem>(
    `/ads/campaigns/${id}/inline`,
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

export async function retryCampaignSync(
  id: number,
  options?: ApiRequestOptions,
): Promise<AdCampaignItem> {
  return requestPost<AdCampaignItem>(
    `/ads/campaigns/${id}/retry-sync`,
    {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateCampaignMultipliers(
  id: number,
  payload: CampaignMultipliersPayload,
  options?: ApiRequestOptions,
): Promise<AdCampaignItem> {
  return requestPut<AdCampaignItem>(
    `/ads/campaigns/${id}/multipliers`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function previewCampaignMultipliers(
  payload: CampaignMultipliersPayload,
  options?: ApiRequestOptions,
): Promise<MultiplierMatrixResult>;
export async function previewCampaignMultipliers(
  id: number,
  payload: CampaignMultipliersPayload,
  options?: ApiRequestOptions,
): Promise<MultiplierMatrixResult>;
export async function previewCampaignMultipliers(
  idOrPayload: number | CampaignMultipliersPayload,
  payloadOrOptions?: CampaignMultipliersPayload | ApiRequestOptions,
  maybeOptions?: ApiRequestOptions,
): Promise<MultiplierMatrixResult> {
  if (typeof idOrPayload === 'number') {
    const payload = payloadOrOptions as CampaignMultipliersPayload;
    return requestPost<MultiplierMatrixResult>(
      `/ads/campaigns/${idOrPayload}/multipliers/preview`,
      payload,
      buildRequestConfig(maybeOptions),
    );
  }
  const options = payloadOrOptions as ApiRequestOptions | undefined;
  return requestPost<MultiplierMatrixResult>(
    '/ads/campaigns/multipliers/preview',
    idOrPayload,
    buildRequestConfig(options),
  );
}

export async function cloneCampaign(
  id: number,
  payload: CampaignClonePayload,
  options?: ApiRequestOptions,
): Promise<AdCampaignItem> {
  return requestPost<AdCampaignItem>(
    `/ads/campaigns/${id}/clone`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function batchCampaigns(
  payload: BatchMutationPayload,
  options?: ApiRequestOptions,
): Promise<BatchMutationResponse> {
  const { body, optionsWithKey } = resolveBatchMutation(payload, options);
  return requestPost<BatchMutationResponse>(
    '/ads/campaigns/batch',
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

// ============================
// AdGroups
// ============================

export async function fetchAdGroups(
  params?: AdGroupListQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AdGroupItem>> {
  const data = await requestGet<unknown>(
    '/ads/ad-groups',
    buildListParams(params, options),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AdGroupItem>(data);
}

export async function createAdGroup(
  payload: AdGroupCreatePayload,
  options?: ApiRequestOptions,
): Promise<AdGroupItem> {
  return requestPost<AdGroupItem>(
    '/ads/ad-groups',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateAdGroup(
  id: number,
  payload: AdGroupUpdatePayload,
  options?: ApiRequestOptions,
): Promise<AdGroupItem> {
  return requestPut<AdGroupItem>(
    `/ads/ad-groups/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteAdGroup(id: number, options?: ApiRequestOptions): Promise<void> {
  await requestDelete(`/ads/ad-groups/${id}`, buildRequestConfig(options, undefined, true));
}

export async function inlineUpdateAdGroup(
  id: number,
  payload: InlineEditInput,
  options?: ApiRequestOptions,
): Promise<AdGroupItem> {
  const { body, optionsWithKey } = resolveInlineMutation(payload, options);
  return requestPatch<AdGroupItem>(
    `/ads/ad-groups/${id}/inline`,
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

export async function retryAdGroupSync(
  id: number,
  options?: ApiRequestOptions,
): Promise<AdGroupItem> {
  return requestPost<AdGroupItem>(
    `/ads/ad-groups/${id}/retry-sync`,
    {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function batchAdGroups(
  payload: BatchMutationPayload,
  options?: ApiRequestOptions,
): Promise<BatchMutationResponse> {
  const { body, optionsWithKey } = resolveBatchMutation(payload, options);
  return requestPost<BatchMutationResponse>(
    '/ads/ad-groups/batch',
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

// ============================
// Promoted Items
// ============================

export async function fetchAdItems(
  params?: AdItemListQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AdItemRecord>> {
  const data = await requestGet<unknown>(
    '/ads/items',
    buildListParams(params, options),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AdItemRecord>(data);
}

export async function createAdItem(
  payload: AdItemCreatePayload,
  options?: ApiRequestOptions,
): Promise<AdItemRecord> {
  return requestPost<AdItemRecord>(
    '/ads/items',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateAdItem(
  id: number,
  payload: AdItemUpdatePayload,
  options?: ApiRequestOptions,
): Promise<AdItemRecord> {
  return requestPut<AdItemRecord>(
    `/ads/items/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteAdItem(id: number, options?: ApiRequestOptions): Promise<void> {
  await requestDelete(`/ads/items/${id}`, buildRequestConfig(options, undefined, true));
}

export async function inlineUpdateAdItem(
  id: number,
  payload: InlineEditInput,
  options?: ApiRequestOptions,
): Promise<AdItemRecord> {
  const { body, optionsWithKey } = resolveInlineMutation(payload, options);
  return requestPatch<AdItemRecord>(
    `/ads/items/${id}/inline`,
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

export async function retryAdItemSync(
  id: number,
  options?: ApiRequestOptions,
): Promise<AdItemRecord> {
  return requestPost<AdItemRecord>(
    `/ads/items/${id}/retry-sync`,
    {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function batchAdItems(
  payload: BatchMutationPayload,
  options?: ApiRequestOptions,
): Promise<BatchMutationResponse> {
  const { body, optionsWithKey } = resolveBatchMutation(payload, options);
  return requestPost<BatchMutationResponse>(
    '/ads/items/batch',
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

// ============================
// Keywords
// ============================

export async function fetchAdKeywords(
  params?: AdKeywordListQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AdKeywordItem>> {
  const data = await requestGet<unknown>(
    '/ads/keywords',
    buildListParams(params, options),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AdKeywordItem>(data);
}

export async function createAdKeyword(
  payload: AdKeywordCreatePayload,
  options?: ApiRequestOptions,
): Promise<AdKeywordItem> {
  return requestPost<AdKeywordItem>(
    '/ads/keywords',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateAdKeyword(
  id: number,
  payload: AdKeywordUpdatePayload,
  options?: ApiRequestOptions,
): Promise<AdKeywordItem> {
  return requestPut<AdKeywordItem>(
    `/ads/keywords/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteAdKeyword(id: number, options?: ApiRequestOptions): Promise<void> {
  await requestDelete(`/ads/keywords/${id}`, buildRequestConfig(options, undefined, true));
}

export async function inlineUpdateAdKeyword(
  id: number,
  payload: InlineEditInput,
  options?: ApiRequestOptions,
): Promise<AdKeywordItem> {
  const { body, optionsWithKey } = resolveInlineMutation(payload, options);
  return requestPatch<AdKeywordItem>(
    `/ads/keywords/${id}/inline`,
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

export async function retryAdKeywordSync(
  id: number,
  options?: ApiRequestOptions,
): Promise<AdKeywordItem> {
  return requestPost<AdKeywordItem>(
    `/ads/keywords/${id}/retry-sync`,
    {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function batchAdKeywords(
  payload: BatchMutationPayload,
  options?: ApiRequestOptions,
): Promise<BatchMutationResponse> {
  const { body, optionsWithKey } = resolveBatchMutation(payload, options);
  return requestPost<BatchMutationResponse>(
    '/ads/keywords/batch',
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

// ============================
// Negative Keywords
// ============================

export async function fetchNegativeKeywords(
  params?: AdNegativeKeywordListQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AdNegativeKeywordItem>> {
  const data = await requestGet<unknown>(
    '/ads/negative-keywords',
    buildListParams(params, options),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AdNegativeKeywordItem>(data);
}

export async function createNegativeKeyword(
  payload: AdNegativeKeywordCreatePayload,
  options?: ApiRequestOptions,
): Promise<AdNegativeKeywordItem> {
  return requestPost<AdNegativeKeywordItem>(
    '/ads/negative-keywords',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateNegativeKeyword(
  id: number,
  payload: AdNegativeKeywordUpdatePayload,
  options?: ApiRequestOptions,
): Promise<AdNegativeKeywordItem> {
  return requestPut<AdNegativeKeywordItem>(
    `/ads/negative-keywords/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteNegativeKeyword(
  id: number,
  options?: ApiRequestOptions,
): Promise<void> {
  await requestDelete(`/ads/negative-keywords/${id}`, buildRequestConfig(options, undefined, true));
}

export async function inlineUpdateNegativeKeyword(
  id: number,
  payload: InlineEditInput,
  options?: ApiRequestOptions,
): Promise<AdNegativeKeywordItem> {
  const { body, optionsWithKey } = resolveInlineMutation(payload, options);
  return requestPatch<AdNegativeKeywordItem>(
    `/ads/negative-keywords/${id}/inline`,
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

export async function retryNegativeKeywordSync(
  id: number,
  options?: ApiRequestOptions,
): Promise<AdNegativeKeywordItem> {
  return requestPost<AdNegativeKeywordItem>(
    `/ads/negative-keywords/${id}/retry-sync`,
    {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function batchNegativeKeywords(
  payload: BatchMutationPayload,
  options?: ApiRequestOptions,
): Promise<BatchMutationResponse> {
  const { body, optionsWithKey } = resolveBatchMutation(payload, options);
  return requestPost<BatchMutationResponse>(
    '/ads/negative-keywords/batch',
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

// ============================
// Search Terms
// ============================

export async function fetchSearchTerms(
  params?: SearchTermQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<SearchTermItem>> {
  const data = await requestGet<unknown>(
    '/ads/search-terms',
    buildListParams(params, options),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<SearchTermItem>(data);
}

export async function harvestSearchTerms(
  payload: SearchTermHarvestPayload,
  options?: ApiRequestOptions,
): Promise<SearchTermActionResponse> {
  return requestPost<SearchTermActionResponse>(
    '/ads/search-terms/harvest',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function negateSearchTerms(
  payload: SearchTermNegatePayload,
  options?: ApiRequestOptions,
): Promise<SearchTermActionResponse> {
  return requestPost<SearchTermActionResponse>(
    '/ads/search-terms/negate',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}
