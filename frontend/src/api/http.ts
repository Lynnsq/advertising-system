import axios, {
  type AxiosError,
  type AxiosInstance,
  type AxiosRequestConfig,
  type AxiosResponse,
  type InternalAxiosRequestConfig,
} from 'axios';
import { useAppStore } from '@/stores/app';
import type { PaginatedResponse, PaginationMeta } from '@/types/phase1';

export const AUTH_STORAGE_KEYS = {
  token: 'adops.token',
  tenantId: 'adops.tenant_id',
} as const;

export interface ApiResponseMeta {
  trace_id: string;
  timestamp: string;
  [key: string]: unknown;
}

export interface ApiResponseEnvelope<T> {
  code: number;
  message: string;
  data: T;
  meta: ApiResponseMeta;
}

export type ValidationErrorsMap = Record<string, string[]>;

export interface AuthHttpContext {
  token: string | null;
  selectedTenantId: number | null;
  isPlatformAdmin: boolean;
  hasUser: boolean;
}

export interface Phase2RequestConfig extends AxiosRequestConfig {
  displayCurrency?: string;
  idempotencyKey?: string;
  mockFault?: string;
}

export interface RequestOptionsInput {
  idempotencyKey?: string;
  mockFault?: string;
  displayCurrency?: string;
  signal?: AbortSignal;
}

type AuthContextProvider = () => AuthHttpContext;
type DisplayCurrencyProvider = () => string | null | undefined;
type UnauthorizedHandler = () => void | Promise<void>;

let authContextProvider: AuthContextProvider | null = null;
let displayCurrencyProvider: DisplayCurrencyProvider | null = null;
let unauthorizedHandler: UnauthorizedHandler | null = null;
let handlingUnauthorized = false;

export function setAuthContextProvider(provider: AuthContextProvider | null): void {
  authContextProvider = provider;
}

export function setDisplayCurrencyProvider(provider: DisplayCurrencyProvider | null): void {
  displayCurrencyProvider = provider;
}

export function setUnauthorizedHandler(handler: UnauthorizedHandler | null): void {
  unauthorizedHandler = handler;
}

export function newIdempotencyKey(): string {
  const cryptoObj = typeof globalThis !== 'undefined' ? globalThis.crypto : undefined;
  if (cryptoObj && typeof cryptoObj.randomUUID === 'function') {
    return cryptoObj.randomUUID();
  }
  if (cryptoObj && typeof cryptoObj.getRandomValues === 'function') {
    const bytes = new Uint8Array(16);
    cryptoObj.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
  }
  const template = 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx';
  return template.replace(/[xy]/g, (ch) => {
    const rand = Math.floor(Math.random() * 16);
    const val = ch === 'x' ? rand : (rand & 0x3) | 0x8;
    return val.toString(16);
  });
}

export function buildRequestConfig(
  options?: RequestOptionsInput,
  extra?: AxiosRequestConfig,
  ensureIdempotencyKey = false,
): Phase2RequestConfig {
  const extraHeaders =
    extra?.headers && typeof extra.headers === 'object' && !Array.isArray(extra.headers)
      ? { ...(extra.headers as Record<string, string>) }
      : {};

  const idempotencyKey =
    options?.idempotencyKey?.trim() || (ensureIdempotencyKey ? newIdempotencyKey() : undefined);
  if (idempotencyKey) {
    extraHeaders['X-Idempotency-Key'] = idempotencyKey;
  }
  if (options?.mockFault && options.mockFault.trim() !== '') {
    extraHeaders['X-Mock-Fault'] = options.mockFault.trim();
  }
  if (options?.displayCurrency && options.displayCurrency.trim() !== '') {
    extraHeaders['X-Display-Currency'] = options.displayCurrency.trim();
  }

  return {
    ...extra,
    signal: options?.signal ?? extra?.signal,
    headers: extraHeaders,
    displayCurrency: options?.displayCurrency,
    idempotencyKey,
    mockFault: options?.mockFault,
  };
}

export function readStoredToken(): string | null {
  try {
    const raw = window.localStorage.getItem(AUTH_STORAGE_KEYS.token);
    return raw && raw.trim() !== '' ? raw : null;
  } catch {
    return null;
  }
}

export function writeStoredToken(token: string | null): void {
  try {
    if (token && token.trim() !== '') {
      window.localStorage.setItem(AUTH_STORAGE_KEYS.token, token);
    } else {
      window.localStorage.removeItem(AUTH_STORAGE_KEYS.token);
    }
  } catch {
    // Ignore storage failures in restricted environments
  }
}

export function readStoredTenantId(): number | null {
  try {
    const raw = window.localStorage.getItem(AUTH_STORAGE_KEYS.tenantId);
    if (!raw) {
      return null;
    }
    const parsed = Number(raw);
    return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
  } catch {
    return null;
  }
}

export function writeStoredTenantId(tenantId: number | null): void {
  try {
    if (tenantId !== null && Number.isInteger(tenantId) && tenantId > 0) {
      window.localStorage.setItem(AUTH_STORAGE_KEYS.tenantId, String(tenantId));
    } else {
      window.localStorage.removeItem(AUTH_STORAGE_KEYS.tenantId);
    }
  } catch {
    // Ignore storage failures in restricted environments
  }
}

export class ApiClientError extends Error {
  public readonly status?: number;
  public readonly code?: number;
  public readonly traceId?: string;
  public readonly errors?: ValidationErrorsMap;

  constructor(
    message: string,
    options?: {
      status?: number;
      code?: number;
      traceId?: string;
      errors?: ValidationErrorsMap;
    },
  ) {
    super(message);
    this.name = 'ApiClientError';
    this.status = options?.status;
    this.code = options?.code;
    this.traceId = options?.traceId;
    this.errors = options?.errors;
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

function normalizeValidationErrors(raw: unknown): ValidationErrorsMap | undefined {
  if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) {
    return undefined;
  }
  const result: ValidationErrorsMap = {};
  for (const [field, messages] of Object.entries(raw as Record<string, unknown>)) {
    if (Array.isArray(messages)) {
      const strs = messages.filter((item): item is string => typeof item === 'string');
      if (strs.length > 0) {
        result[field] = strs;
      }
    } else if (typeof messages === 'string') {
      result[field] = [messages];
    }
  }
  return Object.keys(result).length > 0 ? result : undefined;
}

function extractValidationErrorsFromBody(body: unknown): ValidationErrorsMap | undefined {
  if (typeof body !== 'object' || body === null) {
    return undefined;
  }
  const record = body as Record<string, unknown>;
  if (typeof record.data === 'object' && record.data !== null) {
    const dataObj = record.data as Record<string, unknown>;
    const nested = normalizeValidationErrors(dataObj.errors);
    if (nested) {
      return nested;
    }
  }
  return normalizeValidationErrors(record.errors);
}

function isLoginOrPublicAuthUrl(url: string | undefined): boolean {
  if (!url) {
    return false;
  }
  return url.includes('/auth/login');
}

function triggerUnauthorized(): void {
  if (handlingUnauthorized) {
    return;
  }
  handlingUnauthorized = true;
  Promise.resolve()
    .then(() => {
      if (unauthorizedHandler) {
        return unauthorizedHandler();
      }
      writeStoredToken(null);
      writeStoredTenantId(null);
      if (typeof window !== 'undefined' && window.location.pathname !== '/login') {
        const redirect = encodeURIComponent(window.location.pathname + window.location.search);
        window.location.assign(`/login?redirect=${redirect}`);
      }
      return undefined;
    })
    .finally(() => {
      setTimeout(() => {
        handlingUnauthorized = false;
      }, 200);
    });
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

  const authCtx = authContextProvider ? authContextProvider() : null;
  const token = authCtx ? authCtx.token : readStoredToken();
  if (token) {
    config.headers.set('Authorization', `Bearer ${token}`);
  } else {
    config.headers.delete('Authorization');
  }

  const selectedTenantId = authCtx ? authCtx.selectedTenantId : readStoredTenantId();
  const canSendTenantHeader =
    selectedTenantId !== null &&
    selectedTenantId > 0 &&
    (!authCtx || !authCtx.hasUser || authCtx.isPlatformAdmin);

  if (canSendTenantHeader) {
    config.headers.set('X-Tenant-Id', String(selectedTenantId));
  } else {
    config.headers.delete('X-Tenant-Id');
  }

  const p2Config = config as InternalAxiosRequestConfig & Phase2RequestConfig;
  const currencyHeader = p2Config.displayCurrency?.trim();
  if (currencyHeader) {
    config.headers.set('X-Display-Currency', currencyHeader);
  } else if (!config.headers.has('X-Display-Currency')) {
    const providedCurrency = displayCurrencyProvider?.()?.trim();
    if (providedCurrency) {
      config.headers.set('X-Display-Currency', providedCurrency);
    }
  }

  const idemHeader = p2Config.idempotencyKey?.trim();
  if (idemHeader && !config.headers.has('X-Idempotency-Key')) {
    config.headers.set('X-Idempotency-Key', idemHeader);
  }

  const mockFaultHeader = p2Config.mockFault?.trim();
  if (mockFaultHeader && !config.headers.has('X-Mock-Fault')) {
    config.headers.set('X-Mock-Fault', mockFaultHeader);
  }

  return config;
});

http.interceptors.response.use(
  (response: AxiosResponse<unknown>) => {
    const body = response.data;
    if (
      isApiResponseEnvelope<unknown>(body) &&
      body.code === 40101 &&
      !isLoginOrPublicAuthUrl(response.config?.url)
    ) {
      triggerUnauthorized();
      return Promise.reject(
        new ApiClientError(body.message || 'Unauthenticated', {
          status: response.status,
          code: body.code,
          traceId: body.meta.trace_id,
        }),
      );
    }
    return response;
  },
  (error: unknown) => {
    if (axios.isAxiosError(error)) {
      const axiosErr = error as AxiosError<unknown>;
      const status = axiosErr.response?.status;
      const body = axiosErr.response?.data;
      const code = isApiResponseEnvelope<unknown>(body) ? body.code : undefined;

      if (
        (status === 401 || code === 40101) &&
        !isLoginOrPublicAuthUrl(axiosErr.config?.url)
      ) {
        triggerUnauthorized();
      }
    }
    return Promise.reject(error);
  },
);

export function extractApiError(error: unknown): ApiClientError {
  if (error instanceof ApiClientError) {
    return error;
  }

  if (axios.isAxiosError(error)) {
    const axiosErr = error as AxiosError<unknown>;
    const status = axiosErr.response?.status;
    const body = axiosErr.response?.data;
    const errors = extractValidationErrorsFromBody(body);

    if (isApiResponseEnvelope<unknown>(body)) {
      return new ApiClientError(body.message || axiosErr.message, {
        status,
        code: body.code,
        traceId: body.meta.trace_id,
        errors,
      });
    }

    const fallbackMessage =
      typeof body === 'object' &&
      body !== null &&
      'message' in body &&
      typeof (body as Record<string, unknown>).message === 'string'
        ? ((body as Record<string, unknown>).message as string)
        : axiosErr.message || 'Network request failed';

    return new ApiClientError(fallbackMessage, { status, errors });
  }

  if (error instanceof Error) {
    return new ApiClientError(error.message);
  }

  return new ApiClientError('Unknown request error');
}

export function unwrapEnvelope<T>(response: AxiosResponse<ApiResponseEnvelope<T> | T>): T {
  const body = response.data;
  if (isApiResponseEnvelope<T>(body)) {
    if (body.code !== 0) {
      throw new ApiClientError(body.message || 'Request failed', {
        status: response.status,
        code: body.code,
        traceId: body.meta.trace_id,
        errors: extractValidationErrorsFromBody(body),
      });
    }
    return body.data;
  }
  return body as T;
}

export function normalizeArrayResponse<T>(payload: unknown): T[] {
  if (Array.isArray(payload)) {
    return payload as T[];
  }
  if (typeof payload === 'object' && payload !== null) {
    const record = payload as Record<string, unknown>;
    if (Array.isArray(record.items)) {
      return record.items as T[];
    }
    if (Array.isArray(record.data)) {
      return record.data as T[];
    }
  }
  return [];
}

export function normalizePaginatedResponse<T>(payload: unknown): PaginatedResponse<T> {
  if (Array.isArray(payload)) {
    const items = payload as T[];
    return {
      items,
      pagination: {
        current_page: 1,
        per_page: items.length || 20,
        total: items.length,
        last_page: 1,
      },
    };
  }

  if (typeof payload === 'object' && payload !== null) {
    const record = payload as Record<string, unknown>;
    if (Array.isArray(record.items)) {
      const rawPag = (record.pagination ?? {}) as Partial<PaginationMeta>;
      const total = typeof rawPag.total === 'number' ? rawPag.total : record.items.length;
      const perPage = typeof rawPag.per_page === 'number' && rawPag.per_page > 0 ? rawPag.per_page : 20;
      const currentPage = typeof rawPag.current_page === 'number' ? rawPag.current_page : 1;
      const lastPage =
        typeof rawPag.last_page === 'number'
          ? rawPag.last_page
          : Math.max(1, Math.ceil(total / perPage));

      return {
        items: record.items as T[],
        pagination: {
          current_page: currentPage,
          per_page: perPage,
          total,
          last_page: lastPage,
        },
      };
    }

    if (Array.isArray(record.data)) {
      const rawMeta = (record.meta ?? {}) as Partial<PaginationMeta>;
      const total = typeof rawMeta.total === 'number' ? rawMeta.total : record.data.length;
      const perPage = typeof rawMeta.per_page === 'number' && rawMeta.per_page > 0 ? rawMeta.per_page : 20;
      return {
        items: record.data as T[],
        pagination: {
          current_page: typeof rawMeta.current_page === 'number' ? rawMeta.current_page : 1,
          per_page: perPage,
          total,
          last_page:
            typeof rawMeta.last_page === 'number'
              ? rawMeta.last_page
              : Math.max(1, Math.ceil(total / perPage)),
        },
      };
    }
  }

  return {
    items: [],
    pagination: {
      current_page: 1,
      per_page: 20,
      total: 0,
      last_page: 1,
    },
  };
}

export async function requestGet<T>(
  url: string,
  params?: Record<string, unknown>,
  config?: AxiosRequestConfig,
): Promise<T> {
  try {
    const response = await http.get<ApiResponseEnvelope<T> | T>(url, {
      ...config,
      params,
    });
    return unwrapEnvelope(response);
  } catch (err: unknown) {
    throw extractApiError(err);
  }
}

export async function requestPost<T>(
  url: string,
  data?: unknown,
  config?: AxiosRequestConfig,
): Promise<T> {
  try {
    const response = await http.post<ApiResponseEnvelope<T> | T>(url, data, config);
    return unwrapEnvelope(response);
  } catch (err: unknown) {
    throw extractApiError(err);
  }
}

export async function requestPut<T>(
  url: string,
  data?: unknown,
  config?: AxiosRequestConfig,
): Promise<T> {
  try {
    const response = await http.put<ApiResponseEnvelope<T> | T>(url, data, config);
    return unwrapEnvelope(response);
  } catch (err: unknown) {
    throw extractApiError(err);
  }
}

export async function requestPatch<T>(
  url: string,
  data?: unknown,
  config?: AxiosRequestConfig,
): Promise<T> {
  try {
    const response = await http.patch<ApiResponseEnvelope<T> | T>(url, data, config);
    return unwrapEnvelope(response);
  } catch (err: unknown) {
    throw extractApiError(err);
  }
}

export async function requestDelete<T = void>(
  url: string,
  config?: AxiosRequestConfig,
): Promise<T> {
  try {
    const response = await http.delete<ApiResponseEnvelope<T> | T>(url, config);
    return unwrapEnvelope(response);
  } catch (err: unknown) {
    throw extractApiError(err);
  }
}

export function parseContentDispositionFilename(headerValue: unknown): string | null {
  if (typeof headerValue !== 'string' || headerValue.trim() === '') {
    return null;
  }
  const utf8Match = headerValue.match(/filename\*\s*=\s*(?:UTF-8|utf-8)''([^;]+)/i);
  if (utf8Match && utf8Match[1]) {
    try {
      const decoded = decodeURIComponent(utf8Match[1].trim().replace(/^["']|["']$/g, ''));
      const sanitized = decoded.split(/[/\\]/).pop()?.trim() || '';
      if (sanitized) {
        return sanitized;
      }
    } catch {
      // Fallback to standard filename parsing
    }
  }

  const quotedMatch = headerValue.match(/filename\s*=\s*"([^"]+)"/i);
  if (quotedMatch && quotedMatch[1]) {
    const sanitized = quotedMatch[1].split(/[/\\]/).pop()?.trim() || '';
    if (sanitized) {
      return sanitized;
    }
  }

  const plainMatch = headerValue.match(/filename\s*=\s*([^;\s]+)/i);
  if (plainMatch && plainMatch[1]) {
    const sanitized = plainMatch[1].replace(/^["']|["']$/g, '').split(/[/\\]/).pop()?.trim() || '';
    if (sanitized) {
      return sanitized;
    }
  }

  return null;
}

async function parseBlobApiError(err: unknown): Promise<ApiClientError> {
  if (axios.isAxiosError(err) && err.response?.data instanceof Blob) {
    try {
      const text = await err.response.data.text();
      const parsed: unknown = JSON.parse(text);
      if (isApiResponseEnvelope<unknown>(parsed)) {
        return new ApiClientError(parsed.message || err.message, {
          status: err.response.status,
          code: parsed.code,
          traceId: parsed.meta.trace_id,
          errors: extractValidationErrorsFromBody(parsed),
        });
      }
      if (
        typeof parsed === 'object' &&
        parsed !== null &&
        'message' in parsed &&
        typeof (parsed as Record<string, unknown>).message === 'string'
      ) {
        return new ApiClientError((parsed as Record<string, unknown>).message as string, {
          status: err.response.status,
          errors: extractValidationErrorsFromBody(parsed),
        });
      }
    } catch {
      // Fallback to extractApiError
    }
  }
  return extractApiError(err);
}

export async function requestBlob(
  url: string,
  params?: Record<string, unknown>,
  config?: AxiosRequestConfig,
): Promise<{ blob: Blob; filename: string | null }> {
  try {
    const response = await http.get<Blob>(url, {
      ...config,
      params,
      responseType: 'blob',
    });

    const blob = response.data;
    if (blob instanceof Blob && blob.type.toLowerCase().includes('application/json')) {
      try {
        const text = await blob.text();
        const parsed: unknown = JSON.parse(text);
        if (isApiResponseEnvelope<unknown>(parsed) && parsed.code !== 0) {
          throw new ApiClientError(parsed.message || 'Download failed', {
            status: response.status,
            code: parsed.code,
            traceId: parsed.meta.trace_id,
            errors: extractValidationErrorsFromBody(parsed),
          });
        }
      } catch (innerErr: unknown) {
        if (innerErr instanceof ApiClientError) {
          throw innerErr;
        }
      }
    }

    const headersRecord = response.headers as Record<string, unknown> & {
      get?: (name: string) => unknown;
    };
    const disposition =
      typeof headersRecord.get === 'function'
        ? (headersRecord.get('content-disposition') ?? headersRecord['content-disposition'])
        : (headersRecord['content-disposition'] ?? headersRecord['Content-Disposition']);

    return {
      blob,
      filename: parseContentDispositionFilename(disposition),
    };
  } catch (err: unknown) {
    throw await parseBlobApiError(err);
  }
}

export default http;
