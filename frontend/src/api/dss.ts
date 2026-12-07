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
  ApiRequestOptions,
  BatchMutationPayload,
  BatchMutationResponse,
  InlineEditInput,
  InlineEditPayload,
} from '@/types/phase2';
import type {
  ApprovalInterceptedResult,
  DssLineItem,
  DssLineItemCreatePayload,
  DssLineItemListQuery,
  DssLineItemUpdatePayload,
} from '@/types/phase5';

function buildListParams(
  params?: DssLineItemListQuery | Pick<DssLineItemListQuery, 'attribution_window' | 'display_currency'>,
  options?: ApiRequestOptions,
): Record<string, unknown> {
  const merged: Record<string, unknown> = {
    ...(params ?? {}),
    ...(options?.attributionWindow && !params?.attribution_window
      ? { attribution_window: options.attributionWindow }
      : {}),
    ...(options?.displayCurrency && !params?.display_currency
      ? { display_currency: options.displayCurrency }
      : {}),
  };

  const cleaned: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(merged)) {
    if (value === undefined || value === null || value === '') {
      continue;
    }
    cleaned[key] = value;
  }
  return cleaned;
}

function resolveInlineMutation(
  payload: InlineEditInput,
  options?: ApiRequestOptions,
): { body: InlineEditPayload; optionsWithKey: ApiRequestOptions } {
  const key =
    payload.idempotency_key?.trim() || options?.idempotencyKey?.trim() || newIdempotencyKey();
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
  const key =
    payload.idempotency_key?.trim() || options?.idempotencyKey?.trim() || newIdempotencyKey();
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
// DSS Line Items
// ============================

export async function fetchDssLineItems(
  params?: DssLineItemListQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<DssLineItem>> {
  const data = await requestGet<unknown>(
    '/ads/dss/line-items',
    buildListParams(params, options),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<DssLineItem>(data);
}

export async function fetchDssLineItem(
  id: number,
  params?: Pick<DssLineItemListQuery, 'attribution_window' | 'display_currency'>,
  options?: ApiRequestOptions,
): Promise<DssLineItem> {
  return requestGet<DssLineItem>(
    `/ads/dss/line-items/${id}`,
    buildListParams(params, options),
    buildRequestConfig(options),
  );
}

export async function createDssLineItem(
  payload: DssLineItemCreatePayload,
  options?: ApiRequestOptions,
): Promise<DssLineItem> {
  return requestPost<DssLineItem>(
    '/ads/dss/line-items',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateDssLineItem(
  id: number,
  payload: DssLineItemUpdatePayload,
  options?: ApiRequestOptions,
): Promise<DssLineItem | ApprovalInterceptedResult> {
  return requestPut<DssLineItem | ApprovalInterceptedResult>(
    `/ads/dss/line-items/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteDssLineItem(
  id: number,
  options?: ApiRequestOptions,
): Promise<void> {
  await requestDelete(
    `/ads/dss/line-items/${id}`,
    buildRequestConfig(options, undefined, true),
  );
}

export async function inlineUpdateDssLineItem(
  id: number,
  payload: InlineEditInput,
  options?: ApiRequestOptions,
): Promise<DssLineItem | ApprovalInterceptedResult> {
  const { body, optionsWithKey } = resolveInlineMutation(payload, options);
  return requestPatch<DssLineItem | ApprovalInterceptedResult>(
    `/ads/dss/line-items/${id}/inline`,
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}

export async function retryDssLineItemSync(
  id: number,
  options?: ApiRequestOptions,
): Promise<DssLineItem> {
  return requestPost<DssLineItem>(
    `/ads/dss/line-items/${id}/retry-sync`,
    {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function batchMutateDssLineItems(
  payload: BatchMutationPayload,
  options?: ApiRequestOptions,
): Promise<BatchMutationResponse> {
  const { body, optionsWithKey } = resolveBatchMutation(payload, options);
  return requestPost<BatchMutationResponse>(
    '/ads/dss/line-items/batch',
    body,
    buildRequestConfig(optionsWithKey, undefined, true),
  );
}
