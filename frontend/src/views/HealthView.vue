<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { message, type TableColumnsType } from 'ant-design-vue';
import {
  ApiOutlined,
  CheckCircleOutlined,
  ClockCircleOutlined,
  CloseCircleOutlined,
  ClusterOutlined,
  CopyOutlined,
  DatabaseOutlined,
  ExclamationCircleOutlined,
  ReloadOutlined,
  SafetyCertificateOutlined,
  ToolOutlined,
} from '@ant-design/icons-vue';
import { fetchHealth, type HealthPayload } from '@/api/health';
import { extractApiError, type ApiResponseEnvelope } from '@/api/http';
import HealthLatencyChart, {
  type HealthLatencySample,
} from '@/components/Charts/HealthLatencyChart.vue';
import { useAppStore } from '@/stores/app';
import { formatDateTime } from '@/utils/dayjs';

type ExtensionKey = keyof HealthPayload['extensions'];

const EXTENSION_ORDER: readonly ExtensionKey[] = [
  'pdo_mysql',
  'redis',
  'bcmath',
  'zip',
  'pcntl',
];

const { t } = useI18n();
const appStore = useAppStore();

const loading = ref(false);
const envelope = ref<ApiResponseEnvelope<HealthPayload> | null>(null);
const errorState = ref<{
  message: string;
  status?: number;
  code?: number;
  traceId?: string;
} | null>(null);
const lastCheckedUtc = ref<string | null>(null);
const probeSequence = ref(0);
const probeHistory = ref<HealthLatencySample[]>([]);

const payload = computed(() => envelope.value?.data ?? null);
const meta = computed(() => envelope.value?.meta ?? null);

const overallStatusKey = computed<'healthy' | 'degraded' | 'unreachable' | 'loading'>(() => {
  if (!payload.value && loading.value) {
    return 'loading';
  }
  if (!payload.value && errorState.value) {
    return 'unreachable';
  }
  if (payload.value) {
    return payload.value.status;
  }
  return 'unreachable';
});

const overallTagColor = computed(() => {
  switch (overallStatusKey.value) {
    case 'healthy':
      return 'success';
    case 'degraded':
      return 'warning';
    case 'loading':
      return 'processing';
    default:
      return 'error';
  }
});

const formattedServerTime = computed(() => {
  if (!meta.value?.timestamp) {
    return '--';
  }
  return formatDateTime(meta.value.timestamp, appStore.timezone, 'YYYY-MM-DD HH:mm:ss');
});

const formattedLastChecked = computed(() => {
  if (!lastCheckedUtc.value) {
    return '--';
  }
  return formatDateTime(lastCheckedUtc.value, appStore.timezone, 'YYYY-MM-DD HH:mm:ss');
});

const extensionItems = computed(() =>
  EXTENSION_ORDER.map((key) => ({
    key,
    loaded: payload.value ? Boolean(payload.value.extensions[key]) : false,
    description: t(`health.extensions.items.${key}`),
  })),
);

const historyColumns = computed<TableColumnsType<HealthLatencySample>>(() => [
  {
    title: t('health.history.columns.index'),
    dataIndex: 'id',
    key: 'id',
    width: 68,
    align: 'right',
    className: 'num-col',
  },
  {
    title: t('health.history.columns.checkedAt'),
    dataIndex: 'checkedAt',
    key: 'checkedAt',
    width: 190,
  },
  {
    title: t('health.history.columns.status'),
    dataIndex: 'status',
    key: 'status',
    width: 140,
  },
  {
    title: t('health.history.columns.mysqlLatency'),
    dataIndex: 'mysqlMs',
    key: 'mysqlMs',
    width: 120,
    align: 'right',
    className: 'num-col',
  },
  {
    title: t('health.history.columns.redisLatency'),
    dataIndex: 'redisMs',
    key: 'redisMs',
    width: 120,
    align: 'right',
    className: 'num-col',
  },
  {
    title: t('health.history.columns.traceId'),
    dataIndex: 'traceId',
    key: 'traceId',
    ellipsis: true,
  },
]);

const reversedHistory = computed(() => [...probeHistory.value].reverse());

function formatLatencyValue(value: number | undefined | null): string {
  if (typeof value !== 'number' || Number.isNaN(value)) {
    return '--';
  }
  return value.toFixed(2);
}

async function copyTraceId(traceId: string | undefined): Promise<void> {
  if (!traceId) {
    return;
  }
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(traceId);
    }
    message.success(t('health.copied'));
  } catch {
    message.info(traceId);
  }
}

async function runHealthCheck(): Promise<void> {
  if (loading.value) {
    return;
  }
  loading.value = true;
  errorState.value = null;

  try {
    const result = await fetchHealth();
    envelope.value = result;
    const timestampUtc = result.meta.timestamp || new Date().toISOString();
    lastCheckedUtc.value = timestampUtc;

    probeSequence.value += 1;
    const sample: HealthLatencySample = {
      id: probeSequence.value,
      checkedAt: timestampUtc,
      mysqlMs:
        typeof result.data.checks.database.latency_ms === 'number'
          ? result.data.checks.database.latency_ms
          : null,
      redisMs:
        typeof result.data.checks.redis.latency_ms === 'number'
          ? result.data.checks.redis.latency_ms
          : null,
      status: result.data.status,
      traceId: result.meta.trace_id,
    };

    probeHistory.value = [...probeHistory.value.slice(-19), sample];
  } catch (err: unknown) {
    const apiError = extractApiError(err);
    const nowIso = new Date().toISOString();
    lastCheckedUtc.value = nowIso;
    errorState.value = {
      message: apiError.message,
      status: apiError.status,
      code: apiError.code,
      traceId: apiError.traceId,
    };

    probeSequence.value += 1;
    probeHistory.value = [
      ...probeHistory.value.slice(-19),
      {
        id: probeSequence.value,
        checkedAt: nowIso,
        mysqlMs: null,
        redisMs: null,
        status: 'unreachable',
        traceId: apiError.traceId,
      },
    ];
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  void runHealthCheck();
});
</script>

<template>
  <section class="health-view">
    <div class="page-toolbar b2b-card">
      <div class="toolbar-heading">
        <div class="toolbar-title-row">
          <h1 class="page-title">{{ t('health.pageTitle') }}</h1>
          <a-tag :color="overallTagColor" class="status-pill-tag">
            <template #icon>
              <CheckCircleOutlined v-if="overallStatusKey === 'healthy'" />
              <ExclamationCircleOutlined v-else-if="overallStatusKey === 'degraded'" />
              <CloseCircleOutlined v-else-if="overallStatusKey === 'unreachable'" />
            </template>
            {{ t(`health.status.${overallStatusKey}`) }}
          </a-tag>
        </div>
        <p class="page-subtitle">{{ t('health.pageSubtitle') }}</p>
      </div>

      <div class="toolbar-actions">
        <div class="toolbar-meta-chip">
          <span class="meta-label">{{ t('health.endpointLabel') }}:</span>
          <code class="mono-text meta-code">GET /api/v1/health</code>
        </div>
        <div class="toolbar-meta-chip">
          <span class="meta-label">{{ t('health.lastChecked') }}:</span>
          <span class="tabular-nums meta-value">{{ formattedLastChecked }}</span>
        </div>
        <a-button
          id="recheck-health-btn"
          type="primary"
          :loading="loading"
          @click="runHealthCheck"
        >
          <template #icon>
            <ReloadOutlined />
          </template>
          {{ loading ? t('health.checkingBtn') : t('health.recheckBtn') }}
        </a-button>
      </div>
    </div>

    <a-alert
      v-if="errorState"
      id="health-error-alert"
      type="error"
      show-icon
      class="diagnostics-alert"
    >
      <template #message>
        <div class="alert-header-row">
          <span class="alert-title">{{ t('health.error.title') }}</span>
          <a-button
            id="retry-health-btn"
            type="primary"
            danger
            size="small"
            :loading="loading"
            @click="runHealthCheck"
          >
            <template #icon><ReloadOutlined /></template>
            {{ t('health.error.retryBtn') }}
          </a-button>
        </div>
      </template>
      <template #description>
        <p class="alert-desc">
          {{ t('health.error.unreachableDesc', { endpoint: '/api/v1/health' }) }}
        </p>
        <div class="alert-detail-strip mono-text">
          <span v-if="errorState.status !== undefined">
            {{ t('health.error.httpStatus') }}: {{ errorState.status }}
          </span>
          <span>{{ t('health.error.detailLabel') }}: {{ errorState.message }}</span>
          <span v-if="errorState.traceId">Trace ID: {{ errorState.traceId }}</span>
        </div>
      </template>
    </a-alert>

    <a-alert
      v-else-if="payload?.status === 'degraded'"
      type="warning"
      show-icon
      :message="t('health.error.degradedNotice')"
      class="diagnostics-alert"
    />

    <div class="kpi-grid">
      <div class="kpi-card b2b-card">
        <div class="kpi-card-top">
          <span class="kpi-label">{{ t('health.kpi.overallTitle') }}</span>
          <span class="kpi-icon-badge" :class="`badge-${overallStatusKey}`">
            <ApiOutlined />
          </span>
        </div>
        <div class="kpi-value-row num-col">
          <span class="kpi-main-value" :class="`text-${overallStatusKey}`">
            {{ t(`health.status.${overallStatusKey}`) }}
          </span>
        </div>
        <div class="kpi-card-footer">
          <span class="kpi-foot-hint">{{ t('health.kpi.overallHint') }}</span>
          <span class="tabular-nums kpi-foot-metric">
            {{ probeSequence }} {{ t('health.probeUnit') }}
          </span>
        </div>
      </div>

      <div class="kpi-card b2b-card">
        <div class="kpi-card-top">
          <span class="kpi-label">{{ t('health.kpi.mysqlTitle') }}</span>
          <a-tag
            v-if="payload"
            :color="payload.checks.database.status === 'ok' ? 'success' : 'error'"
            class="kpi-status-tag"
          >
            {{ t(`health.status.${payload.checks.database.status}`) }}
          </a-tag>
          <span v-else class="kpi-icon-badge">
            <DatabaseOutlined />
          </span>
        </div>
        <div class="kpi-value-row num-col">
          <span class="kpi-main-number tabular-nums">
            {{ formatLatencyValue(payload?.checks.database.latency_ms) }}
          </span>
          <span class="kpi-unit">{{ t('health.kpi.latencyUnit') }}</span>
        </div>
        <div class="kpi-card-footer">
          <span class="kpi-foot-hint">{{ t('health.kpi.mysqlConnection') }}</span>
          <span class="mono-text kpi-foot-metric">
            {{ payload?.checks.database.connection ?? '--' }}
          </span>
        </div>
        <div v-if="payload?.checks.database.error" class="kpi-error-line mono-text">
          {{ payload.checks.database.error }}
        </div>
      </div>

      <div class="kpi-card b2b-card">
        <div class="kpi-card-top">
          <span class="kpi-label">{{ t('health.kpi.redisTitle') }}</span>
          <a-tag
            v-if="payload"
            :color="payload.checks.redis.status === 'ok' ? 'success' : 'error'"
            class="kpi-status-tag"
          >
            {{ t(`health.status.${payload.checks.redis.status}`) }}
          </a-tag>
          <span v-else class="kpi-icon-badge">
            <ClusterOutlined />
          </span>
        </div>
        <div class="kpi-value-row num-col">
          <span class="kpi-main-number tabular-nums">
            {{ formatLatencyValue(payload?.checks.redis.latency_ms) }}
          </span>
          <span class="kpi-unit">{{ t('health.kpi.latencyUnit') }}</span>
        </div>
        <div class="kpi-card-footer">
          <span class="kpi-foot-hint">{{ t('health.kpi.redisConnection') }}</span>
          <span class="mono-text kpi-foot-metric">
            {{ payload?.checks.redis.connection ?? 'default' }}
          </span>
        </div>
        <div v-if="payload?.checks.redis.error" class="kpi-error-line mono-text">
          {{ payload.checks.redis.error }}
        </div>
      </div>

      <div class="kpi-card b2b-card">
        <div class="kpi-card-top">
          <span class="kpi-label">{{ t('health.kpi.serverTimeTitle') }}</span>
          <span class="kpi-icon-badge">
            <ClockCircleOutlined />
          </span>
        </div>
        <div class="kpi-value-row num-col">
          <span class="kpi-time-value tabular-nums">{{ formattedServerTime }}</span>
        </div>
        <div class="kpi-card-footer">
          <span class="kpi-foot-hint">{{ appStore.timezone }}</span>
          <span class="mono-text kpi-foot-metric truncate-utc" :title="meta?.timestamp">
            {{ meta?.timestamp ?? '--' }}
          </span>
        </div>
      </div>
    </div>

    <div class="telemetry-grid">
      <div class="telemetry-chart-col">
        <HealthLatencyChart :samples="probeHistory" :loading="loading" />
      </div>

      <div class="telemetry-meta-col b2b-card">
        <div class="section-header">
          <h3 class="section-title">{{ t('health.runtime.title') }}</h3>
          <a-button
            v-if="meta?.trace_id"
            type="text"
            size="small"
            class="copy-trace-btn"
            @click="copyTraceId(meta.trace_id)"
          >
            <template #icon><CopyOutlined /></template>
            {{ t('health.copyTrace') }}
          </a-button>
        </div>

        <dl class="kv-list">
          <div class="kv-row">
            <dt>{{ t('health.runtime.traceId') }}</dt>
            <dd class="mono-text tabular-nums">{{ meta?.trace_id ?? '--' }}</dd>
          </div>
          <div class="kv-row">
            <dt>{{ t('health.runtime.envelopeCode') }}</dt>
            <dd class="mono-text num-col">{{ envelope?.code ?? '--' }}</dd>
          </div>
          <div class="kv-row">
            <dt>{{ t('health.runtime.envelopeMsg') }}</dt>
            <dd class="mono-text">{{ envelope?.message ?? '--' }}</dd>
          </div>
          <div class="kv-row">
            <dt>{{ t('health.runtime.appName') }}</dt>
            <dd>{{ payload?.app.name ?? '--' }}</dd>
          </div>
          <div class="kv-row">
            <dt>{{ t('health.runtime.appEnv') }}</dt>
            <dd>
              <a-tag v-if="payload?.app.env" color="default" class="mono-text">
                {{ payload.app.env }}
              </a-tag>
              <span v-else>--</span>
            </dd>
          </div>
          <div class="kv-row">
            <dt>{{ t('health.runtime.phpVersion') }}</dt>
            <dd class="mono-text tabular-nums">{{ payload?.app.php_version ?? '--' }}</dd>
          </div>
          <div class="kv-row">
            <dt>{{ t('health.runtime.laravelVersion') }}</dt>
            <dd class="mono-text tabular-nums">{{ payload?.app.laravel_version ?? '--' }}</dd>
          </div>
          <div class="kv-row">
            <dt>{{ t('health.runtime.serverTimezone') }}</dt>
            <dd class="mono-text">{{ payload?.app.timezone ?? '--' }}</dd>
          </div>
        </dl>
      </div>
    </div>

    <div class="baseline-grid">
      <div class="b2b-card panel-card">
        <div class="section-header">
          <div>
            <h3 class="section-title">
              <ToolOutlined class="section-icon" />
              {{ t('health.extensions.title') }}
            </h3>
            <p class="section-subtitle">{{ t('health.extensions.subtitle') }}</p>
          </div>
        </div>

        <div class="extensions-list">
          <div v-for="ext in extensionItems" :key="ext.key" class="extension-row">
            <div class="extension-info">
              <code class="mono-text extension-name">{{ ext.key }}</code>
              <span class="extension-desc">{{ ext.description }}</span>
            </div>
            <a-tag
              v-if="payload"
              :color="ext.loaded ? 'success' : 'error'"
              class="baseline-tag"
            >
              <template #icon>
                <CheckCircleOutlined v-if="ext.loaded" />
                <CloseCircleOutlined v-else />
              </template>
              {{ ext.loaded ? t('health.status.loaded') : t('health.status.missing') }}
            </a-tag>
            <a-tag v-else color="default">--</a-tag>
          </div>
        </div>
      </div>

      <div class="b2b-card panel-card">
        <div class="section-header">
          <div>
            <h3 class="section-title">
              <SafetyCertificateOutlined class="section-icon" />
              {{ t('health.packages.title') }}
            </h3>
            <p class="section-subtitle">{{ t('health.packages.subtitle') }}</p>
          </div>
        </div>

        <div class="packages-list">
          <div class="package-row">
            <div class="package-info">
              <div class="package-name">{{ t('health.packages.sanctumTitle') }}</div>
              <div class="package-desc">{{ t('health.packages.sanctumDesc') }}</div>
            </div>
            <a-tag
              v-if="payload"
              :color="payload.packages.sanctum ? 'success' : 'error'"
              class="baseline-tag"
            >
              {{
                payload.packages.sanctum
                  ? t('health.status.installed')
                  : t('health.status.notInstalled')
              }}
            </a-tag>
            <a-tag v-else color="default">--</a-tag>
          </div>

          <div class="package-row">
            <div class="package-info">
              <div class="package-name">{{ t('health.packages.spatieTitle') }}</div>
              <div class="package-desc">{{ t('health.packages.spatieDesc') }}</div>
              <div v-if="payload" class="spatie-meta">
                <a-tag
                  :color="payload.packages.spatie_permission.teams ? 'blue' : 'warning'"
                  class="mono-text"
                >
                  {{ t('health.packages.spatieTeams') }}:
                  {{
                    payload.packages.spatie_permission.teams
                      ? t('health.status.enabled')
                      : t('health.status.disabled')
                  }}
                </a-tag>
                <a-tag
                  :color="
                    payload.packages.spatie_permission.team_foreign_key === 'tenant_id'
                      ? 'blue'
                      : 'warning'
                  "
                  class="mono-text"
                >
                  {{ t('health.packages.spatieFk') }}:
                  {{ payload.packages.spatie_permission.team_foreign_key ?? 'null' }}
                </a-tag>
              </div>
            </div>
            <a-tag
              v-if="payload"
              :color="
                payload.packages.spatie_permission.installed &&
                payload.packages.spatie_permission.teams &&
                payload.packages.spatie_permission.team_foreign_key === 'tenant_id'
                  ? 'success'
                  : 'warning'
              "
              class="baseline-tag"
            >
              {{
                payload.packages.spatie_permission.installed
                  ? t('health.status.installed')
                  : t('health.status.notInstalled')
              }}
            </a-tag>
            <a-tag v-else color="default">--</a-tag>
          </div>

          <div class="package-row">
            <div class="package-info">
              <div class="package-name">{{ t('health.packages.openspoutTitle') }}</div>
              <div class="package-desc">{{ t('health.packages.openspoutDesc') }}</div>
            </div>
            <a-tag
              v-if="payload"
              :color="payload.packages.openspout ? 'success' : 'error'"
              class="baseline-tag"
            >
              {{
                payload.packages.openspout
                  ? t('health.status.installed')
                  : t('health.status.notInstalled')
              }}
            </a-tag>
            <a-tag v-else color="default">--</a-tag>
          </div>
        </div>
      </div>
    </div>

    <div class="b2b-card panel-card">
      <div class="section-header">
        <div>
          <h3 class="section-title">{{ t('health.history.title') }}</h3>
          <p class="section-subtitle">
            {{ t('health.history.subtitle', { count: reversedHistory.length }) }}
          </p>
        </div>
      </div>

      <a-table
        :columns="historyColumns"
        :data-source="reversedHistory"
        :pagination="false"
        row-key="id"
        size="small"
        :scroll="{ x: 760 }"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'id'">
            <span class="tabular-nums mono-text">#{{ record.id }}</span>
          </template>
          <template v-else-if="column.key === 'checkedAt'">
            <span class="tabular-nums">
              {{ formatDateTime(record.checkedAt, appStore.timezone, 'YYYY-MM-DD HH:mm:ss') }}
            </span>
          </template>
          <template v-else-if="column.key === 'status'">
            <a-tag
              :color="
                record.status === 'healthy'
                  ? 'success'
                  : record.status === 'degraded'
                    ? 'warning'
                    : 'error'
              "
            >
              {{ t(`health.status.${record.status}`) }}
            </a-tag>
          </template>
          <template v-else-if="column.key === 'mysqlMs'">
            <span class="tabular-nums">{{ formatLatencyValue(record.mysqlMs) }}</span>
          </template>
          <template v-else-if="column.key === 'redisMs'">
            <span class="tabular-nums">{{ formatLatencyValue(record.redisMs) }}</span>
          </template>
          <template v-else-if="column.key === 'traceId'">
            <span class="mono-text tabular-nums">{{ record.traceId ?? '--' }}</span>
          </template>
        </template>
      </a-table>
    </div>
  </section>
</template>

<style scoped>
.health-view {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.page-toolbar {
  padding: 16px 20px;
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
}

.toolbar-heading {
  min-width: 0;
  flex: 1 1 360px;
}

.toolbar-title-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  letter-spacing: -0.015em;
  color: var(--text-primary);
}

.status-pill-tag {
  margin: 0;
  font-weight: 600;
}

.page-subtitle {
  margin: 4px 0 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.toolbar-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.toolbar-meta-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  font-size: 12px;
}

.meta-label {
  color: var(--text-muted);
}

.meta-code,
.meta-value {
  color: var(--text-primary);
  font-weight: 500;
}

.diagnostics-alert {
  border-radius: var(--radius-md);
}

.alert-header-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.alert-title {
  font-weight: 600;
}

.alert-desc {
  margin: 0 0 8px;
  font-size: 12px;
}

.alert-detail-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  font-size: 11px;
  opacity: 0.9;
}

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
}

.kpi-card {
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.kpi-card-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.kpi-label {
  font-size: 12px;
  font-weight: 500;
  color: var(--text-secondary);
}

.kpi-status-tag {
  margin: 0;
  font-size: 11px;
}

.kpi-icon-badge {
  width: 26px;
  height: 26px;
  border-radius: 6px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background-color: var(--bg-surface-subtle);
  color: var(--text-secondary);
  font-size: 13px;
}

.badge-healthy {
  background-color: var(--status-success-soft);
  color: var(--status-success);
}

.badge-degraded {
  background-color: var(--status-warning-soft);
  color: var(--status-warning);
}

.badge-unreachable {
  background-color: var(--status-danger-soft);
  color: var(--status-danger);
}

.kpi-value-row {
  display: flex;
  align-items: baseline;
  justify-content: flex-end;
  gap: 6px;
  min-height: 32px;
}

.kpi-main-number {
  font-size: 24px;
  font-weight: 700;
  line-height: 1.2;
  color: var(--text-primary);
}

.kpi-main-value {
  font-size: 18px;
  font-weight: 700;
  line-height: 1.3;
}

.kpi-time-value {
  font-size: 16px;
  font-weight: 700;
  line-height: 1.4;
  color: var(--text-primary);
}

.text-healthy {
  color: var(--status-success);
}

.text-degraded {
  color: var(--status-warning);
}

.text-unreachable {
  color: var(--status-danger);
}

.kpi-unit {
  font-size: 12px;
  color: var(--text-muted);
  font-weight: 500;
}

.kpi-card-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px solid var(--border-subtle);
  font-size: 11px;
}

.kpi-foot-hint {
  color: var(--text-muted);
  white-space: nowrap;
}

.kpi-foot-metric {
  color: var(--text-secondary);
  font-weight: 500;
}

.truncate-utc {
  max-width: 150px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.kpi-error-line {
  font-size: 11px;
  color: var(--status-danger);
  background-color: var(--status-danger-soft);
  padding: 4px 8px;
  border-radius: 4px;
  word-break: break-word;
}

.telemetry-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr);
  gap: 14px;
  align-items: stretch;
}

.telemetry-meta-col,
.panel-card {
  padding: 16px 18px;
}

.section-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;
}

.section-title {
  margin: 0;
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary);
}

.section-icon {
  color: var(--accent-primary);
}

.section-subtitle {
  margin: 4px 0 0;
  font-size: 12px;
  color: var(--text-muted);
}

.copy-trace-btn {
  font-size: 12px;
  padding: 0 6px;
}

.kv-list {
  margin: 0;
  display: flex;
  flex-direction: column;
}

.kv-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 8px 0;
  border-bottom: 1px solid var(--border-subtle);
  font-size: 12px;
}

.kv-row:last-child {
  border-bottom: none;
  padding-bottom: 0;
}

.kv-row dt {
  color: var(--text-secondary);
  font-weight: 500;
}

.kv-row dd {
  margin: 0;
  color: var(--text-primary);
  font-weight: 600;
  text-align: right;
  word-break: break-all;
}

.baseline-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}

.extensions-list,
.packages-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.extension-row,
.package-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.extension-info,
.package-info {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.extension-name {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.extension-desc,
.package-desc {
  font-size: 12px;
  color: var(--text-muted);
}

.package-name {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.spatie-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;
}

.baseline-tag {
  margin: 0;
  flex-shrink: 0;
  font-weight: 600;
}

@media (max-width: 1180px) {
  .kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .telemetry-grid,
  .baseline-grid {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 640px) {
  .kpi-grid {
    grid-template-columns: 1fr;
  }
}
</style>
