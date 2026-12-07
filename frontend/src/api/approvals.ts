import {
  buildRequestConfig,
  normalizePaginatedResponse,
  requestGet,
  requestPost,
} from './http';
import type { PaginatedResponse } from '@/types/phase1';
import type { ApiRequestOptions } from '@/types/phase2';
import type {
  ApprovalDecisionPayload,
  ApprovalListQuery,
  ApprovalListResponse,
  ApprovalListSummary,
  ApprovalRequestItem,
  ReconciliationLogItem,
  ReconciliationLogQuery,
  ReconciliationRunPayload,
  ReconciliationRunResult,
} from '@/types/phase5';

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

// ============================
// Sensitive Operation Approvals
// ============================

export async function fetchApprovals(
  params?: ApprovalListQuery,
  options?: ApiRequestOptions,
): Promise<ApprovalListResponse> {
  const data = await requestGet<unknown>(
    '/approvals',
    cleanQueryParams(params),
    buildRequestConfig(options),
  );
  const normalized = normalizePaginatedResponse<ApprovalRequestItem>(data);

  const rawRecord =
    typeof data === 'object' && data !== null ? (data as Record<string, unknown>) : {};
  const rawSummary =
    typeof rawRecord.summary === 'object' && rawRecord.summary !== null
      ? (rawRecord.summary as Partial<ApprovalListSummary>)
      : {};

  const summary: ApprovalListSummary = {
    pending: typeof rawSummary.pending === 'number' ? rawSummary.pending : 0,
    executed: typeof rawSummary.executed === 'number' ? rawSummary.executed : 0,
    rejected: typeof rawSummary.rejected === 'number' ? rawSummary.rejected : 0,
    total:
      typeof rawSummary.total === 'number'
        ? rawSummary.total
        : normalized.pagination.total,
  };

  return {
    ...normalized,
    summary,
  };
}

export async function fetchApprovalDetail(
  id: number,
  options?: ApiRequestOptions,
): Promise<ApprovalRequestItem> {
  return requestGet<ApprovalRequestItem>(
    `/approvals/${id}`,
    undefined,
    buildRequestConfig(options),
  );
}

export async function approveRequest(
  id: number,
  payload?: ApprovalDecisionPayload,
  options?: ApiRequestOptions,
): Promise<ApprovalRequestItem> {
  return requestPost<ApprovalRequestItem>(
    `/approvals/${id}/approve`,
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function rejectRequest(
  id: number,
  payload?: ApprovalDecisionPayload,
  options?: ApiRequestOptions,
): Promise<ApprovalRequestItem> {
  return requestPost<ApprovalRequestItem>(
    `/approvals/${id}/reject`,
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}

// ============================
// Bilateral Reconciliation
// ============================

export async function runReconciliation(
  payload: ReconciliationRunPayload,
  options?: ApiRequestOptions,
): Promise<ReconciliationRunResult> {
  return requestPost<ReconciliationRunResult>(
    '/reconciliation/run',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function fetchReconciliationLogs(
  params?: ReconciliationLogQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<ReconciliationLogItem>> {
  const data = await requestGet<unknown>(
    '/reconciliation/logs',
    cleanQueryParams(params),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<ReconciliationLogItem>(data);
}

export async function fetchReconciliationLogDetail(
  id: number,
  options?: ApiRequestOptions,
): Promise<ReconciliationLogItem> {
  return requestGet<ReconciliationLogItem>(
    `/reconciliation/logs/${id}`,
    undefined,
    buildRequestConfig(options),
  );
}
