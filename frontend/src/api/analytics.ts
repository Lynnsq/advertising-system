import type { AxiosRequestConfig } from 'axios';
import { buildRequestConfig, requestGet } from './http';
import type { ApiRequestOptions } from '@/types/phase2';
import type {
  AnalyticsFilterParams,
  DashboardKpiResponse,
  DashboardTrendsQuery,
  DashboardTrendsResponse,
  DrilldownQuery,
  DrilldownResponse,
  FunnelResponse,
  PlacementMatrixResponse,
  QuadrantQuery,
  QuadrantResponse,
} from '@/types/phase3';

function sanitizeParams(raw?: Record<string, unknown>): Record<string, unknown> {
  const cleaned: Record<string, unknown> = {};
  if (!raw) {
    return cleaned;
  }

  for (const [key, value] of Object.entries(raw)) {
    if (value === undefined || value === null || value === '') {
      continue;
    }
    if (Array.isArray(value)) {
      if (value.length === 0) {
        continue;
      }
      cleaned[key] = value.join(',');
      continue;
    }
    cleaned[key] = value;
  }

  return cleaned;
}

function resolveRequestOptions(
  params?: AnalyticsFilterParams,
  options?: ApiRequestOptions,
): {
  queryParams: Record<string, unknown>;
  requestConfig: AxiosRequestConfig;
} {
  const displayCurrency =
    options?.displayCurrency ??
    (typeof params?.display_currency === 'string' && params.display_currency.trim() !== ''
      ? params.display_currency.trim()
      : undefined);

  const attributionWindow = options?.attributionWindow ?? params?.attribution_window;

  const queryParams = sanitizeParams({
    ...(params ?? {}),
    ...(attributionWindow ? { attribution_window: attributionWindow } : {}),
    ...(displayCurrency ? { display_currency: displayCurrency } : {}),
  });

  const mergedOptions: ApiRequestOptions = {
    ...(options ?? {}),
    displayCurrency,
    attributionWindow,
  };

  return {
    queryParams,
    requestConfig: buildRequestConfig(mergedOptions),
  };
}

export async function fetchDashboardKpi(
  params?: AnalyticsFilterParams,
  options?: ApiRequestOptions,
): Promise<DashboardKpiResponse> {
  const { queryParams, requestConfig } = resolveRequestOptions(params, options);
  return requestGet<DashboardKpiResponse>('/dashboard/kpi', queryParams, requestConfig);
}

export async function fetchDashboardTrends(
  params?: DashboardTrendsQuery,
  options?: ApiRequestOptions,
): Promise<DashboardTrendsResponse> {
  const normalizedParams: DashboardTrendsQuery = {
    ...(params ?? {}),
    ...(typeof params?.compare === 'boolean' ? { compare: params.compare ? 1 : 0 } : {}),
  } as unknown as DashboardTrendsQuery;
  const { queryParams, requestConfig } = resolveRequestOptions(normalizedParams, options);
  return requestGet<DashboardTrendsResponse>('/dashboard/trends', queryParams, requestConfig);
}

export async function fetchAnalyticsDrilldown(
  params?: DrilldownQuery,
  options?: ApiRequestOptions,
): Promise<DrilldownResponse> {
  const { queryParams, requestConfig } = resolveRequestOptions(params, options);
  return requestGet<DrilldownResponse>('/analytics/drilldown', queryParams, requestConfig);
}

export async function fetchAnalyticsPlacements(
  params?: AnalyticsFilterParams,
  options?: ApiRequestOptions,
): Promise<PlacementMatrixResponse> {
  const { queryParams, requestConfig } = resolveRequestOptions(params, options);
  const raw = await requestGet<PlacementMatrixResponse>(
    '/analytics/placements',
    queryParams,
    requestConfig,
  );
  return {
    ...raw,
    by_placement: Array.isArray(raw.by_placement)
      ? raw.by_placement
      : Object.values(raw.by_placement ?? {}),
    by_device: Array.isArray(raw.by_device)
      ? raw.by_device
      : Object.values(raw.by_device ?? {}),
  };
}

export async function fetchAnalyticsQuadrant(
  params?: QuadrantQuery,
  options?: ApiRequestOptions,
): Promise<QuadrantResponse> {
  const { queryParams, requestConfig } = resolveRequestOptions(params, options);
  const raw = await requestGet<QuadrantResponse>('/analytics/quadrant', queryParams, requestConfig);
  const items = Array.isArray(raw.items)
    ? raw.items
    : Array.isArray(raw.points)
      ? raw.points
      : [];
  return {
    ...raw,
    items,
    points: Array.isArray(raw.points) ? raw.points : items,
  };
}

export async function fetchAnalyticsFunnel(
  params?: AnalyticsFilterParams,
  options?: ApiRequestOptions,
): Promise<FunnelResponse> {
  const { queryParams, requestConfig } = resolveRequestOptions(params, options);
  return requestGet<FunnelResponse>('/analytics/funnel', queryParams, requestConfig);
}
