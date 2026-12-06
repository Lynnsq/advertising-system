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
  AlertLogItem,
  AlertLogQuery,
  AlertRuleItem,
  AlertRulePayload,
  AlertRuleQuery,
  AutomationRuleItem,
  AutomationRulePayload,
  AutomationRuleQuery,
  AutomationRuleRunDecisionPayload,
  AutomationRuleRunItem,
  AutomationRuleRunQuery,
  DaypartingApplyPayload,
  DaypartingApplyResult,
  DaypartingScheduleItem,
  DaypartingSchedulePayload,
  DaypartingScheduleQuery,
  EvaluateAlertsPayload,
  EvaluateAlertsResult,
  TestDingTalkPayload,
  TestDingTalkResult,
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

// ============================
// Automation Rules
// ============================

export async function fetchAutomationRules(
  params?: AutomationRuleQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AutomationRuleItem>> {
  const data = await requestGet<unknown>(
    '/automation/rules',
    cleanQueryParams(params),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AutomationRuleItem>(data);
}

export async function fetchAutomationRule(
  id: number,
  options?: ApiRequestOptions,
): Promise<AutomationRuleItem> {
  return requestGet<AutomationRuleItem>(
    `/automation/rules/${id}`,
    undefined,
    buildRequestConfig(options),
  );
}

export async function createAutomationRule(
  payload: AutomationRulePayload,
  options?: ApiRequestOptions,
): Promise<AutomationRuleItem> {
  return requestPost<AutomationRuleItem>(
    '/automation/rules',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateAutomationRule(
  id: number,
  payload: Partial<AutomationRulePayload>,
  options?: ApiRequestOptions,
): Promise<AutomationRuleItem> {
  return requestPut<AutomationRuleItem>(
    `/automation/rules/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteAutomationRule(
  id: number,
  options?: ApiRequestOptions,
): Promise<void> {
  await requestDelete(`/automation/rules/${id}`, buildRequestConfig(options, undefined, true));
}

export async function dryRunAutomationRule(
  id: number,
  payload?: Record<string, unknown>,
  options?: ApiRequestOptions,
): Promise<AutomationRuleRunItem> {
  return requestPost<AutomationRuleRunItem>(
    `/automation/rules/${id}/dry-run`,
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function executeAutomationRule(
  id: number,
  payload?: { force?: boolean; [key: string]: unknown },
  options?: ApiRequestOptions,
): Promise<AutomationRuleRunItem> {
  return requestPost<AutomationRuleRunItem>(
    `/automation/rules/${id}/execute`,
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}

// ============================
// Automation Rule Runs
// ============================

export async function fetchAutomationRuleRuns(
  params?: AutomationRuleRunQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AutomationRuleRunItem>> {
  const data = await requestGet<unknown>(
    '/automation/rule-runs',
    cleanQueryParams(params),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AutomationRuleRunItem>(data);
}

export async function fetchAutomationRuleRun(
  id: number,
  options?: ApiRequestOptions,
): Promise<AutomationRuleRunItem> {
  return requestGet<AutomationRuleRunItem>(
    `/automation/rule-runs/${id}`,
    undefined,
    buildRequestConfig(options),
  );
}

export async function approveAutomationRuleRun(
  id: number,
  payload?: AutomationRuleRunDecisionPayload,
  options?: ApiRequestOptions,
): Promise<AutomationRuleRunItem> {
  return requestPost<AutomationRuleRunItem>(
    `/automation/rule-runs/${id}/approve`,
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function rejectAutomationRuleRun(
  id: number,
  payload?: AutomationRuleRunDecisionPayload,
  options?: ApiRequestOptions,
): Promise<AutomationRuleRunItem> {
  return requestPost<AutomationRuleRunItem>(
    `/automation/rule-runs/${id}/reject`,
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}

// ============================
// Dayparting Schedules
// ============================

export async function fetchDaypartingSchedules(
  params?: DaypartingScheduleQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<DaypartingScheduleItem>> {
  const data = await requestGet<unknown>(
    '/automation/dayparting',
    cleanQueryParams(params),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<DaypartingScheduleItem>(data);
}

export async function fetchDaypartingSchedule(
  id: number,
  options?: ApiRequestOptions,
): Promise<DaypartingScheduleItem> {
  return requestGet<DaypartingScheduleItem>(
    `/automation/dayparting/${id}`,
    undefined,
    buildRequestConfig(options),
  );
}

export async function createDaypartingSchedule(
  payload: DaypartingSchedulePayload,
  options?: ApiRequestOptions,
): Promise<DaypartingScheduleItem> {
  return requestPost<DaypartingScheduleItem>(
    '/automation/dayparting',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateDaypartingSchedule(
  id: number,
  payload: Partial<DaypartingSchedulePayload>,
  options?: ApiRequestOptions,
): Promise<DaypartingScheduleItem> {
  return requestPut<DaypartingScheduleItem>(
    `/automation/dayparting/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteDaypartingSchedule(
  id: number,
  options?: ApiRequestOptions,
): Promise<void> {
  await requestDelete(`/automation/dayparting/${id}`, buildRequestConfig(options, undefined, true));
}

export async function applyDaypartingSchedule(
  id: number,
  payload?: DaypartingApplyPayload,
  options?: ApiRequestOptions,
): Promise<DaypartingApplyResult> {
  return requestPost<DaypartingApplyResult>(
    `/automation/dayparting/${id}/apply`,
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}

// ============================
// Alert Rules & Logs
// ============================

export async function fetchAlertRules(
  params?: AlertRuleQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AlertRuleItem>> {
  const data = await requestGet<unknown>(
    '/alerts/rules',
    cleanQueryParams(params),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AlertRuleItem>(data);
}

export async function fetchAlertRule(
  id: number,
  options?: ApiRequestOptions,
): Promise<AlertRuleItem> {
  return requestGet<AlertRuleItem>(`/alerts/rules/${id}`, undefined, buildRequestConfig(options));
}

export async function createAlertRule(
  payload: AlertRulePayload,
  options?: ApiRequestOptions,
): Promise<AlertRuleItem> {
  return requestPost<AlertRuleItem>(
    '/alerts/rules',
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function updateAlertRule(
  id: number,
  payload: Partial<AlertRulePayload>,
  options?: ApiRequestOptions,
): Promise<AlertRuleItem> {
  return requestPut<AlertRuleItem>(
    `/alerts/rules/${id}`,
    payload,
    buildRequestConfig(options, undefined, true),
  );
}

export async function deleteAlertRule(id: number, options?: ApiRequestOptions): Promise<void> {
  await requestDelete(`/alerts/rules/${id}`, buildRequestConfig(options, undefined, true));
}

export async function testDingTalkWebhook(
  payload?: TestDingTalkPayload,
  options?: ApiRequestOptions,
): Promise<TestDingTalkResult> {
  return requestPost<TestDingTalkResult>(
    '/alerts/test-dingtalk',
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function evaluateAlertRules(
  payload?: EvaluateAlertsPayload,
  options?: ApiRequestOptions,
): Promise<EvaluateAlertsResult> {
  return requestPost<EvaluateAlertsResult>(
    '/alerts/evaluate',
    payload ?? {},
    buildRequestConfig(options, undefined, true),
  );
}

export async function fetchAlertLogs(
  params?: AlertLogQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AlertLogItem>> {
  const data = await requestGet<unknown>(
    '/alerts/logs',
    cleanQueryParams(params),
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AlertLogItem>(data);
}

export async function fetchAlertLog(
  id: number,
  options?: ApiRequestOptions,
): Promise<AlertLogItem> {
  return requestGet<AlertLogItem>(`/alerts/logs/${id}`, undefined, buildRequestConfig(options));
}
