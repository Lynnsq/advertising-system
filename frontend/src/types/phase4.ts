import type { ListQueryParams } from './phase1';
import type { AttributionWindow, StockStatus } from './phase2';

// ============================
// Buy Box & Stockout Guard
// ============================

export type BuyBoxGuardAction = 'paused' | 'restored' | 'skipped' | 'unchanged' | 'none' | string;

export interface BuyBoxPatrolPayload {
  store_id?: number;
  product_ids?: number[];
  dry_run?: boolean;
}

export interface BuyBoxPatrolProductOutcome {
  product_id: number;
  store_id?: number;
  item_id?: string;
  sku?: string;
  title?: string;
  stock_status?: StockStatus | string;
  has_buy_box?: boolean;
  inventory_qty?: number;
  auto_pause_on_stockout?: boolean;
  action: BuyBoxGuardAction;
  reason?: string | null;
  reason_code?: string | null;
  paused_count?: number;
  restored_count?: number;
  skipped_manual_count?: number;
  active_ad_items_count?: number;
  guard_paused_ad_items_count?: number;
  affected_item_ids?: number[];
  dry_run?: boolean;
}

export interface BuyBoxPatrolResult {
  dry_run?: boolean;
  patrolled_at?: string | null;
  checked_products?: number;
  paused_products?: number;
  restored_products?: number;
  paused_ad_items?: number;
  restored_ad_items?: number;
  skipped_manual_items?: number;
  annotations_created?: number;
  outcomes: BuyBoxPatrolProductOutcome[];
}

export interface CatalogGuardUpdatePayload {
  auto_pause_on_stockout?: boolean;
  stock_status?: StockStatus | string;
  has_buy_box?: boolean;
  inventory_qty?: number;
  run_guard_now?: boolean;
}

// ============================
// Automation Rule Engine
// ============================

export const AUTOMATION_ENTITY_TYPES = [
  'campaign',
  'ad_group',
  'keyword',
  'search_term',
  'item',
] as const;

export type AutomationEntityType = (typeof AUTOMATION_ENTITY_TYPES)[number];

export const AUTOMATION_EXECUTION_MODES = ['auto', 'approval', 'dry_run'] as const;

export type AutomationExecutionMode = (typeof AUTOMATION_EXECUTION_MODES)[number];

export const AUTOMATION_RULE_RUN_STATUSES = [
  'queued',
  'running',
  'previewed',
  'pending_approval',
  'completed',
  'partial_failed',
  'failed',
  'rejected',
] as const;

export type AutomationRuleRunStatus = (typeof AUTOMATION_RULE_RUN_STATUSES)[number];

export const AUTOMATION_CONDITION_OPERATORS = [
  'gt',
  'gte',
  'lt',
  'lte',
  'eq',
  'neq',
  '>',
  '>=',
  '<',
  '<=',
  '==',
  '!=',
] as const;

export type AutomationConditionOperator = (typeof AUTOMATION_CONDITION_OPERATORS)[number];

export const AUTOMATION_CONDITION_METRICS = [
  'spend',
  'sales',
  'roas',
  'acos',
  'cpc',
  'ctr',
  'cvr',
  'clicks',
  'impressions',
  'orders',
] as const;

export type AutomationConditionMetric = (typeof AUTOMATION_CONDITION_METRICS)[number];

export const AUTOMATION_ACTION_TYPES = [
  'adjust_bid_pct',
  'set_bid',
  'adjust_budget_pct',
  'set_budget',
  'pause',
  'enable',
  'add_negative_keyword',
] as const;

export type AutomationActionType = (typeof AUTOMATION_ACTION_TYPES)[number];

export interface AutomationConditionItem {
  metric: AutomationConditionMetric | string;
  operator: AutomationConditionOperator | string;
  value: number | string;
  lookback_days?: number;
  window_days?: number;
}

export interface AutomationConditionsConfig {
  logic?: 'and' | 'or' | 'AND' | 'OR' | string;
  match?: 'all' | 'any' | string;
  lookback_days?: number;
  attribution_window?: AttributionWindow | string;
  items: AutomationConditionItem[];
  conditions?: AutomationConditionItem[];
}

export interface AutomationActionItem {
  type: AutomationActionType | string;
  value?: number | string | null;
  min_value?: number | string | null;
  max_value?: number | string | null;
  match_type?: 'negative_exact' | 'negative_phrase' | string;
  level?: 'campaign' | 'ad_group' | string;
  reason?: string | null;
}

export interface AutomationScopeFilter {
  platform_ids?: number[];
  store_ids?: number[];
  ad_account_ids?: number[];
  campaign_ids?: number[];
  marketplaces?: string[];
  campaign_types?: string[];
  statuses?: string[];
  [key: string]: unknown;
}

export interface AutomationRulePreviewItem {
  entity_type: AutomationEntityType | string;
  entity_id: number;
  entity_name?: string | null;
  label?: string | null;
  ad_account_id?: number | null;
  ad_account_name?: string | null;
  campaign_id?: number | null;
  campaign_name?: string | null;
  action: AutomationActionType | string;
  field?: string | null;
  before_value?: string | number | boolean | null;
  after_value?: string | number | boolean | null;
  before?: Record<string, unknown> | string | number | null;
  after?: Record<string, unknown> | string | number | null;
  status?: 'previewed' | 'executed' | 'skipped' | 'failed' | 'pending_approval' | string;
  skipped?: boolean;
  cooldown_skipped?: boolean;
  reason?: string | null;
  error?: string | null;
  metrics?: Record<string, string | number | null>;
  matched_conditions?: Array<Record<string, unknown>>;
}

export interface AutomationRuleRunItem {
  id: number;
  tenant_id: number;
  rule_id: number;
  rule_name?: string | null;
  entity_type?: AutomationEntityType | string | null;
  rule?: {
    id: number;
    name: string;
    entity_type: AutomationEntityType | string;
    execution_mode: AutomationExecutionMode | string;
  } | null;
  triggered_by_user_id: number | null;
  triggered_by_name?: string | null;
  run_mode: AutomationExecutionMode | string;
  matched_count: number;
  executed_count: number;
  skipped_count: number;
  failed_count: number;
  preview_items: AutomationRulePreviewItem[] | null;
  status: AutomationRuleRunStatus | string;
  decided_by_user_id: number | null;
  decided_by_name?: string | null;
  decision_note: string | null;
  decided_at: string | null;
  error_message: string | null;
  started_at: string | null;
  finished_at: string | null;
  created_at: string | null;
  updated_at?: string | null;
}

export interface AutomationRuleItem {
  id: number;
  tenant_id: number;
  name: string;
  description: string | null;
  entity_type: AutomationEntityType | string;
  scope_filter: AutomationScopeFilter | null;
  conditions: AutomationConditionsConfig;
  actions: AutomationActionItem[];
  execution_mode: AutomationExecutionMode | string;
  schedule_cron: string;
  cooldown_hours: number;
  is_enabled: boolean;
  last_run_at: string | null;
  latest_run?: AutomationRuleRunItem | null;
  runs_count?: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface AutomationRulePayload {
  name: string;
  description?: string | null;
  entity_type: AutomationEntityType | string;
  scope_filter?: AutomationScopeFilter | null;
  conditions: AutomationConditionsConfig;
  actions: AutomationActionItem[];
  execution_mode: AutomationExecutionMode | string;
  schedule_cron?: string;
  cooldown_hours?: number;
  is_enabled?: boolean;
}

export interface AutomationRuleRunDecisionPayload {
  decision_note?: string | null;
}

export interface AutomationRuleQuery extends ListQueryParams {
  entity_type?: AutomationEntityType | string;
  execution_mode?: AutomationExecutionMode | string;
  is_enabled?: boolean;
}

export interface AutomationRuleRunQuery extends ListQueryParams {
  rule_id?: number;
  run_mode?: AutomationExecutionMode | string;
  status?: AutomationRuleRunStatus | string;
}

// ============================
// Dayparting (7x24 Matrix)
// ============================

export const DAYPARTING_TIMEZONES = ['America/Los_Angeles', 'America/New_York'] as const;

export type DaypartingTimezone = (typeof DAYPARTING_TIMEZONES)[number];

export const DAYPARTING_MODES = ['bid_multiplier', 'budget_pacing'] as const;

export type DaypartingMode = (typeof DAYPARTING_MODES)[number];

export const DAYPARTING_WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as const;

export type DaypartingWeekday = (typeof DAYPARTING_WEEKDAYS)[number];

export const DAYPARTING_MIN_MULTIPLIER = 0.1;
export const DAYPARTING_MAX_MULTIPLIER = 3.0;
export const DAYPARTING_HOURS: readonly number[] = Array.from({ length: 24 }, (_, hour) => hour);

export type DaypartingHourlyMatrix =
  | number[][]
  | Array<Array<number | string>>
  | Record<string, Array<number | string>>;

export interface DaypartingScheduleItem {
  id: number;
  tenant_id: number;
  ad_account_id: number;
  ad_account_name?: string | null;
  campaign_id: number;
  campaign_name?: string | null;
  campaign_type?: string | null;
  campaign_status?: string | null;
  name: string | null;
  timezone: DaypartingTimezone | string;
  mode: DaypartingMode | string;
  hourly_matrix: DaypartingHourlyMatrix;
  base_daily_budget: string | number | null;
  base_bid_snapshot: Record<string, unknown> | null;
  last_applied_multiplier: string | number | null;
  is_enabled: boolean;
  last_applied_hour: string | null;
  last_applied_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface DaypartingSchedulePayload {
  ad_account_id?: number;
  campaign_id: number;
  name?: string | null;
  timezone: DaypartingTimezone | string;
  mode: DaypartingMode | string;
  hourly_matrix: DaypartingHourlyMatrix;
  base_daily_budget?: string | number | null;
  is_enabled?: boolean;
}

export interface DaypartingApplyPayload {
  day_of_week?: number | string;
  hour?: number;
  simulated_at?: string;
  dry_run?: boolean;
}

export interface DaypartingApplyResult {
  schedule_id: number;
  campaign_id: number;
  mode: DaypartingMode | string;
  timezone: DaypartingTimezone | string;
  day_of_week?: number | string;
  hour?: number;
  applied_hour?: string;
  raw_multiplier?: string | number;
  applied_multiplier: string | number;
  clamped?: boolean;
  min_multiplier?: string | number;
  max_multiplier?: string | number;
  affected_count?: number;
  before_daily_budget?: string | number | null;
  after_daily_budget?: string | number | null;
  changes?: Array<Record<string, unknown>>;
  dry_run?: boolean;
  applied_at?: string | null;
  schedule?: DaypartingScheduleItem;
}

export interface DaypartingScheduleQuery extends ListQueryParams {
  ad_account_id?: number;
  campaign_id?: number;
  timezone?: DaypartingTimezone | string;
  mode?: DaypartingMode | string;
  is_enabled?: boolean;
}

// ============================
// Circuit Breaker & Alerts
// ============================

export const ALERT_METRIC_TYPES = [
  'burn_rate',
  'cpc_spike',
  'cvr_drop',
  'api_failure',
] as const;

export type AlertMetricType = (typeof ALERT_METRIC_TYPES)[number];

export const ALERT_SEVERITIES = ['info', 'warning', 'critical'] as const;

export type AlertSeverity = (typeof ALERT_SEVERITIES)[number];

export const ALERT_DELIVERY_MODES = ['mock', 'real'] as const;

export type AlertDeliveryMode = (typeof ALERT_DELIVERY_MODES)[number];

export const ALERT_DELIVERY_STATUSES = ['pending', 'sent', 'mock_sent', 'failed'] as const;

export type AlertDeliveryStatus = (typeof ALERT_DELIVERY_STATUSES)[number];

export interface AlertRuleItem {
  id: number;
  tenant_id: number;
  ad_account_id: number | null;
  ad_account_name?: string | null;
  name: string;
  metric_type: AlertMetricType | string;
  severity: AlertSeverity | string;
  threshold_value: string | number;
  comparison_window_hours: number;
  auto_circuit_break: boolean;
  channel: 'dingtalk' | string;
  delivery_mode: AlertDeliveryMode | string;
  masked_webhook_url?: string | null;
  webhook_url_masked?: string | null;
  has_webhook_url?: boolean;
  has_webhook_secret?: boolean;
  cooldown_minutes: number;
  is_enabled: boolean;
  last_triggered_at: string | null;
  extra_config: Record<string, unknown> | null;
  logs_count?: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface AlertRulePayload {
  ad_account_id?: number | null;
  name: string;
  metric_type: AlertMetricType | string;
  severity: AlertSeverity | string;
  threshold_value: string | number;
  comparison_window_hours?: number;
  auto_circuit_break?: boolean;
  channel?: string;
  delivery_mode?: AlertDeliveryMode | string;
  webhook_url?: string | null;
  webhook_secret?: string | null;
  clear_webhook?: boolean;
  cooldown_minutes?: number;
  is_enabled?: boolean;
  extra_config?: Record<string, unknown> | null;
}

export interface AlertLogItem {
  id: number;
  tenant_id: number;
  alert_rule_id: number | null;
  alert_rule_name?: string | null;
  ad_account_id: number | null;
  ad_account_name?: string | null;
  campaign_id: number | null;
  campaign_name?: string | null;
  metric_type: AlertMetricType | string;
  severity: AlertSeverity | string;
  title: string;
  message: string;
  metric_snapshot: Record<string, unknown> | null;
  circuit_breaker_applied: boolean;
  delivery_channel: string;
  delivery_mode: AlertDeliveryMode | string;
  webhook_target_masked: string | null;
  delivery_status: AlertDeliveryStatus | string;
  http_status: number | null;
  response_receipt: Record<string, unknown> | null;
  error_message: string | null;
  triggered_at: string;
  sent_at: string | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface TestDingTalkPayload {
  alert_rule_id?: number | null;
  delivery_mode?: AlertDeliveryMode | string;
  webhook_url?: string | null;
  webhook_secret?: string | null;
  title?: string | null;
  message?: string | null;
}

export interface TestDingTalkResult {
  success: boolean;
  delivery_mode: AlertDeliveryMode | string;
  delivery_status: AlertDeliveryStatus | string;
  webhook_target_masked?: string | null;
  http_status?: number | null;
  response_receipt?: Record<string, unknown> | null;
  error_message?: string | null;
  alert_log?: AlertLogItem | null;
  sent_at?: string | null;
}

export interface EvaluateAlertsPayload {
  alert_rule_id?: number;
  ad_account_id?: number;
  metric_type?: AlertMetricType | string;
  dry_run?: boolean;
  force?: boolean;
  simulated_metrics?: Record<string, number | string>;
}

export interface EvaluateAlertsResult {
  evaluated_rules: number;
  triggered_count: number;
  circuit_breaker_count?: number;
  skipped_cooldown_count?: number;
  logs: AlertLogItem[];
}

export interface AlertRuleQuery extends ListQueryParams {
  ad_account_id?: number;
  metric_type?: AlertMetricType | string;
  severity?: AlertSeverity | string;
  delivery_mode?: AlertDeliveryMode | string;
  is_enabled?: boolean;
}

export interface AlertLogQuery extends ListQueryParams {
  alert_rule_id?: number;
  ad_account_id?: number;
  campaign_id?: number;
  metric_type?: AlertMetricType | string;
  severity?: AlertSeverity | string;
  delivery_status?: AlertDeliveryStatus | string;
  delivery_mode?: AlertDeliveryMode | string;
  circuit_breaker_applied?: boolean;
  date_from?: string;
  date_to?: string;
}

// ============================
// SB / SV Ad Creatives
// ============================

export const CREATIVE_TYPES = ['sb_banner', 'sv_video', 'dss_display'] as const;

export type CreativeType = (typeof CREATIVE_TYPES)[number];

export const CREATIVE_REVIEW_STATUSES = [
  'draft',
  'pending_review',
  'approved',
  'rejected',
] as const;

export type CreativeReviewStatus = (typeof CREATIVE_REVIEW_STATUSES)[number];

export const CREATIVE_SPEC_DEFAULTS = {
  sb_banner: {
    minWidth: 1200,
    minHeight: 628,
    maxHeadlineLength: 45,
    maxBrandNameLength: 35,
    maxFileSizeKb: 5120,
    allowedFormats: ['jpg', 'jpeg', 'png'] as const,
  },
  sv_video: {
    minWidth: 1280,
    minHeight: 720,
    aspectRatio: '16:9',
    minDurationSec: 6,
    maxDurationSec: 45,
    maxFileSizeKb: 512000,
    allowedFormats: ['mp4', 'mov'] as const,
  },
} as const;

export interface CreativeSpecCheckItem {
  key: string;
  label?: string;
  passed: boolean;
  status?: 'pass' | 'warn' | 'fail' | string;
  expected?: string | null;
  actual?: string | number | null;
  message?: string | null;
  message_zh?: string | null;
  message_en?: string | null;
}

export interface CreativeMediaMeta {
  width?: number | null;
  height?: number | null;
  aspect_ratio?: string | null;
  duration_sec?: number | null;
  file_size_kb?: number | null;
  file_size_mb?: number | null;
  mime_type?: string | null;
  format?: string | null;
  spec_passed?: boolean;
  checks?: CreativeSpecCheckItem[];
  [key: string]: unknown;
}

export interface AdCreativeItem {
  id: number;
  tenant_id: number;
  ad_account_id: number;
  ad_account_name?: string | null;
  campaign_id: number | null;
  campaign_name?: string | null;
  campaign_type?: string | null;
  creative_type: CreativeType | string;
  name: string;
  headline: string | null;
  brand_name: string | null;
  logo_url: string | null;
  media_url: string | null;
  media_meta: CreativeMediaMeta | null;
  spec_checks?: CreativeSpecCheckItem[];
  spec_valid?: boolean;
  click_url: string | null;
  review_status: CreativeReviewStatus | string;
  rejection_reason: string | null;
  submitted_at: string | null;
  reviewed_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface AdCreativePayload {
  ad_account_id: number;
  campaign_id?: number | null;
  creative_type: CreativeType | string;
  name: string;
  headline?: string | null;
  brand_name?: string | null;
  logo_url?: string | null;
  media_url?: string | null;
  media_meta?: CreativeMediaMeta | null;
  click_url?: string | null;
}

export interface MockReviewCreativePayload {
  decision: 'approved' | 'rejected' | string;
  rejection_reason?: string | null;
}

export interface AdCreativeQuery extends ListQueryParams {
  ad_account_id?: number;
  campaign_id?: number;
  creative_type?: CreativeType | string;
  review_status?: CreativeReviewStatus | string;
}
