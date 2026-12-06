import {
  buildRequestConfig,
  normalizePaginatedResponse,
  requestGet,
  requestPatch,
  requestPost,
} from './http';
import type { PaginatedResponse } from '@/types/phase1';
import type {
  ApiRequestOptions,
  CatalogGuardUpdatePayload,
  CatalogProductItem,
  CatalogProductQuery,
  CatalogReadinessCheckPayload,
  CatalogReadinessCheckResponse,
  CatalogReadinessResultItem,
  ReadinessVerdict,
} from '@/types/phase2';
import type { BuyBoxPatrolPayload, BuyBoxPatrolResult } from '@/types/phase4';

function isReadinessVerdict(value: unknown): value is ReadinessVerdict {
  if (typeof value !== 'object' || value === null) {
    return false;
  }
  const candidate = value as Record<string, unknown>;
  return (
    typeof candidate.level === 'string' &&
    typeof candidate.retail_ready === 'boolean' &&
    Array.isArray(candidate.checks)
  );
}

function normalizeReadinessResponse(payload: unknown): CatalogReadinessCheckResponse {
  if (isReadinessVerdict(payload)) {
    return {
      items: [
        {
          product_id: payload.product_id,
          item_id: payload.item_id,
          sku: payload.sku,
          readiness: payload,
        },
      ],
      verdict: payload,
    };
  }

  if (Array.isArray(payload)) {
    const items: CatalogReadinessResultItem[] = payload
      .map((entry): CatalogReadinessResultItem | null => {
        if (isReadinessVerdict(entry)) {
          return {
            product_id: entry.product_id,
            item_id: entry.item_id,
            sku: entry.sku,
            readiness: entry,
          };
        }
        if (typeof entry === 'object' && entry !== null) {
          const rec = entry as Record<string, unknown>;
          if (isReadinessVerdict(rec.readiness)) {
            return {
              product_id: typeof rec.product_id === 'number' ? rec.product_id : undefined,
              item_id: typeof rec.item_id === 'string' ? rec.item_id : undefined,
              sku: typeof rec.sku === 'string' ? rec.sku : undefined,
              readiness: rec.readiness,
            };
          }
        }
        return null;
      })
      .filter((item): item is CatalogReadinessResultItem => item !== null);
    return {
      items,
      verdict: items.length === 1 ? items[0].readiness : undefined,
    };
  }

  if (typeof payload === 'object' && payload !== null) {
    const rec = payload as Record<string, unknown>;
    const rawList = Array.isArray(rec.items)
      ? rec.items
      : Array.isArray(rec.results)
        ? rec.results
        : null;
    if (rawList) {
      return normalizeReadinessResponse(rawList);
    }
    if (isReadinessVerdict(rec.verdict)) {
      return {
        items: [
          {
            product_id: rec.verdict.product_id,
            item_id: rec.verdict.item_id,
            sku: rec.verdict.sku,
            readiness: rec.verdict,
          },
        ],
        verdict: rec.verdict,
      };
    }
  }

  return { items: [] };
}

export async function fetchCatalogProducts(
  params?: CatalogProductQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<CatalogProductItem>> {
  const queryParams: Record<string, unknown> = {
    ...(params ?? {}),
    ...(options?.attributionWindow ? { attribution_window: options.attributionWindow } : {}),
    ...(options?.displayCurrency ? { display_currency: options.displayCurrency } : {}),
  };
  const data = await requestGet<unknown>(
    '/catalog/products',
    queryParams,
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<CatalogProductItem>(data);
}

export async function checkCatalogReadiness(
  payload: CatalogReadinessCheckPayload,
  options?: ApiRequestOptions,
): Promise<CatalogReadinessCheckResponse> {
  const data = await requestPost<unknown>(
    '/catalog/products/check-readiness',
    payload,
    buildRequestConfig(options, undefined, true),
  );
  return normalizeReadinessResponse(data);
}

export async function updateCatalogGuard(
  id: number,
  payload: CatalogGuardUpdatePayload,
  options?: ApiRequestOptions,
): Promise<CatalogProductItem> {
  return requestPatch<CatalogProductItem>(
    `/catalog/products/${id}/guard`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function patrolBuyBoxGuard(
  payload?: BuyBoxPatrolPayload,
  options?: ApiRequestOptions,
): Promise<BuyBoxPatrolResult> {
  return requestPost<BuyBoxPatrolResult>(
    '/catalog/products/guard/patrol',
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}
