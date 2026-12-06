import {
  buildRequestConfig,
  normalizePaginatedResponse,
  requestDelete,
  requestGet,
  requestPost,
  requestPut,
} from './http';
import type { PaginatedResponse } from '@/types/phase1';
import type { ApiRequestOptions } from '@/types/phase2';
import type {
  AdCreativeItem,
  AdCreativePayload,
  AdCreativeQuery,
  MockReviewCreativePayload,
} from '@/types/phase4';

function cleanQueryParams(raw?: Record<string, unknown>): Record<string, unknown> | undefined {
  if (!raw) {
    return undefined;
  }
  const cleaned: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(raw)) {
    if (value === undefined || value === null || value === '') {
      continue;
    }
    cleaned[key] = value;
  }
  return cleaned;
}

export async function fetchCreatives(
  params?: AdCreativeQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AdCreativeItem>> {
  const data = await requestGet<unknown>(
    '/ads/creatives',
    cleanQueryParams(params),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AdCreativeItem>(data);
}

export async function fetchCreative(
  id: number,
  options?: ApiRequestOptions,
): Promise<AdCreativeItem> {
  return requestGet<AdCreativeItem>(`/ads/creatives/${id}`, undefined, buildRequestConfig(options));
}

export async function createCreative(
  payload: AdCreativePayload,
  options?: ApiRequestOptions,
): Promise<AdCreativeItem> {
  return requestPost<AdCreativeItem>(
    '/ads/creatives',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateCreative(
  id: number,
  payload: Partial<AdCreativePayload>,
  options?: ApiRequestOptions,
): Promise<AdCreativeItem> {
  return requestPut<AdCreativeItem>(
    `/ads/creatives/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteCreative(id: number, options?: ApiRequestOptions): Promise<void> {
  await requestDelete(`/ads/creatives/${id}`, buildRequestConfig(options, undefined, true));
}

export async function submitCreative(
  id: number,
  options?: ApiRequestOptions,
): Promise<AdCreativeItem> {
  return requestPost<AdCreativeItem>(
    `/ads/creatives/${id}/submit`,
    {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function mockReviewCreative(
  id: number,
  payload: MockReviewCreativePayload,
  options?: ApiRequestOptions,
): Promise<AdCreativeItem> {
  return requestPost<AdCreativeItem>(
    `/ads/creatives/${id}/mock-review`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}
