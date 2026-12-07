import type { TableColumnType } from 'ant-design-vue';
import type { ListQueryParams } from './phase1';
import type { BuyBoxPatrolResult } from './phase4';
import type { ExternalChangeSummary } from './phase5';

export type AttributionWindow = '3d' | '14d' | '30d';
export type DisplayCurrency = 'USD' | 'CAD' | 'MXN';
export type SyncState = 'synced' | 'pending' | 'failed';

export type CampaignType =
  | 'sponsored_products'
  | 'sponsored_brands'
  | 'sponsored_videos'
  | 'dss';

export type TargetingType = 'auto' | 'manual' | 'audience';
export type CampaignStatus = 'enabled' | 'paused' | 'scheduled' | 'ended' | 'proposal';
export type AdEntityStatus = 'enabled' | 'paused';
export type KeywordMatchType = 'exact' | 'phrase' | 'broad';
export type NegativeKeywordMatchType = 'negative_exact' | 'negative_phrase';
export type StockStatus = 'in_stock' | 'low_stock' | 'out_of_stock';
export type HarvestedStatus = 'none' | 'harvested' | 'negated';

export const WALMART_PLACEMENTS = [
  'search_ingrid',
  'buy_box',
  'item_page',
  'home_page',
  'search_carousel',
] as const;

export type PlacementType = (typeof WALMART_PLACEMENTS)[number];

export const WALMART_DEVICES = ['desktop', 'mobile', 'app'] as const;

export type DeviceType = (typeof WALMART_DEVICES)[number];

export interface ApiRequestOptions {
  idempotencyKey?: string;
  mockFault?: 'reject' | 'rate_limit' | 'transient_once' | string;
  displayCurrency?: DisplayCurrency | string;
  attributionWindow?: AttributionWindow;
  signal?: AbortSignal;
}

export interface MetricSummary {
  impressions: number;
  clicks: number;
  spend: string | number;
  advertised_sales: string | number;
  other_sales: string | number;
  sales: string | number;
  orders: number;
  units: number;
  roas: string | number;
  acos: string | number;
  tacos: string | number;
  ctr: string | number;
  cpc: string | number;
  cpm?: string | number;
  cvr: string | number;
  currency?: string;
  window?: AttributionWindow;
  store_total_sales?: string | number | null;
}

export type ReadinessLevel = 'green' | 'yellow' | 'red';
export type ReadinessCheckStatus = 'pass' | 'warn' | 'fail';

export interface ReadinessCheckItem {
  key: 'buy_box_and_stock' | 'top_128_eligibility' | 'retail_readiness_quality' | string;
  passed: boolean;
  status?: ReadinessCheckStatus | string;
  code?: string;
  label?: string;
  message?: string;
  reason_code?: string;
  details?: Record<string, unknown>;
}

export interface ReadinessVerdict {
  level: ReadinessLevel;
  retail_ready: boolean;
  search_ingrid_eligible: boolean;
  checks: ReadinessCheckItem[];
  warnings?: string[];
  product_id?: number;
  item_id?: string;
  sku?: string;
}

export interface CatalogProductItem {
  id: number;
  tenant_id: number;
  store_id: number;
  store_name?: string | null;
  store_code?: string | null;
  marketplace?: string | null;
  currency?: string | null;
  item_id: string;
  sku: string;
  title: string;
  brand: string | null;
  product_line: string | null;
  category_name: string | null;
  image_url: string | null;
  price: string | number;
  inventory_qty: number;
  stock_status: StockStatus | string;
  has_buy_box: boolean;
  buy_box_price: string | number | null;
  organic_rank: number | null;
  category_match: boolean;
  rating: string | number;
  review_count: number;
  listing_score: number;
  retail_ready: boolean;
  search_ingrid_eligible?: boolean;
  auto_pause_on_stockout: boolean;
  last_checked_at: string | null;
  readiness?: ReadinessVerdict | null;
  active_ad_items_count?: number;
  guard_paused_ad_items_count?: number;
  guard_execution?: BuyBoxPatrolResult | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface CatalogProductQuery extends ListQueryParams {
  store_id?: number;
  marketplace?: string;
  stock_status?: StockStatus | string;
  has_buy_box?: boolean;
  retail_ready?: boolean;
  search_ingrid_eligible?: boolean;
  top_128_only?: boolean;
  brand?: string;
  product_line?: string;
  attribution_window?: AttributionWindow;
  display_currency?: DisplayCurrency | string;
}

export interface CatalogReadinessCheckPayload {
  product_ids?: number[];
  store_id?: number;
  item_ids?: string[];
}

export interface CatalogReadinessResultItem {
  product_id?: number;
  item_id?: string;
  sku?: string;
  readiness: ReadinessVerdict;
}

export interface CatalogReadinessCheckResponse {
  items: CatalogReadinessResultItem[];
  verdict?: ReadinessVerdict;
}

export interface CatalogGuardUpdatePayload {
  auto_pause_on_stockout?: boolean;
  stock_status?: StockStatus | string;
  has_buy_box?: boolean;
  inventory_qty?: number;
  run_guard_now?: boolean;
}

export type PlacementMultipliers = Partial<Record<PlacementType, string | number>> & {
  [key: string]: string | number | undefined;
};

export type PlatformMultipliers = Partial<Record<DeviceType, string | number>> & {
  [key: string]: string | number | undefined;
};

export type MultiplierMatrixMap = Record<PlacementType, Record<DeviceType, string>>;

export interface MultiplierMatrixResult {
  base_bid: string;
  max_effective_bid: string;
  increase_pct: string;
  multiplier_factor: string;
  exceeds_warning: boolean;
  warn_threshold: string;
  max_placement?: PlacementType;
  max_device?: DeviceType;
  matrix: MultiplierMatrixMap;
}

export interface CampaignExtraAttributes {
  placement_multipliers?: PlacementMultipliers;
  platform_multipliers?: PlatformMultipliers;
  bidding_strategy?: string | null;
  dayparting_enabled?: boolean;
  base_bid?: string | number;
  [key: string]: unknown;
}

export interface AdCampaignItem {
  id: number;
  tenant_id: number;
  platform_id: number;
  platform_code?: string | null;
  platform_name?: string | null;
  ad_account_id: number;
  ad_account_name?: string | null;
  ad_account_external_id?: string | null;
  store_id?: number | null;
  store_name?: string | null;
  account_type?: '3p_seller' | '1p_supplier' | string | null;
  marketplace?: string | null;
  brand?: string | null;
  product_line?: string | null;
  owner_user_id?: number | null;
  owner_name?: string | null;
  currency?: string | null;
  external_id: string;
  name: string;
  campaign_type: CampaignType | string;
  targeting_type: TargetingType | string;
  status: CampaignStatus | string;
  daily_budget: string | number;
  total_budget: string | number | null;
  budget_rollover: boolean;
  start_date: string | null;
  end_date: string | null;
  sync_state: SyncState;
  sync_error: string | null;
  last_synced_at: string | null;
  external_updated_at?: string | null;
  externally_modified?: boolean;
  external_change_summary?: ExternalChangeSummary | null;
  extra_attributes?: CampaignExtraAttributes | null;
  placement_multipliers?: PlacementMultipliers;
  platform_multipliers?: PlatformMultipliers;
  bidding_strategy?: string | null;
  ad_groups_count?: number;
  dss_line_items_count?: number;
  metrics?: MetricSummary | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface CampaignCreatePayload {
  ad_account_id: number;
  name: string;
  campaign_type: CampaignType | string;
  targeting_type: TargetingType | string;
  status?: CampaignStatus | string;
  daily_budget: string | number;
  total_budget?: string | number | null;
  budget_rollover?: boolean;
  start_date: string;
  end_date?: string | null;
  placement_multipliers?: PlacementMultipliers;
  platform_multipliers?: PlatformMultipliers;
  bidding_strategy?: string | null;
  extra_attributes?: CampaignExtraAttributes | null;
}

export interface CampaignUpdatePayload extends Partial<CampaignCreatePayload> {
  external_id?: string;
}

export interface CampaignMultipliersPayload {
  base_bid?: string | number;
  placement_multipliers: PlacementMultipliers;
  platform_multipliers: PlatformMultipliers;
  bidding_strategy?: string | null;
  warn_threshold?: string | number;
}

export interface CampaignClonePayload {
  target_ad_account_id: number;
  name?: string;
  status?: CampaignStatus | string;
  include_ad_groups?: boolean;
  include_items?: boolean;
  include_keywords?: boolean;
  include_negative_keywords?: boolean;
  daily_budget?: string | number;
  total_budget?: string | number | null;
  start_date?: string;
  end_date?: string | null;
}

export interface AdGroupItem {
  id: number;
  tenant_id: number;
  ad_account_id: number;
  ad_account_name?: string | null;
  campaign_id: number;
  campaign_name?: string | null;
  campaign_type?: CampaignType | string | null;
  targeting_type?: TargetingType | string | null;
  marketplace?: string | null;
  currency?: string | null;
  external_id: string;
  name: string;
  status: AdEntityStatus | string;
  default_bid: string | number;
  sync_state: SyncState;
  sync_error: string | null;
  external_updated_at?: string | null;
  externally_modified?: boolean;
  external_change_summary?: ExternalChangeSummary | null;
  extra_attributes?: Record<string, unknown> | null;
  items_count?: number;
  keywords_count?: number;
  metrics?: MetricSummary | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface AdGroupCreatePayload {
  ad_account_id?: number;
  campaign_id: number;
  name: string;
  status?: AdEntityStatus | string;
  default_bid: string | number;
  extra_attributes?: Record<string, unknown> | null;
}

export type AdGroupUpdatePayload = Partial<AdGroupCreatePayload>;

export interface AdItemRecord {
  id: number;
  tenant_id: number;
  ad_account_id: number;
  ad_account_name?: string | null;
  campaign_id: number;
  campaign_name?: string | null;
  ad_group_id: number;
  ad_group_name?: string | null;
  catalog_product_id: number | null;
  catalog_product?: CatalogProductItem | null;
  readiness?: ReadinessVerdict | null;
  marketplace?: string | null;
  currency?: string | null;
  external_id: string;
  item_id: string;
  sku: string;
  title: string;
  bid: string | number | null;
  status: AdEntityStatus | string;
  paused_by_guard: boolean;
  sync_state: SyncState;
  sync_error: string | null;
  extra_attributes?: Record<string, unknown> | null;
  metrics?: MetricSummary | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface AdItemCreatePayload {
  ad_account_id?: number;
  campaign_id?: number;
  ad_group_id: number;
  catalog_product_id?: number | null;
  item_id?: string;
  sku?: string;
  title?: string;
  bid?: string | number | null;
  status?: AdEntityStatus | string;
}

export type AdItemUpdatePayload = Partial<AdItemCreatePayload>;

export interface AdKeywordItem {
  id: number;
  tenant_id: number;
  ad_account_id: number;
  ad_account_name?: string | null;
  campaign_id: number;
  campaign_name?: string | null;
  ad_group_id: number;
  ad_group_name?: string | null;
  marketplace?: string | null;
  currency?: string | null;
  external_id: string;
  keyword_text: string;
  match_type: KeywordMatchType | string;
  bid: string | number;
  status: AdEntityStatus | string;
  sync_state: SyncState;
  sync_error: string | null;
  external_updated_at?: string | null;
  externally_modified?: boolean;
  external_change_summary?: ExternalChangeSummary | null;
  extra_attributes?: Record<string, unknown> | null;
  metrics?: MetricSummary | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface AdKeywordCreatePayload {
  ad_account_id?: number;
  campaign_id?: number;
  ad_group_id: number;
  keyword_text: string;
  match_type: KeywordMatchType | string;
  bid: string | number;
  status?: AdEntityStatus | string;
}

export type AdKeywordUpdatePayload = Partial<AdKeywordCreatePayload>;

export interface AdNegativeKeywordItem {
  id: number;
  tenant_id: number;
  ad_account_id: number;
  ad_account_name?: string | null;
  campaign_id: number;
  campaign_name?: string | null;
  ad_group_id: number | null;
  ad_group_name?: string | null;
  marketplace?: string | null;
  external_id: string;
  keyword_text: string;
  match_type: NegativeKeywordMatchType | string;
  status: AdEntityStatus | string;
  sync_state: SyncState;
  sync_error: string | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface AdNegativeKeywordCreatePayload {
  ad_account_id?: number;
  campaign_id: number;
  ad_group_id?: number | null;
  keyword_text: string;
  match_type: NegativeKeywordMatchType | string;
  status?: AdEntityStatus | string;
}

export type AdNegativeKeywordUpdatePayload = Partial<AdNegativeKeywordCreatePayload>;

export interface SearchTermItem {
  id?: number;
  tenant_id?: number;
  account_id: number;
  ad_account_id?: number;
  ad_account_name?: string | null;
  campaign_id: number;
  campaign_name?: string | null;
  ad_group_id: number;
  ad_group_name?: string | null;
  metric_date?: string | null;
  search_term: string;
  source_type: 'auto' | 'keyword' | string;
  source_keyword_id?: number | null;
  source_keyword_text?: string | null;
  currency?: string | null;
  harvested_status: HarvestedStatus | string;
  impressions?: number;
  clicks?: number;
  spend?: string | number;
  sales?: string | number;
  advertised_sales?: string | number;
  other_sales?: string | number;
  orders?: number;
  units?: number;
  roas?: string | number;
  acos?: string | number;
  ctr?: string | number;
  cpc?: string | number;
  cvr?: string | number;
  metrics?: MetricSummary | null;
}

export interface SearchTermHarvestEntry {
  search_term: string;
  source_ad_group_id?: number;
  ad_group_id?: number;
  target_ad_group_id?: number;
  match_type?: KeywordMatchType | string;
  bid?: string | number;
}

export interface SearchTermHarvestPayload {
  target_ad_group_id?: number;
  match_type?: KeywordMatchType | string;
  bid?: string | number;
  items: SearchTermHarvestEntry[];
}

export interface SearchTermNegateEntry {
  search_term: string;
  campaign_id?: number;
  ad_group_id?: number | null;
  match_type?: NegativeKeywordMatchType | string;
}

export interface SearchTermNegatePayload {
  level?: 'campaign' | 'ad_group';
  campaign_id?: number;
  ad_group_id?: number | null;
  match_type?: NegativeKeywordMatchType | string;
  items: SearchTermNegateEntry[];
}

export interface SearchTermActionResponse {
  processed: number;
  created_count?: number;
  skipped_count?: number;
  created_keywords?: AdKeywordItem[];
  created_negative_keywords?: AdNegativeKeywordItem[];
}

export interface AdEntityListQuery extends ListQueryParams {
  platform_id?: number;
  store_id?: number;
  ad_account_id?: number;
  account_id?: number;
  account_type?: '3p_seller' | '1p_supplier' | string;
  marketplace?: string;
  brand?: string;
  product_line?: string;
  owner_user_id?: number;
  campaign_id?: number;
  ad_group_id?: number;
  campaign_type?: CampaignType | string;
  targeting_type?: TargetingType | string;
  match_type?: string;
  status?: string;
  sync_state?: SyncState | string;
  date_from?: string;
  date_to?: string;
  attribution_window?: AttributionWindow;
  display_currency?: DisplayCurrency | string;
  sort_by?: string;
  sort_dir?: 'asc' | 'desc';
}

export type CampaignListQuery = AdEntityListQuery;
export type AdGroupListQuery = AdEntityListQuery;
export type AdItemListQuery = AdEntityListQuery;
export type AdKeywordListQuery = AdEntityListQuery;
export type AdNegativeKeywordListQuery = AdEntityListQuery;

export interface SearchTermQuery extends AdEntityListQuery {
  source_type?: 'auto' | 'keyword' | string;
  harvested_status?: HarvestedStatus | string;
  min_clicks?: number;
  min_spend?: number | string;
  min_orders?: number;
}

export interface InlineEditPayload {
  field: string;
  value: string | number | boolean | null;
  idempotency_key: string;
}

export interface InlineEditInput {
  field: string;
  value: string | number | boolean | null;
  idempotency_key?: string;
}

export type BatchMutationAction =
  | 'enable'
  | 'pause'
  | 'set_bid'
  | 'adjust_bid_pct'
  | 'adjust_bid_fixed'
  | 'set_default_bid'
  | 'adjust_default_bid_pct'
  | 'adjust_default_bid_fixed'
  | 'set_daily_budget'
  | 'adjust_daily_budget_pct'
  | 'adjust_daily_budget_fixed'
  | 'set_cpm_bid'
  | 'adjust_cpm_bid_pct'
  | 'adjust_cpm_bid_fixed'
  | 'set_budget'
  | 'adjust_budget_pct'
  | 'adjust_budget_fixed'
  | string;

export type BatchValueType = 'fixed' | 'percent' | 'delta_fixed' | 'delta_percent' | string;

export interface BatchMutationPayload {
  ids: number[];
  action: BatchMutationAction;
  value_type?: BatchValueType | null;
  value?: string | number | null;
  force_async?: boolean;
  idempotency_key?: string;
}

export interface BatchMutationItemResult {
  id: number;
  status: 'success' | 'failed' | 'skipped' | string;
  sync_state?: SyncState;
  error?: string | null;
}

export type AsyncTaskStatus =
  | 'pending'
  | 'processing'
  | 'running'
  | 'completed'
  | 'failed'
  | 'partial_failed'
  | string;

export interface AsyncTaskItem {
  id: number;
  tenant_id?: number;
  user_id?: number;
  user_name?: string | null;
  task_type: string;
  format: 'csv' | 'xlsx' | string | null;
  status: AsyncTaskStatus;
  progress: number;
  total_rows: number;
  processed_rows: number;
  file_name: string | null;
  file_size: number | null;
  result_summary: Record<string, unknown> | null;
  error_message: string | null;
  created_at: string | null;
  started_at: string | null;
  finished_at: string | null;
  expires_at: string | null;
}

export interface BatchMutationResponse {
  mode: 'sync' | 'async';
  total: number;
  succeeded: number;
  failed: number;
  task_id?: number | null;
  task?: AsyncTaskItem | null;
  items?: BatchMutationItemResult[];
  errors?: Array<{ id: number; message: string }>;
}

export type ExportDataset =
  | 'campaigns'
  | 'ad_groups'
  | 'items'
  | 'keywords'
  | 'negative_keywords'
  | 'search_terms'
  | 'catalog_products'
  | 'dss_line_items'
  | string;

export type ExportFormat = 'csv' | 'xlsx';

export interface ExportRequestPayload {
  dataset: ExportDataset;
  format: ExportFormat;
  filters?: Record<string, unknown>;
  attribution_window?: AttributionWindow;
  display_currency?: DisplayCurrency | string;
}

export interface TaskListQuery extends ListQueryParams {
  task_type?: string;
  status?: AsyncTaskStatus;
  format?: ExportFormat | string;
}

export interface ProTableColumn<T = Record<string, unknown>> extends TableColumnType<T> {
  key: string;
  defaultVisible?: boolean;
  hideable?: boolean;
  isNumeric?: boolean;
}

export interface ProTablePaginationConfig {
  current: number;
  pageSize: number;
  total: number;
  pageSizeOptions?: string[];
}
