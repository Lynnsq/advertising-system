import {
  buildRequestConfig,
  normalizePaginatedResponse,
  requestBlob,
  requestGet,
  requestPost,
} from './http';
import type { PaginatedResponse } from '@/types/phase1';
import type {
  ApiRequestOptions,
  AsyncTaskItem,
  ExportRequestPayload,
  TaskListQuery,
} from '@/types/phase2';

export async function createExportTask(
  payload: ExportRequestPayload,
  options?: ApiRequestOptions,
): Promise<AsyncTaskItem> {
  const mergedOptions: ApiRequestOptions = {
    ...(options ?? {}),
    displayCurrency: options?.displayCurrency ?? payload.display_currency,
  };
  return requestPost<AsyncTaskItem>(
    '/exports',
    payload,
    buildRequestConfig(mergedOptions, undefined, true),
  );
}

export async function fetchTasks(
  params?: TaskListQuery,
  options?: ApiRequestOptions,
): Promise<PaginatedResponse<AsyncTaskItem>> {
  const data = await requestGet<unknown>(
    '/tasks',
    params as Record<string, unknown> | undefined,
    buildRequestConfig(options),
  );
  return normalizePaginatedResponse<AsyncTaskItem>(data);
}

export async function fetchTaskDetail(
  id: number,
  options?: ApiRequestOptions,
): Promise<AsyncTaskItem> {
  return requestGet<AsyncTaskItem>(`/tasks/${id}`, undefined, buildRequestConfig(options));
}

export async function downloadTaskFile(
  id: number,
  options?: ApiRequestOptions,
): Promise<{ blob: Blob; filename: string | null }> {
  return requestBlob(`/tasks/${id}/download`, undefined, buildRequestConfig(options));
}

export function triggerBlobDownload(blob: Blob, filename: string): void {
  if (typeof window === 'undefined' || typeof document === 'undefined') {
    return;
  }
  const objectUrl = window.URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = objectUrl;
  anchor.download = filename || 'export.bin';
  anchor.style.display = 'none';
  document.body.appendChild(anchor);
  anchor.click();
  document.body.removeChild(anchor);
  window.setTimeout(() => {
    window.URL.revokeObjectURL(objectUrl);
  }, 1000);
}
