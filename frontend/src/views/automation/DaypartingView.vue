<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { TablePaginationConfig } from 'ant-design-vue/es/table/interface';
import {
  ArrowRightOutlined,
  BankOutlined,
  DeleteOutlined,
  EditOutlined,
  PlayCircleOutlined,
  PlusOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import {
  applyDaypartingSchedule,
  deleteDaypartingSchedule,
  fetchDaypartingSchedules,
  updateDaypartingSchedule,
} from '@/api/automation';
import { extractApiError } from '@/api/http';
import { fetchAdAccounts } from '@/api/settings';
import ProTable from '@/components/ProTable/ProTable.vue';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdAccountItem } from '@/types/phase1';
import type { ProTableColumn, ProTablePaginationConfig } from '@/types/phase2';
import {
  DAYPARTING_HOURS,
  DAYPARTING_MODES,
  DAYPARTING_TIMEZONES,
  DAYPARTING_WEEKDAYS,
  type DaypartingApplyResult,
  type DaypartingScheduleItem,
  type DaypartingScheduleQuery,
} from '@/types/phase4';
import { formatDateTime } from '@/utils/dayjs';
import { formatCurrency, toFixedDecimal } from '@/utils/decimal';
import DaypartingFormDrawer from './components/DaypartingFormDrawer.vue';

const { t, te } = useI18n();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const isZh = computed(() => appStore.locale === 'zh-CN');
const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);
const canManage = computed(() => authStore.hasPermission('automation.dayparting.manage'));

const loading = ref(false);
const togglingId = ref<number | null>(null);
const deletingId = ref<number | null>(null);
const schedules = ref<DaypartingScheduleItem[]>([]);
const adAccounts = ref<AdAccountItem[]>([]);
const total = ref(0);

const filters = reactive<{
  ad_account_id: number | undefined;
  timezone: string | undefined;
  mode: string | undefined;
  is_enabled: string | undefined;
  page: number;
  per_page: number;
}>({
  ad_account_id: undefined,
  timezone: undefined,
  mode: undefined,
  is_enabled: undefined,
  page: 1,
  per_page: 20,
});

// Form Drawer
const formDrawerOpen = ref(false);
const editingSchedule = ref<DaypartingScheduleItem | null>(null);

// Simulate Hour Apply Drawer
const applyDrawerOpen = ref(false);
const applyingSchedule = ref<DaypartingScheduleItem | null>(null);
const applyLoading = ref(false);
const applyResult = ref<DaypartingApplyResult | null>(null);
const applyForm = reactive<{
  day_of_week: string;
  hour: number;
  dry_run: boolean;
}>({
  day_of_week: 'mon',
  hour: 14,
  dry_run: true,
});

const accountOptions = computed(() =>
  adAccounts.value.map((acc) => ({
    value: acc.id,
    label: `${acc.name} (${acc.external_id})`,
  })),
);

const timezoneOptions = computed(() =>
  DAYPARTING_TIMEZONES.map((tz) => ({
    value: tz,
    label: t(`dayparting.timezones.${tz}`),
  })),
);

const modeOptions = computed(() =>
  DAYPARTING_MODES.map((m) => ({
    value: m,
    label: t(`dayparting.modes.${m}`),
  })),
);

const enabledOptions = computed(() => [
  { value: 'true', label: t('common.enabled') },
  { value: 'false', label: t('common.disabled') },
]);

const weekdayOptions = computed(() =>
  DAYPARTING_WEEKDAYS.map((day) => ({
    value: day,
    label: t(`dayparting.weekdays.${day}`),
  })),
);

const hourOptions = computed(() =>
  DAYPARTING_HOURS.map((hour) => ({
    value: hour,
    label: `${String(hour).padStart(2, '0')}:00`,
  })),
);

const paginationConfig = computed<ProTablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
}));

const columns = computed<Array<ProTableColumn<DaypartingScheduleItem>>>(() => [
  {
    key: 'name',
    title: t('dayparting.fields.name'),
    dataIndex: 'name',
    width: 220,
    fixed: 'left',
    hideable: false,
  },
  {
    key: 'ad_account_name',
    title: t('dayparting.fields.adAccount'),
    dataIndex: 'ad_account_name',
    width: 185,
  },
  {
    key: 'campaign_name',
    title: t('dayparting.fields.campaign'),
    dataIndex: 'campaign_name',
    width: 210,
  },
  {
    key: 'timezone',
    title: t('dayparting.fields.timezone'),
    dataIndex: 'timezone',
    width: 175,
  },
  {
    key: 'mode',
    title: t('dayparting.fields.mode'),
    dataIndex: 'mode',
    width: 185,
  },
  {
    key: 'base_daily_budget',
    title: t('dayparting.fields.baseDailyBudget'),
    dataIndex: 'base_daily_budget',
    width: 160,
    isNumeric: true,
  },
  {
    key: 'last_applied_multiplier',
    title: t('dayparting.fields.lastAppliedMultiplier'),
    dataIndex: 'last_applied_multiplier',
    width: 140,
    isNumeric: true,
  },
  {
    key: 'last_applied_hour',
    title: t('dayparting.fields.lastAppliedHour'),
    dataIndex: 'last_applied_hour',
    width: 185,
  },
  {
    key: 'is_enabled',
    title: t('dayparting.fields.isEnabled'),
    dataIndex: 'is_enabled',
    width: 100,
  },
  {
    key: 'actions',
    title: t('common.actions'),
    width: 245,
    fixed: 'right',
    hideable: false,
  },
]);

const selectedCellMultiplier = computed<string | null>(() => {
  const sched = applyingSchedule.value;
  if (!sched?.hourly_matrix) {
    return null;
  }
  const dayIdx = DAYPARTING_WEEKDAYS.indexOf(
    applyForm.day_of_week as (typeof DAYPARTING_WEEKDAYS)[number],
  );
  if (dayIdx < 0) {
    return null;
  }
  const matrix = sched.hourly_matrix;
  let row: Array<number | string> | undefined;
  if (Array.isArray(matrix)) {
    row = matrix[dayIdx];
  } else if (typeof matrix === 'object') {
    row = matrix[applyForm.day_of_week] ?? matrix[String(dayIdx)] ?? matrix[String(dayIdx + 1)];
  }
  const raw = row?.[applyForm.hour];
  if (raw === undefined || raw === null || raw === '') {
    return null;
  }
  const num = Number(raw);
  return Number.isFinite(num) ? toFixedDecimal(num, 2) : String(raw);
});

function asSchedule(record: unknown): DaypartingScheduleItem {
  return record as DaypartingScheduleItem;
}

function resolveModeLabel(mode: string): string {
  const key = `dayparting.modes.${mode}`;
  return te(key) ? t(key) : mode;
}

function resolveModeColor(mode: string): string {
  return mode === 'budget_pacing' ? 'purple' : 'blue';
}

function formatMultiplier(val: string | number | null | undefined): string {
  if (val === null || val === undefined || val === '') {
    return '--';
  }
  const formatted = toFixedDecimal(val, 2);
  return formatted === '--' ? '--' : `${formatted}x`;
}

function buildQueryParams(): DaypartingScheduleQuery {
  return {
    page: filters.page,
    per_page: filters.per_page,
    ad_account_id: filters.ad_account_id,
    timezone: filters.timezone,
    mode: filters.mode,
    is_enabled:
      filters.is_enabled === 'true'
        ? true
        : filters.is_enabled === 'false'
          ? false
          : undefined,
  };
}

async function loadAdAccounts(): Promise<void> {
  if (requiresTenantSelection.value || !authStore.hasPermission('settings.ad_accounts.view')) {
    return;
  }
  try {
    const res = await fetchAdAccounts({ per_page: 200 });
    adAccounts.value = res.items;
  } catch {
    // Non-critical filter list
  }
}

async function loadSchedules(): Promise<void> {
  if (requiresTenantSelection.value || loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchDaypartingSchedules(buildQueryParams());
    schedules.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadSchedules();
}

function handleReset(): void {
  filters.ad_account_id = undefined;
  filters.timezone = undefined;
  filters.mode = undefined;
  filters.is_enabled = undefined;
  filters.page = 1;
  void loadSchedules();
}

function handlePageChange(page: number, pageSize: number): void {
  filters.page = page;
  filters.per_page = pageSize;
  void loadSchedules();
}

function handleTableChangeNoop(_pag: TablePaginationConfig): void {
  // Handled via pageChange
}

function openCreateDrawer(): void {
  editingSchedule.value = null;
  formDrawerOpen.value = true;
}

function openEditDrawer(schedule: DaypartingScheduleItem): void {
  editingSchedule.value = schedule;
  formDrawerOpen.value = true;
}

function openApplyDrawer(schedule: DaypartingScheduleItem): void {
  applyingSchedule.value = schedule;
  applyResult.value = null;
  applyForm.day_of_week = 'mon';
  applyForm.hour = 14;
  applyForm.dry_run = true;
  applyDrawerOpen.value = true;
}

async function handleToggleEnabled(
  schedule: DaypartingScheduleItem,
  checked: boolean,
): Promise<void> {
  if (!canManage.value || togglingId.value !== null) {
    return;
  }
  togglingId.value = schedule.id;
  const previous = schedule.is_enabled;
  schedule.is_enabled = checked;
  try {
    const updated = await updateDaypartingSchedule(schedule.id, { is_enabled: checked });
    const idx = schedules.value.findIndex((item) => item.id === schedule.id);
    if (idx !== -1) {
      schedules.value[idx] = updated;
    }
    message.success(t('common.updateSuccess'));
  } catch (err: unknown) {
    schedule.is_enabled = previous;
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    togglingId.value = null;
  }
}

async function handleDelete(schedule: DaypartingScheduleItem): Promise<void> {
  if (!canManage.value || deletingId.value !== null) {
    return;
  }
  deletingId.value = schedule.id;
  try {
    await deleteDaypartingSchedule(schedule.id);
    message.success(t('common.deleteSuccess'));
    if (schedules.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadSchedules();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

async function handleSimulateApply(): Promise<void> {
  if (!applyingSchedule.value || applyLoading.value) {
    return;
  }
  applyLoading.value = true;
  try {
    const res = await applyDaypartingSchedule(applyingSchedule.value.id, {
      day_of_week: applyForm.day_of_week,
      hour: applyForm.hour,
      dry_run: applyForm.dry_run,
    });
    applyResult.value = res;
    message.success(
      applyForm.dry_run ? t('dayparting.apply.dryRunSuccess') : t('dayparting.apply.success'),
    );
    if (!applyForm.dry_run) {
      if (res.schedule) {
        const idx = schedules.value.findIndex((s) => s.id === res.schedule?.id);
        if (idx !== -1) {
          schedules.value[idx] = res.schedule;
          applyingSchedule.value = res.schedule;
        } else {
          void loadSchedules();
        }
      } else {
        void loadSchedules();
      }
    }
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    applyLoading.value = false;
  }
}

function handleScheduleSaved(saved: DaypartingScheduleItem): void {
  const idx = schedules.value.findIndex((item) => item.id === saved.id);
  if (idx !== -1) {
    schedules.value[idx] = saved;
  } else {
    void loadSchedules();
  }
}

function formatChangeJson(change: Record<string, unknown>): string {
  try {
    return JSON.stringify(change);
  } catch {
    return String(change);
  }
}

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}

onMounted(async () => {
  await loadAdAccounts();
  await loadSchedules();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('dayparting.title') }}</h1>
        <p class="page-header-subtitle">{{ t('dayparting.subtitle') }}</p>
      </div>
      <div class="header-actions">
        <a-button
          v-permission="'automation.dayparting.manage'"
          type="primary"
          size="small"
          :disabled="requiresTenantSelection"
          @click="openCreateDrawer"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('dayparting.create') }}
        </a-button>
      </div>
    </div>

    <div v-if="requiresTenantSelection" class="b2b-card tenant-required-card">
      <a-alert
        type="info"
        show-icon
        :message="t('layout.tenantSwitcher')"
        :description="t('overview.platformScopeHint')"
      />
      <div v-if="authStore.availableTenants.length > 0" class="quick-tenants-row">
        <a-button
          v-for="tenant in authStore.availableTenants"
          :key="tenant.id"
          size="small"
          type="primary"
          ghost
          :loading="authStore.switchingTenant"
          @click="handleSwitchTenant(tenant.id)"
        >
          <template #icon><BankOutlined /></template>
          {{ tenant.name }} ({{ tenant.code }})
        </a-button>
      </div>
    </div>

    <template v-else>
      <ProTable
        table-key="automation-dayparting"
        :columns="columns"
        :data-source="schedules"
        :loading="loading"
        :pagination="paginationConfig"
        :exportable="false"
        :selectable="false"
        :scroll-x="1620"
        @refresh="loadSchedules"
        @page-change="handlePageChange"
        @change="handleTableChangeNoop"
      >
        <template #emptyText>
          <a-empty :description="t('dayparting.empty')" />
        </template>

        <template #filters>
          <a-select
            v-model:value="filters.ad_account_id"
            :options="accountOptions"
            :placeholder="t('dayparting.fields.adAccount')"
            allow-clear
            show-search
            option-filter-prop="label"
            size="small"
            class="filter-select-lg"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.timezone"
            :options="timezoneOptions"
            :placeholder="t('dayparting.fields.timezone')"
            allow-clear
            size="small"
            class="filter-select-lg"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.mode"
            :options="modeOptions"
            :placeholder="t('dayparting.fields.mode')"
            allow-clear
            size="small"
            class="filter-select"
            @change="handleSearch"
          />

          <a-select
            v-model:value="filters.is_enabled"
            :options="enabledOptions"
            :placeholder="t('dayparting.fields.isEnabled')"
            allow-clear
            size="small"
            class="filter-select-sm"
            @change="handleSearch"
          />

          <a-button type="primary" size="small" @click="handleSearch">
            <template #icon><SearchOutlined /></template>
            {{ t('common.search') }}
          </a-button>
          <a-button size="small" @click="handleReset">
            {{ t('common.reset') }}
          </a-button>
        </template>

        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <span class="schedule-name">
              {{
                asSchedule(record).name ||
                asSchedule(record).campaign_name ||
                `#${asSchedule(record).id}`
              }}
            </span>
          </template>

          <template v-else-if="column.key === 'ad_account_name'">
            <span>
              {{
                asSchedule(record).ad_account_name ||
                `#${asSchedule(record).ad_account_id}`
              }}
            </span>
          </template>

          <template v-else-if="column.key === 'campaign_name'">
            <div class="campaign-cell">
              <span class="campaign-name">
                {{
                  asSchedule(record).campaign_name ||
                  `#${asSchedule(record).campaign_id}`
                }}
              </span>
              <span v-if="asSchedule(record).campaign_type" class="campaign-sub mono-text">
                {{ asSchedule(record).campaign_type }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'timezone'">
            <a-tag color="geekblue" class="mono-text">
              {{ asSchedule(record).timezone }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'mode'">
            <a-tag :color="resolveModeColor(asSchedule(record).mode)">
              {{ resolveModeLabel(asSchedule(record).mode) }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'base_daily_budget'">
            <span class="tabular-nums">
              {{
                asSchedule(record).base_daily_budget !== null &&
                asSchedule(record).base_daily_budget !== undefined
                  ? formatCurrency(asSchedule(record).base_daily_budget, 'USD', 2)
                  : '--'
              }}
            </span>
          </template>

          <template v-else-if="column.key === 'last_applied_multiplier'">
            <span class="tabular-nums multiplier-val">
              {{ formatMultiplier(asSchedule(record).last_applied_multiplier) }}
            </span>
          </template>

          <template v-else-if="column.key === 'last_applied_hour'">
            <div class="applied-cell">
              <span class="mono-text tabular-nums">
                {{ asSchedule(record).last_applied_hour || t('dayparting.apply.neverApplied') }}
              </span>
              <span v-if="asSchedule(record).last_applied_at" class="applied-time tabular-nums">
                {{ formatDateTime(asSchedule(record).last_applied_at, appStore.timezone) }}
              </span>
            </div>
          </template>

          <template v-else-if="column.key === 'is_enabled'">
            <a-switch
              :checked="asSchedule(record).is_enabled"
              size="small"
              :disabled="!canManage"
              :loading="togglingId === asSchedule(record).id"
              @change="
                (checked: unknown) => handleToggleEnabled(asSchedule(record), Boolean(checked))
              "
            />
          </template>

          <template v-else-if="column.key === 'actions'">
            <div class="row-actions">
              <a-button
                v-permission="'automation.dayparting.manage'"
                type="link"
                size="small"
                @click="openEditDrawer(asSchedule(record))"
              >
                <template #icon><EditOutlined /></template>
                {{ t('common.edit') }}
              </a-button>

              <a-button
                v-permission="'automation.dayparting.manage'"
                type="link"
                size="small"
                @click="openApplyDrawer(asSchedule(record))"
              >
                <template #icon><PlayCircleOutlined /></template>
                {{ t('dayparting.apply.button') }}
              </a-button>

              <span v-permission="'automation.dayparting.manage'">
                <a-popconfirm
                  :title="
                    t('common.confirmDelete', {
                      name:
                        asSchedule(record).name ||
                        asSchedule(record).campaign_name ||
                        `#${asSchedule(record).id}`,
                    })
                  "
                  :ok-text="t('common.confirm')"
                  :cancel-text="t('common.cancel')"
                  @confirm="handleDelete(asSchedule(record))"
                >
                  <a-button
                    type="link"
                    size="small"
                    danger
                    :loading="deletingId === asSchedule(record).id"
                  >
                    <template #icon><DeleteOutlined /></template>
                  </a-button>
                </a-popconfirm>
              </span>
            </div>
          </template>
        </template>
      </ProTable>
    </template>

    <DaypartingFormDrawer
      v-model:open="formDrawerOpen"
      :schedule="editingSchedule"
      @saved="handleScheduleSaved"
    />

    <!-- Simulate Hour Apply Drawer -->
    <a-drawer
      v-model:open="applyDrawerOpen"
      :title="t('dayparting.apply.drawerTitle')"
      :width="600"
      :destroy-on-close="true"
    >
      <div v-if="applyingSchedule" class="apply-drawer-stack">
        <p class="drawer-subtitle">{{ t('dayparting.apply.drawerSubtitle') }}</p>

        <a-descriptions bordered size="small" :column="2">
          <a-descriptions-item :label="t('dayparting.fields.name')">
            {{ applyingSchedule.name || `#${applyingSchedule.id}` }}
          </a-descriptions-item>
          <a-descriptions-item :label="t('dayparting.fields.campaign')">
            {{ applyingSchedule.campaign_name || `#${applyingSchedule.campaign_id}` }}
          </a-descriptions-item>
          <a-descriptions-item :label="t('dayparting.fields.timezone')">
            <a-tag color="geekblue" class="mono-text">{{ applyingSchedule.timezone }}</a-tag>
          </a-descriptions-item>
          <a-descriptions-item :label="t('dayparting.fields.mode')">
            <a-tag :color="resolveModeColor(applyingSchedule.mode)">
              {{ resolveModeLabel(applyingSchedule.mode) }}
            </a-tag>
          </a-descriptions-item>
        </a-descriptions>

        <div class="apply-form-card">
          <div class="form-grid-2">
            <div>
              <div class="field-label">{{ t('dayparting.apply.simulatedDay') }}</div>
              <a-select
                v-model:value="applyForm.day_of_week"
                :options="weekdayOptions"
                class="full-width"
              />
            </div>

            <div>
              <div class="field-label">{{ t('dayparting.apply.simulatedHour') }}</div>
              <a-select
                v-model:value="applyForm.hour"
                :options="hourOptions"
                class="full-width"
              />
            </div>
          </div>

          <div v-if="selectedCellMultiplier !== null" class="matrix-preview-strip">
            <span class="preview-strip-label">
              {{ t('dayparting.apply.rawMultiplier') }}:
            </span>
            <span class="preview-strip-val mono-text tabular-nums">
              {{ selectedCellMultiplier }}x
            </span>
          </div>

          <a-checkbox v-model:checked="applyForm.dry_run">
            {{ t('dayparting.apply.dryRun') }}
          </a-checkbox>

          <div class="apply-submit-row">
            <a-button
              v-permission="'automation.dayparting.manage'"
              type="primary"
              :loading="applyLoading"
              @click="handleSimulateApply"
            >
              <template #icon><PlayCircleOutlined /></template>
              {{ t('dayparting.apply.execute') }}
            </a-button>
          </div>
        </div>

        <!-- Result Panel -->
        <div v-if="applyResult" class="apply-result-card">
          <a-alert
            v-if="applyResult.clamped"
            type="warning"
            show-icon
            :message="
              t('dayparting.apply.clampedNotice', {
                raw: applyResult.raw_multiplier ?? '--',
                applied: applyResult.applied_multiplier,
              })
            "
          />

          <div class="result-stats-grid">
            <div class="result-stat-box">
              <span class="result-stat-label">{{ t('dayparting.apply.rawMultiplier') }}</span>
              <span class="result-stat-val tabular-nums">
                {{ formatMultiplier(applyResult.raw_multiplier) }}
              </span>
            </div>
            <div class="result-stat-box is-highlight">
              <span class="result-stat-label">{{ t('dayparting.apply.appliedMultiplier') }}</span>
              <span class="result-stat-val tabular-nums">
                {{ formatMultiplier(applyResult.applied_multiplier) }}
              </span>
            </div>
            <div class="result-stat-box">
              <span class="result-stat-label">{{ t('dayparting.apply.affectedCount') }}</span>
              <span class="result-stat-val tabular-nums">
                {{ applyResult.affected_count ?? 0 }}
              </span>
            </div>
          </div>

          <div
            v-if="
              applyResult.before_daily_budget !== undefined ||
              applyResult.after_daily_budget !== undefined
            "
            class="budget-diff-box"
          >
            <div class="budget-diff-col">
              <span class="result-stat-label">{{ t('dayparting.apply.beforeBudget') }}</span>
              <span class="budget-val tabular-nums">
                {{ formatCurrency(applyResult.before_daily_budget, 'USD', 2) }}
              </span>
            </div>
            <ArrowRightOutlined class="budget-arrow" />
            <div class="budget-diff-col">
              <span class="result-stat-label">{{ t('dayparting.apply.afterBudget') }}</span>
              <span class="budget-val budget-after tabular-nums">
                {{ formatCurrency(applyResult.after_daily_budget, 'USD', 2) }}
              </span>
            </div>
          </div>

          <div v-if="applyResult.changes && applyResult.changes.length > 0" class="changes-box">
            <div class="changes-title">
              {{ isZh ? '实体调整明细' : 'Entity Adjustment Changes' }}
            </div>
            <div
              v-for="(change, idx) in applyResult.changes"
              :key="idx"
              class="change-row mono-text tabular-nums"
            >
              <template v-if="change.entity_name || change.before !== undefined || change.after !== undefined">
                <span class="change-entity">
                  {{ String(change.entity_name || change.label || `#${change.entity_id ?? idx + 1}`) }}
                </span>
                <span class="change-diff">
                  {{ String(change.before ?? change.before_value ?? '--') }}
                  →
                  <strong>{{ String(change.after ?? change.after_value ?? '--') }}</strong>
                </span>
              </template>
              <span v-else>{{ formatChangeJson(change) }}</span>
            </div>
          </div>
        </div>
      </div>

      <template #footer>
        <div class="drawer-footer">
          <a-button @click="applyDrawerOpen = false">{{ t('common.close') }}</a-button>
        </div>
      </template>
    </a-drawer>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.tenant-required-card {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.quick-tenants-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.filter-select-lg {
  width: 215px;
}

.filter-select {
  width: 175px;
}

.filter-select-sm {
  width: 120px;
}

.schedule-name {
  font-weight: 600;
  color: var(--text-primary);
}

.campaign-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.campaign-name {
  color: var(--text-primary);
  font-weight: 500;
}

.campaign-sub {
  font-size: 11px;
  color: var(--text-muted);
}

.multiplier-val {
  font-weight: 600;
  color: var(--accent-primary);
}

.applied-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.applied-time {
  font-size: 11px;
  color: var(--text-muted);
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}

.apply-drawer-stack {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.drawer-subtitle {
  margin: 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.apply-form-card {
  padding: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.field-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-secondary);
  margin-bottom: 4px;
}

.full-width {
  width: 100%;
}

.matrix-preview-strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
}

.preview-strip-label {
  font-size: 12px;
  color: var(--text-secondary);
}

.preview-strip-val {
  font-size: 14px;
  font-weight: 700;
  color: var(--accent-primary);
}

.apply-submit-row {
  display: flex;
  justify-content: flex-end;
}

.apply-result-card {
  padding: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.result-stats-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
}

.result-stat-box {
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
}

.result-stat-box.is-highlight {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
}

.result-stat-label {
  width: 100%;
  font-size: 11px;
  color: var(--text-secondary);
}

.result-stat-val {
  font-size: 16px;
  font-weight: 700;
  color: var(--text-primary);
}

.budget-diff-box {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
}

.budget-diff-col {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.budget-val {
  font-size: 15px;
  font-weight: 700;
  color: var(--text-primary);
}

.budget-after {
  color: var(--accent-primary);
}

.budget-arrow {
  color: var(--text-muted);
}

.changes-box {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.changes-title {
  font-size: 12px;
  font-weight: 700;
  color: var(--text-primary);
}

.change-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 6px 10px;
  border-radius: 4px;
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  font-size: 12px;
  color: var(--text-secondary);
}

.change-entity {
  color: var(--text-primary);
  font-weight: 500;
}

.change-diff strong {
  color: var(--accent-primary);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
}

@media (max-width: 640px) {
  .form-grid-2,
  .result-stats-grid {
    grid-template-columns: 1fr;
  }
}
</style>
