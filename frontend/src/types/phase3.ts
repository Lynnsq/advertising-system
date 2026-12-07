import type { PaginationMeta } from './phase1';
import type {
  ApiRequestOptions,
  AttributionWindow,
  CampaignType,
  DeviceType,
  DisplayCurrency,
  MetricSummary,
  PlacementType,
  TargetingType,
} from './phase2';

export type TrendGranularity = 'day' | 'week' | 'month';

export const ANNOTATION_EVENT_TYPES = [
  'manual_bid_change',
  'manual_status_change',
  'budget_change',
  'rule_executed',
  'listing_price_change',
  'stockout',
  'lost_buy_box',
  'external_sync',
] as const;

export type AnnotationEventType = (typeof ANNOTATION_EVENT_TYPES)[number];

export const DRILLDOWN_LEVELS = [
  'platform',
  'marketplace',
  'store',
  'account_type',
  'account',
  'brand',
  'product_line',
  'owner',
  'campaign',
  'ad_group',
  'keyword',
  'dss_line_item',
] as const;

export type DrilldownLevel = (typeof DRILLDOWN_LEVELS)[number];

export const QUADRANT_ENTITY_TYPES = [
  'campaign',
  'ad_group',
  'item',
  'keyword',
  'dss_line_item',
  'account',
] as const;

export type QuadrantEntityType = (typeof QUADRANT_ENTITY_TYPES)[number];

export const QUADRANT_MODES = ['spend_roas', 'spend_acos', 'clicks_cvr'] as const;

export type QuadrantMode = (typeof QUADRANT_MODES)[number];

export const QUADRANT_CLASSIFICATIONS = ['star', 'potential', 'waste', 'observe'] as const;

export type QuadrantClassification = (typeof QUADRANT_CLASSIFICATIONS)[number];

export const TREND_METRIC_KEYS = [
  'spend',
  'sales',
  'advertised_sales',
  'other_sales',
  'roas',
  'acos',
  'tacos',
  'ctr',
  'cpc',
  'cpm',
  'cvr',
  'orders',
  'units',
  'impressions',
  'clicks',
] as const;

export type TrendMetricKey = (typeof TREND_METRIC_KEYS)[number];

export const PLACEMENT_METRIC_KEYS = [
  'spend',
  'sales',
  'advertised_sales',
  'other_sales',
  'roas',
  'acos',
  'ctr',
  'cpc',
  'cpm',
  'cvr',
  'impressions',
  'clicks',
  'orders',
] as const;

export type PlacementMetricKey = (typeof PLACEMENT_METRIC_KEYS)[number];

export type DashboardKpiCardKey =
  | 'spend'
  | 'sales'
  | 'roas'
  | 'acos'
  | 'tacos'
  | 'ctr'
  | 'cpc'
  | 'cvr';

export type FunnelStageKey = 'impressions' | 'clicks' | 'orders' | 'units' | 'sales';

export interface AnalyticsFilterParams {
  date_from?: string;
  date_to?: string;
  attribution_window?: AttributionWindow;
  display_currency?: DisplayCurrency | string;
  platform_id?: number;
  marketplace?: string;
  store_id?: number;
  account_type?: '3p_seller' | '1p_supplier' | string;
  ad_account_id?: number;
  brand?: string;
  product_line?: string;
  owner_user_id?: number;
  campaign_id?: number;
  ad_group_id?: number;
  campaign_type?: CampaignType | string;
  targeting_type?: TargetingType | string;
  [key: string]: unknown;
}

export interface AnalyticsPeriodMeta {
  date_from: string;
  date_to: string;
  days: number;
  previous_date_from: string;
  previous_date_to: string;
}

export interface KpiMetricSummary extends MetricSummary {
  advertised_sales_share?: string | number;
  other_sales_share?: string | number;
  store_total_sales?: string | number | null;
  organic_sales?: string | number | null;
}

export interface KpiDeltaMetric {
  current?: string | number;
  previous?: string | number;
  delta: string | number;
  change_pct: string | number | null;
  direction?: 'up' | 'down' | 'flat' | string;
}

export interface KpiSalesBreakdown {
  advertised_sales: string | number;
  other_sales: string | number;
  advertised_share: string | number;
  other_share: string | number;
}

export interface DashboardKpiCardItem {
  key: DashboardKpiCardKey | string;
  value: string | number;
  previous_value?: string | number;
  delta?: string | number;
  change_pct: string | number | null;
  direction?: 'up' | 'down' | 'flat' | string;
  higher_is_better?: boolean;
  format?: 'currency' | 'currency4' | 'ratio' | 'percent' | 'decimal' | 'number' | string;
  currency?: string;
  breakdown?: KpiSalesBreakdown;
  store_total_sales?: string | number | null;
  organic_sales?: string | number | null;
}

export interface DashboardKpiResponse {
  currency: string;
  attribution_window: AttributionWindow;
  period: AnalyticsPeriodMeta;
  current: KpiMetricSummary;
  previous: KpiMetricSummary;
  changes: Record<string, KpiDeltaMetric>;
  kpis: DashboardKpiCardItem[];
  scope_summary: {
    accounts_count: number;
    stores_count: number;
  };
}

export interface DashboardTrendsQuery extends AnalyticsFilterParams {
  granularity?: TrendGranularity;
  compare?: boolean;
  event_types?: AnnotationEventType[] | string[] | string;
}

export interface TrendSeriesPoint {
  bucket_key: string;
  aligned_bucket_key?: string;
  label?: string;
  date_from?: string;
  date_to?: string;
  impressions: number;
  clicks: number;
  orders: number;
  units: number;
  spend: string | number;
  advertised_sales: string | number;
  other_sales: string | number;
  sales: string | number;
  store_total_sales?: string | number | null;
  organic_sales?: string | number | null;
  roas: string | number;
  acos: string | number;
  tacos: string | number;
  ctr: string | number;
  cpc: string | number;
  cpm?: string | number;
  cvr: string | number;
}

export interface TrendAnnotationItem {
  id: number;
  account_id: number;
  account_name?: string | null;
  entity_type: string;
  entity_id: number | null;
  event_date: string;
  bucket_key: string;
  event_at: string;
  event_type: AnnotationEventType | string;
  title: string;
  detail: Record<string, unknown> | null;
  actor_name: string;
}

export interface DashboardTrendsResponse {
  currency: string;
  attribution_window: AttributionWindow;
  granularity: TrendGranularity;
  compare: boolean;
  period: AnalyticsPeriodMeta;
  totals?: KpiMetricSummary;
  previous_totals?: KpiMetricSummary | null;
  series: TrendSeriesPoint[];
  previous_series: TrendSeriesPoint[];
  annotations: TrendAnnotationItem[];
}

export interface DrilldownQuery extends AnalyticsFilterParams {
  level?: DrilldownLevel;
  sort_by?: string;
  sort_dir?: 'asc' | 'desc';
  keyword?: string;
  page?: number;
  per_page?: number;
}

export interface DrilldownRowItem {
  dimension_key: string;
  dimension_id: number | string | null;
  label: string;
  code: string | null;
  level: DrilldownLevel;
  next_level: DrilldownLevel | null;
  filter_param: string | null;
  filter_value: string | number | null;
  meta: Record<string, unknown> | null;
  metrics: MetricSummary;
  spend_share: string | number;
  sales_share: string | number;
}

export interface DrilldownResponse {
  currency: string;
  attribution_window: AttributionWindow;
  level: DrilldownLevel;
  next_level: DrilldownLevel | null;
  available_levels: DrilldownLevel[];
  period: AnalyticsPeriodMeta;
  summary: MetricSummary;
  items: DrilldownRowItem[];
  pagination: PaginationMeta;
}

export interface PlacementCellItem extends MetricSummary {
  placement_type: PlacementType | string;
  device_type: DeviceType | string;
  spend_share: string | number;
  sales_share: string | number;
  metrics?: MetricSummary;
}

export interface PlacementSummaryItem extends MetricSummary {
  placement_type?: PlacementType | string;
  device_type?: DeviceType | string;
  spend_share: string | number;
  sales_share: string | number;
  metrics?: MetricSummary;
}

export interface PlacementMatrixResponse {
  currency: string;
  attribution_window: AttributionWindow;
  period: AnalyticsPeriodMeta;
  placements: PlacementType[];
  devices: DeviceType[];
  summary: MetricSummary;
  cells: PlacementCellItem[];
  matrix: Record<string, Record<string, PlacementCellItem>>;
  by_placement: PlacementSummaryItem[];
  by_device: PlacementSummaryItem[];
}

export interface QuadrantQuery extends AnalyticsFilterParams {
  entity_type?: QuadrantEntityType;
  mode?: QuadrantMode;
  x_metric?: string;
  y_metric?: string;
  x_benchmark?: number | string;
  y_benchmark?: number | string;
  limit?: number;
}

export interface QuadrantPointItem {
  entity_type?: QuadrantEntityType | string;
  entity_id: number;
  dimension_key?: string;
  label: string;
  code?: string | null;
  x: string | number;
  y: string | number;
  size?: string | number;
  quadrant: QuadrantClassification;
  metrics: MetricSummary;
  meta?: Record<string, unknown> | null;
}

export interface QuadrantCounts {
  star: number;
  potential: number;
  waste: number;
  observe: number;
  total: number;
}

export interface QuadrantSummaryCounts {
  total_entities?: number;
  star?: number;
  potential?: number;
  waste?: number;
  observe?: number;
  counts?: Record<QuadrantClassification, number>;
  [key: string]: unknown;
}

export interface QuadrantResponse {
  currency: string;
  attribution_window: AttributionWindow;
  entity_type: QuadrantEntityType;
  mode: QuadrantMode;
  x_metric: string;
  y_metric: string;
  size_metric?: string;
  higher_y_is_better: boolean;
  x_benchmark: string | number;
  y_benchmark: string | number;
  benchmark_source?: {
    x: string;
    y: string;
  };
  period: AnalyticsPeriodMeta;
  summary: MetricSummary | QuadrantSummaryCounts;
  quadrant_counts?: QuadrantCounts;
  items: QuadrantPointItem[];
  points?: QuadrantPointItem[];
}

export interface FunnelStageItem {
  key: FunnelStageKey | string;
  value: string | number;
  previous_value?: string | number;
  delta?: string | number;
  change_pct?: string | number | null;
  direction?: 'up' | 'down' | 'flat' | string;
  step_conversion_rate?: string | number | null;
  cumulative_conversion_rate?: string | number | null;
  format?: 'number' | 'currency' | string;
  units_per_order?: string | number;
  advertised_sales?: string | number;
  other_sales?: string | number;
  advertised_sales_share?: string | number;
  other_sales_share?: string | number;
  aov?: string | number;
  currency?: string;
}

export interface FunnelConversionsSummary {
  ctr: string | number;
  cvr: string | number;
  impression_to_order_rate: string | number;
  units_per_order: string | number;
  aov: string | number;
  cost_per_order: string | number;
  revenue_per_click: string | number;
}

export interface FunnelResponse {
  currency: string;
  attribution_window: AttributionWindow;
  period: AnalyticsPeriodMeta;
  totals: MetricSummary;
  previous_totals: MetricSummary;
  stages: FunnelStageItem[];
  conversions: FunnelConversionsSummary;
}

export type AnalyticsRequestOptions = ApiRequestOptions;
