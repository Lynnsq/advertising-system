<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { message, type TableColumnsType, type TablePaginationConfig } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import {
  DeleteOutlined,
  EditOutlined,
  PlusOutlined,
  ReloadOutlined,
  SearchOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import {
  deleteExchangeRate,
  fetchExchangeRates,
  upsertExchangeRate,
} from '@/api/settings';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { ExchangeRateItem, ExchangeRateUpsertPayload } from '@/types/phase1';
import { dayjs } from '@/utils/dayjs';

const CURRENCY_OPTIONS = ['USD', 'CAD', 'MXN', 'EUR', 'GBP', 'CNY', 'JPY'] as const;

const { t } = useI18n();
const appStore = useAppStore();
const authStore = useAuthStore();

const loading = ref(false);
const saving = ref(false);
const deletingId = ref<number | null>(null);
const rates = ref<ExchangeRateItem[]>([]);
const total = ref(0);

const filters = reactive<{
  from_currency: string | undefined;
  to_currency: string | undefined;
  page: number;
  per_page: number;
}>({
  from_currency: undefined,
  to_currency: undefined,
  page: 1,
  per_page: 20,
});

const modalOpen = ref(false);
const formRef = ref<FormInstance>();

const formState = reactive<{
  from_currency: string;
  to_currency: string;
  rate: number | null;
  effective_date: string;
  is_global: boolean;
}>({
  from_currency: 'CAD',
  to_currency: 'USD',
  rate: 0.725,
  effective_date: dayjs().format('YYYY-MM-DD'),
  is_global: false,
});

const currencyOptions = computed(() =>
  CURRENCY_OPTIONS.map((code) => ({
    value: code,
    label: code,
  })),
);

const paginationConfig = computed<TablePaginationConfig>(() => ({
  current: filters.page,
  pageSize: filters.per_page,
  total: total.value,
  showSizeChanger: true,
  pageSizeOptions: ['10', '20', '50', '100'],
  showTotal: (count: number) => t('common.total', { total: count }),
}));

const canManage = computed(() => authStore.hasPermission('settings.exchange_rates.manage'));

const columns = computed<TableColumnsType<ExchangeRateItem>>(() => {
  const base: TableColumnsType<ExchangeRateItem> = [
    {
      title: t('settings.exchangeRates.fromCurrency'),
      dataIndex: 'from_currency',
      key: 'from_currency',
      width: 140,
    },
    {
      title: t('settings.exchangeRates.toCurrency'),
      dataIndex: 'to_currency',
      key: 'to_currency',
      width: 140,
    },
    {
      title: t('settings.exchangeRates.rate'),
      dataIndex: 'rate',
      key: 'rate',
      width: 160,
      align: 'right',
      className: 'num-col',
    },
    {
      title: t('settings.exchangeRates.effectiveDate'),
      dataIndex: 'effective_date',
      key: 'effective_date',
      width: 150,
    },
    {
      title: t('settings.exchangeRates.scope'),
      dataIndex: 'tenant_id',
      key: 'scope',
      width: 160,
    },
  ];

  if (canManage.value) {
    base.push({
      title: t('common.actions'),
      key: 'actions',
      width: 170,
      fixed: 'right',
    });
  }

  return base;
});

const formRules = computed<Record<string, Rule[]>>(() => ({
  from_currency: [
    { required: true, message: t('settings.exchangeRates.fromCurrency'), trigger: 'change' },
  ],
  to_currency: [
    { required: true, message: t('settings.exchangeRates.toCurrency'), trigger: 'change' },
  ],
  rate: [
    {
      required: true,
      type: 'number',
      min: 0.0001,
      message: t('settings.exchangeRates.rate'),
      trigger: 'change',
    },
  ],
  effective_date: [
    { required: true, message: t('settings.exchangeRates.effectiveDate'), trigger: 'change' },
  ],
}));

function asRate(record: unknown): ExchangeRateItem {
  return record as ExchangeRateItem;
}

function formatRate(value: string | number): string {
  const num = Number(value);
  if (Number.isNaN(num)) {
    return String(value);
  }
  return num.toFixed(4);
}

function isGlobalRow(record: ExchangeRateItem): boolean {
  return record.tenant_id === null;
}

function canDeleteRow(record: ExchangeRateItem): boolean {
  if (!canManage.value) {
    return false;
  }
  if (isGlobalRow(record)) {
    return authStore.isPlatformAdmin;
  }
  return true;
}

async function loadExchangeRates(): Promise<void> {
  if (loading.value) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetchExchangeRates({
      page: filters.page,
      per_page: filters.per_page,
      from_currency: filters.from_currency || undefined,
      to_currency: filters.to_currency || undefined,
    });
    rates.value = res.items;
    total.value = res.pagination.total;
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadExchangeRates();
}

function handleReset(): void {
  filters.from_currency = undefined;
  filters.to_currency = undefined;
  filters.page = 1;
  void loadExchangeRates();
}

function handleTableChange(pagination: TablePaginationConfig): void {
  filters.page = pagination.current ?? 1;
  filters.per_page = pagination.pageSize ?? 20;
  void loadExchangeRates();
}

function openCreateModal(): void {
  formState.from_currency = 'CAD';
  formState.to_currency = 'USD';
  formState.rate = 0.725;
  formState.effective_date = dayjs().format('YYYY-MM-DD');
  formState.is_global = authStore.isPlatformAdmin && !authStore.activeTenant;
  modalOpen.value = true;
  formRef.value?.clearValidate();
}

function openEditModal(record: ExchangeRateItem): void {
  formState.from_currency = record.from_currency;
  formState.to_currency = record.to_currency;
  const parsedRate = Number(record.rate);
  formState.rate = Number.isNaN(parsedRate) ? 1 : parsedRate;
  formState.effective_date = record.effective_date.slice(0, 10);
  formState.is_global = authStore.isPlatformAdmin && isGlobalRow(record);
  modalOpen.value = true;
  formRef.value?.clearValidate();
}

async function handleSave(): Promise<void> {
  if (saving.value) {
    return;
  }
  try {
    await formRef.value?.validate();
  } catch {
    return;
  }
  if (formState.rate === null) {
    return;
  }

  saving.value = true;
  try {
    const payload: ExchangeRateUpsertPayload & { is_global?: boolean } = {
      from_currency: formState.from_currency.toUpperCase(),
      to_currency: formState.to_currency.toUpperCase(),
      rate: formState.rate.toFixed(4),
      effective_date: formState.effective_date,
    };

    if (authStore.isPlatformAdmin) {
      payload.is_global = !authStore.activeTenant || formState.is_global;
    }

    await upsertExchangeRate(payload);
    message.success(t('common.saveSuccess'));
    modalOpen.value = false;
    await loadExchangeRates();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(record: ExchangeRateItem): Promise<void> {
  if (!canDeleteRow(record) || deletingId.value !== null) {
    return;
  }
  deletingId.value = record.id;
  try {
    await deleteExchangeRate(record.id);
    message.success(t('common.deleteSuccess'));
    if (rates.value.length === 1 && filters.page > 1) {
      filters.page -= 1;
    }
    await loadExchangeRates();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    deletingId.value = null;
  }
}

onMounted(() => {
  void loadExchangeRates();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('settings.exchangeRates.title') }}</h1>
        <p class="page-header-subtitle">{{ t('settings.exchangeRates.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button size="small" :loading="loading" @click="loadExchangeRates">
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
        <a-button
          v-permission="'settings.exchange_rates.manage'"
          type="primary"
          size="small"
          @click="openCreateModal"
        >
          <template #icon><PlusOutlined /></template>
          {{ t('settings.exchangeRates.upsert') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card filter-toolbar">
      <div class="filter-controls">
        <a-select
          v-model:value="filters.from_currency"
          :options="currencyOptions"
          :placeholder="t('settings.exchangeRates.fromCurrency')"
          allow-clear
          show-search
          size="small"
          class="filter-select"
        />
        <a-select
          v-model:value="filters.to_currency"
          :options="currencyOptions"
          :placeholder="t('settings.exchangeRates.toCurrency')"
          allow-clear
          show-search
          size="small"
          class="filter-select"
        />
      </div>

      <div class="filter-actions">
        <a-button type="primary" size="small" @click="handleSearch">
          <template #icon><SearchOutlined /></template>
          {{ t('common.search') }}
        </a-button>
        <a-button size="small" @click="handleReset">
          {{ t('common.reset') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card table-card">
      <a-table
        :columns="columns"
        :data-source="rates"
        :loading="loading"
        :pagination="paginationConfig"
        row-key="id"
        size="small"
        :scroll="{ x: 920 }"
        @change="handleTableChange"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'from_currency'">
            <a-tag color="geekblue" class="mono-text">
              {{ asRate(record).from_currency }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'to_currency'">
            <a-tag color="cyan" class="mono-text">
              {{ asRate(record).to_currency }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'rate'">
            <span class="mono-text tabular-nums rate-value">
              {{ formatRate(asRate(record).rate) }}
            </span>
          </template>

          <template v-else-if="column.key === 'effective_date'">
            <span class="mono-text tabular-nums">
              {{ asRate(record).effective_date.slice(0, 10) }}
            </span>
          </template>

          <template v-else-if="column.key === 'scope'">
            <a-tag :color="isGlobalRow(asRate(record)) ? 'purple' : 'blue'">
              {{
                isGlobalRow(asRate(record))
                  ? t('settings.exchangeRates.globalScope')
                  : t('settings.exchangeRates.tenantScope')
              }}
            </a-tag>
          </template>

          <template v-else-if="column.key === 'actions'">
            <div v-permission="'settings.exchange_rates.manage'" class="row-actions">
              <a-button type="link" size="small" @click="openEditModal(asRate(record))">
                <template #icon><EditOutlined /></template>
                {{ t('common.edit') }}
              </a-button>

              <a-tooltip
                :title="
                  !canDeleteRow(asRate(record))
                    ? appStore.locale === 'zh-CN'
                      ? '仅平台超级管理员可删除全局基准汇率'
                      : 'Only Platform Super Admin can delete global baseline rates'
                    : ''
                "
              >
                <span>
                  <a-popconfirm
                    :title="t('common.confirmDeleteGeneric')"
                    :ok-text="t('common.confirm')"
                    :cancel-text="t('common.cancel')"
                    :disabled="!canDeleteRow(asRate(record))"
                    @confirm="handleDelete(asRate(record))"
                  >
                    <a-button
                      type="link"
                      size="small"
                      danger
                      :disabled="!canDeleteRow(asRate(record))"
                      :loading="deletingId === asRate(record).id"
                    >
                      <template #icon><DeleteOutlined /></template>
                      {{ t('common.delete') }}
                    </a-button>
                  </a-popconfirm>
                </span>
              </a-tooltip>
            </div>
          </template>
        </template>
      </a-table>
    </div>

    <a-modal
      v-model:open="modalOpen"
      :title="t('settings.exchangeRates.upsert')"
      :width="480"
      :destroy-on-close="true"
    >
      <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
        <div class="form-grid-2">
          <a-form-item :label="t('settings.exchangeRates.fromCurrency')" name="from_currency">
            <a-select
              v-model:value="formState.from_currency"
              :options="currencyOptions"
              show-search
            />
          </a-form-item>

          <a-form-item :label="t('settings.exchangeRates.toCurrency')" name="to_currency">
            <a-select
              v-model:value="formState.to_currency"
              :options="currencyOptions"
              show-search
            />
          </a-form-item>
        </div>

        <div class="form-grid-2">
          <a-form-item :label="t('settings.exchangeRates.rate')" name="rate">
            <a-input-number
              v-model:value="formState.rate"
              :min="0.0001"
              :step="0.0001"
              :precision="4"
              class="mono-text"
              style="width: 100%"
            />
          </a-form-item>

          <a-form-item :label="t('settings.exchangeRates.effectiveDate')" name="effective_date">
            <a-date-picker
              v-model:value="formState.effective_date"
              value-format="YYYY-MM-DD"
              style="width: 100%"
            />
          </a-form-item>
        </div>

        <a-form-item
          v-if="authStore.isPlatformAdmin && authStore.activeTenant"
          :label="t('settings.exchangeRates.scope')"
        >
          <div class="scope-switch-row">
            <a-switch v-model:checked="formState.is_global" size="small" />
            <span class="scope-switch-label">
              {{
                formState.is_global
                  ? t('settings.exchangeRates.globalScope')
                  : `${t('settings.exchangeRates.tenantScope')} (${authStore.activeTenant.name})`
              }}
            </span>
          </div>
        </a-form-item>
      </a-form>

      <template #footer>
        <a-button @click="modalOpen = false">{{ t('common.cancel') }}</a-button>
        <a-button
          v-permission="'settings.exchange_rates.manage'"
          type="primary"
          :loading="saving"
          @click="handleSave"
        >
          {{ t('common.save') }}
        </a-button>
      </template>
    </a-modal>
  </section>
</template>

<style scoped>
.header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.filter-select {
  width: 160px;
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.rate-value {
  font-weight: 600;
  color: var(--text-primary);
}

.row-actions {
  display: flex;
  align-items: center;
  gap: 2px;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.scope-switch-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.scope-switch-label {
  font-size: 12px;
  color: var(--text-secondary);
}
</style>
