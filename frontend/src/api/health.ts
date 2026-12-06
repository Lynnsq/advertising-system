import axios from 'axios';
import http, {
  ApiClientError,
  extractApiError,
  isApiResponseEnvelope,
  type ApiResponseEnvelope,
} from './http';

export interface HealthCheckItem {
  status: 'ok' | 'error';
  latency_ms?: number;
  connection?: string;
  error?: string;
}

export interface HealthPayload {
  status: 'healthy' | 'degraded';
  app: {
    name: string;
    env: string;
    php_version: string;
    laravel_version: string;
    timezone: string;
  };
  checks: {
    database: HealthCheckItem;
    redis: HealthCheckItem;
  };
  extensions: Record<'pdo_mysql' | 'redis' | 'bcmath' | 'zip' | 'pcntl', boolean>;
  packages: {
    sanctum: boolean;
    spatie_permission: {
      installed: boolean;
      teams: boolean;
      team_foreign_key: string | null;
    };
    openspout: boolean;
  };
}

function isHealthPayload(value: unknown): value is HealthPayload {
  if (typeof value !== 'object' || value === null) {
    return false;
  }
  const candidate = value as Record<string, unknown>;
  return (
    (candidate.status === 'healthy' || candidate.status === 'degraded') &&
    typeof candidate.app === 'object' &&
    candidate.app !== null &&
    typeof candidate.checks === 'object' &&
    candidate.checks !== null &&
    typeof candidate.extensions === 'object' &&
    candidate.extensions !== null &&
    typeof candidate.packages === 'object' &&
    candidate.packages !== null
  );
}

export async function fetchHealth(): Promise<ApiResponseEnvelope<HealthPayload>> {
  try {
    const response = await http.get<ApiResponseEnvelope<HealthPayload>>('/health');
    if (isApiResponseEnvelope<HealthPayload>(response.data) && isHealthPayload(response.data.data)) {
      return response.data;
    }
    throw new ApiClientError('Unexpected health response payload format', {
      status: response.status,
    });
  } catch (error: unknown) {
    if (axios.isAxiosError(error) && error.response) {
      const payload = error.response.data;
      if (isApiResponseEnvelope<HealthPayload>(payload) && isHealthPayload(payload.data)) {
        return payload;
      }
    }
    throw extractApiError(error);
  }
}
