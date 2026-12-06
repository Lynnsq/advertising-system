import axios, { type AxiosError, type AxiosInstance, type InternalAxiosRequestConfig } from 'axios';
import { useAppStore } from '@/stores/app';

export interface ApiResponseMeta {
  trace_id: string;
  timestamp: string;
}

export interface ApiResponseEnvelope<T> {
  code: number;
  message: string;
  data: T;
  meta: ApiResponseMeta;
}

export class ApiClientError extends Error {
  public readonly status?: number;
  public readonly code?: number;
  public readonly traceId?: string;

  constructor(
    message: string,
    options?: {
      status?: number;
      code?: number;
      traceId?: string;
    },
  ) {
    super(message);
    this.name = 'ApiClientError';
    this.status = options?.status;
    this.code = options?.code;
    this.traceId = options?.traceId;
  }
}

export function isApiResponseEnvelope<T>(payload: unknown): payload is ApiResponseEnvelope<T> {
  if (typeof payload !== 'object' || payload === null) {
    return false;
  }
  const candidate = payload as Record<string, unknown>;
  const meta = candidate.meta as Record<string, unknown> | undefined;
  return (
    typeof candidate.code === 'number' &&
    typeof candidate.message === 'string' &&
    'data' in candidate &&
    typeof meta === 'object' &&
    meta !== null &&
    typeof meta.trace_id === 'string' &&
    typeof meta.timestamp === 'string'
  );
}

export const http: AxiosInstance = axios.create({
  baseURL: '/api/v1',
  timeout: 15000,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
});

http.interceptors.request.use((config: InternalAxiosRequestConfig) => {
  const appStore = useAppStore();
  config.headers.set('Accept-Language', appStore.locale);
  return config;
});

export function extractApiError(error: unknown): ApiClientError {
  if (error instanceof ApiClientError) {
    return error;
  }

  if (axios.isAxiosError(error)) {
    const axiosErr = error as AxiosError<unknown>;
    const status = axiosErr.response?.status;
    const body = axiosErr.response?.data;

    if (isApiResponseEnvelope<unknown>(body)) {
      return new ApiClientError(body.message || axiosErr.message, {
        status,
        code: body.code,
        traceId: body.meta.trace_id,
      });
    }

    const fallbackMessage =
      typeof body === 'object' &&
      body !== null &&
      'message' in body &&
      typeof (body as Record<string, unknown>).message === 'string'
        ? ((body as Record<string, unknown>).message as string)
        : axiosErr.message || 'Network request failed';

    return new ApiClientError(fallbackMessage, { status });
  }

  if (error instanceof Error) {
    return new ApiClientError(error.message);
  }

  return new ApiClientError('Unknown request error');
}

export default http;
