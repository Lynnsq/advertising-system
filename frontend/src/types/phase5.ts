import type { ListQueryParams, PaginatedResponse } from './phase1';
import type { AdEntityListQuery, AsyncTaskItem, MetricSummary, SyncState } from './phase2';

// ============================
// External Change Provenance
// ============================

export interface ExternalChangeSummary {
  fields?: string[];
  before?: Record<string, unknown>;
  after?: Record<string, unknown>;
  detected_at?: string | null;
  [key: string]: unknown;
}

// ============================
// Sensitive Operation Approvals
// ============================

export type ApprovalTriggerType = 'sensitive_op' | 'rule_action';

export type ApprovalStatus = 'pending' | 'approved' | 'rejected' | 'executed' | 'expired';

export interface ApprovalRequestItem {
  id: number;
  tenant_id: number;
  requester_id: number | null;
  requester_name?: string | null;
  requester_email?: string | null;
  approver_id: number | null;
  approver_name?: string | null;
  approver_email?: string | null;
  trigger_type: ApprovalTriggerType | string;
  action_type: string;
  target_summary: string;
  payload: Record<string, unknown>;
  risk_reason: string | null;
  status: ApprovalStatus | string;
  decision_note: string | null;
  decided_at: string | null;
  executed_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface ApprovalListQuery extends ListQueryParams {
  tab?: 'pending' | 'history';
  status?: ApprovalStatus | string;
  trigger_type?: ApprovalTriggerType | string;
  action_type?: string;
}

export interface ApprovalListSummary {
  pending: number;
  executed: number;
  rejected: number;
  total: number;
}

export interface ApprovalListResponse extends PaginatedResponse<ApprovalRequestItem> {
  summary: ApprovalListSummary;
}

export interface ApprovalDecisionPayload {
  decision_note?: string | null;
}

export interface ApprovalInterceptedResult {
  approval_required: true;
  execution_status: 'pending_approval';
  approval_request: ApprovalRequestItem;
  entity?: Record<string, unknown> | null;
}

export function isApprovalInterceptedResponse(
  value: unknown,
): value is ApprovalInterceptedResult {
  if (typeof value !== 'object' || value === null) {
    return false;
  }
  const record = value as Record<string, unknown>;
  return (
    record.approval_required === true &&
    record.execution_status === 'pending_approval' &&
    typeof record.approval_request === 'object' &&
    record.approval_request !== null
  );
}

// ============================
// Bilateral Reconciliation
// ============================

export type ReconciliationSyncMode = 'incremental' | 'full';

export interface ReconciliationConflictItem {
  entity_type: string;
  entity_id: number;
  external_id?: string | null;
  entity_name?: string | null;
  field: string;
  local_value: unknown;
  external_value: unknown;
  local_updated_at?: string | null;
  external_updated_at?: string | null;
  resolution?: string;
}

export interface ReconciliationLogItem {
  id: number;
  tenant_id: number;
  ad_account_id: number;
  ad_account_name?: string | null;
  ad_account_external_id?: string | null;
  sync_mode: ReconciliationSyncMode | string;
  external_changes_count: number;
  overwritten_count: number;
  conflicts: ReconciliationConflictItem[];
  status: 'running' | 'completed' | 'failed' | string;
  error_message: string | null;
  started_at: string | null;
  finished_at: string | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface ReconciliationLogQuery extends ListQueryParams {
  ad_account_id?: number;
  sync_mode?: ReconciliationSyncMode | string;
  status?: string;
}

export interface ReconciliationRunPayload {
  sync_mode: ReconciliationSyncMode;
  ad_account_id?: number;
  async?: boolean;
  simulated_changes?: Array<Record<string, unknown>>;
}

export interface ReconciliationRunResult {
  mode: 'sync' | 'async';
  task_id?: number;
  task?: AsyncTaskItem;
  logs?: ReconciliationLogItem[];
  summary?: {
    accounts_count: number;
    external_changes_count: number;
    overwritten_count: number;
  };
}

// ============================
// DSS Display Line Items
// ============================

export const DSS_PLACEMENT_SLOTS = [
  'homepage_hero',
  'category_banner',
  'search_top_banner',
  'item_page_display',
  'browse_sidebar',
  'app_interstitial',
] as const;

export type DssPlacementSlot = (typeof DSS_PLACEMENT_SLOTS)[number];

export const DSS_AUDIENCE_SEGMENTS = [
  'in_market_home_bedding',
  'cart_abandoners_30d',
  'repeat_home_buyers',
  'diy_pro_contractors',
  'power_tool_browsers',
  'lapsed_tool_buyers_90d',
  'oral_care_subscribers',
  'personal_care_lookalike',
] as const;

export type DssAudienceSegment = (typeof DSS_AUDIENCE_SEGMENTS)[number];

export interface DssLineItem {
  id: number;
  tenant_id: number;
  ad_account_id: number;
  ad_account_name?: string | null;
  marketplace?: string | null;
  currency?: string | null;
  campaign_id: number;
  campaign_name?: string | null;
  creative_id: number | null;
  creative_name?: string | null;
  creative_review_status?: string | null;
  external_id: string;
  name: string;
  billing_model: 'cpm' | string;
  cpm_bid: string | number;
  budget: string | number;
  audience_segments: string[];
  placement_slots: string[];
  status: string;
  sync_state: SyncState;
  sync_error: string | null;
  last_synced_at: string | null;
  external_updated_at: string | null;
  externally_modified?: boolean;
  external_change_summary?: ExternalChangeSummary | null;
  extra_attributes?: Record<string, unknown> | null;
  metrics?: MetricSummary | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface DssLineItemListQuery extends AdEntityListQuery {
  creative_id?: number;
  audience_segment?: string;
  placement_slot?: string;
  externally_modified?: boolean;
}

export interface DssLineItemCreatePayload {
  ad_account_id?: number;
  campaign_id: number;
  creative_id?: number | null;
  name: string;
  billing_model?: 'cpm';
  cpm_bid: string | number;
  budget: string | number;
  audience_segments?: string[];
  placement_slots?: string[];
  status?: string;
  extra_attributes?: Record<string, unknown> | null;
}

export interface DssLineItemUpdatePayload extends Partial<DssLineItemCreatePayload> {}

// ============================
// Fine-Grained Data Scope Options
// ============================

export interface DataScopeCampaignOption {
  id: number;
  external_id: string;
  name: string;
  campaign_type: string;
  ad_account_id: number;
  status: string;
}

export interface DataScopeSkuOption {
  sku: string;
  title: string;
  brand?: string | null;
  store_id?: number;
}
