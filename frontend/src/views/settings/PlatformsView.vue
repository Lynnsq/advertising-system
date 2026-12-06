<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { message, type TableColumnsType } from 'ant-design-vue';
import { EyeOutlined, ReloadOutlined, SearchOutlined } from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import { fetchPlatforms, updatePlatform } from '@/api/settings';
import { useAuthStore } from '@/stores/auth';
import type { AdPlatformItem } from '@/types/phase1';

interface CapabilityBadge {
  key: string;
  label: string;
  color: string;
}

const { t } = useI18n();
const authStore = useAuthStore();

const loading = ref(false);
const togglingId = ref<number | null>(null);
const keyword = ref('');
const platforms = ref<AdPlatformItem[]>([]);

const jsonModalOpen = ref(false);
const previewPlatform = ref<AdPlatformItem | null>(null);

const filteredPlatforms = computed(() => {
  const term = keyword.value.trim().toLowerCase();
  if (!term) {
    return platforms.value;
  }
  return platforms.value.filter(
    (item) =>
      item.code.toLowerCase().includes(term) ||
      item.name.toLowerCase().includes(term) ||
      (item.adapter_class ?? '').toLowerCase().includes(term),
  );
});

const columns = computed<TableColumnsType<AdPlatformItem>>(() => [
  {
    title: t('settings.platforms.code'),
    dataIndex: 'code',
    key: 'code',
    width: 170,
  },
  {
    title: t('settings.platforms.name'),
    dataIndex: 'name',
    key: 'name',
    width: 180,
  },
  {
    title: t('settings.platforms.enabledState'),
    dataIndex: 'is_enabled',
    key: 'is_enabled',
    width: 180,
  },
  {
    title: t('settings.platforms.capabilities'),
    dataIndex: 'capabilities',
    key: 'capabilities',
    width: 360,
  },
  {
    title: t('settings.platforms.adapterClass'),
    dataIndex: 'adapter_class',
    key: 'adapter_class',
    width: 280,
  },
]);

function asPlatform(record: unknown): AdPlatformItem {
  return record as AdPlatformItem;
}

function buildCapabilityBadges(capabilities: Record<string, unknown> | null): CapabilityBadge[] {
  if (!capabilities) {
    return [];
  }
  const badges: CapabilityBadge[] = [];
  for (const [key, val] of Object.entries(capabilities)) {
    if (Array.isArray(val)) {
      badges.push({
        key,
        label: `${key}: ${val.map(String).join(', ')}`,
        color: 'blue',
      });
    } else if (typeof val === 'boolean') {
      badges.push({
        key,
        label: `${key}: ${val ? 'true' : 'false'}`,
        color: val ? 'green' : 'default',
      });
    } else if (val !== null && val !== undefined) {
      badges.push({
        key,
        label: `${key}: ${String(val)}`,
        color: 'geekblue',
      });
    }
  }
  return badges;
}

function openJsonPreview(record: AdPlatformItem): void {
  previewPlatform.value = record;
  jsonModalOpen.value = true;
}

async function loadPlatforms(): Promise<void> {
  if (loading.value) {
    return;
  }
  loading.value = true;
  try {
    platforms.value = await fetchPlatforms();
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    loading.value = false;
  }
}

async function handleToggleEnabled(record: AdPlatformItem, nextValue: boolean): Promise<void> {
  if (!authStore.isPlatformAdmin || togglingId.value !== null) {
    return;
  }
  togglingId.value = record.id;
  try {
    const updated = await updatePlatform(record.id, { is_enabled: nextValue });
    platforms.value = platforms.value.map((item) => (item.id === record.id ? updated : item));
    message.success(t('common.updateSuccess'));
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    togglingId.value = null;
  }
}

onMounted(() => {
  void loadPlatforms();
});
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('settings.platforms.title') }}</h1>
        <p class="page-header-subtitle">{{ t('settings.platforms.subtitle') }}</p>
      </div>

      <div class="header-actions">
        <a-button size="small" :loading="loading" @click="loadPlatforms">
          <template #icon><ReloadOutlined /></template>
          {{ t('common.refresh') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card filter-toolbar">
      <div class="filter-controls">
        <a-input
          v-model:value="keyword"
          :placeholder="t('common.keywordPlaceholder')"
          allow-clear
          size="small"
          class="filter-input"
        >
          <template #prefix><SearchOutlined /></template>
        </a-input>
      </div>
      <div class="filter-actions">
        <a-button size="small" @click="keyword = ''">
          {{ t('common.reset') }}
        </a-button>
      </div>
    </div>

    <div class="b2b-card table-card">
      <a-table
        :columns="columns"
        :data-source="filteredPlatforms"
        :loading="loading"
        :pagination="false"
        row-key="id"
        size="small"
        :scroll="{ x: 1120 }"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'code'">
            <span class="mono-text code-cell">{{ asPlatform(record).code }}</span>
          </template>

          <template v-else-if="column.key === 'name'">
            <span class="platform-name">{{ asPlatform(record).name }}</span>
          </template>

          <template v-else-if="column.key === 'is_enabled'">
            <div class="enabled-cell">
              <a-switch
                v-if="authStore.isPlatformAdmin"
                v-permission="'platform.tenants.manage'"
                size="small"
                :checked="asPlatform(record).is_enabled"
                :loading="togglingId === asPlatform(record).id"
                @change="(checked: unknown) => handleToggleEnabled(asPlatform(record), Boolean(checked))"
              />
              <a-tag :color="asPlatform(record).is_enabled ? 'success' : 'default'">
                {{ asPlatform(record).is_enabled ? t('common.enabled') : t('common.disabled') }}
              </a-tag>
            </div>
          </template>

          <template v-else-if="column.key === 'capabilities'">
            <div class="capabilities-cell">
              <template v-if="buildCapabilityBadges(asPlatform(record).capabilities).length > 0">
                <a-tag
                  v-for="badge in buildCapabilityBadges(asPlatform(record).capabilities)"
                  :key="badge.key"
                  :color="badge.color"
                  class="cap-tag mono-text"
                >
                  {{ badge.label }}
                </a-tag>
                <a-button
                  type="link"
                  size="small"
                  class="json-btn"
                  @click="openJsonPreview(asPlatform(record))"
                >
                  <template #icon><EyeOutlined /></template>
                  JSON
                </a-button>
              </template>
              <span v-else class="muted-text">{{ t('common.none') }}</span>
            </div>
          </template>

          <template v-else-if="column.key === 'adapter_class'">
            <span v-if="asPlatform(record).adapter_class" class="mono-text adapter-text">
              {{ asPlatform(record).adapter_class }}
            </span>
            <span v-else class="muted-text">--</span>
          </template>
        </template>
      </a-table>
    </div>

    <a-modal
      v-model:open="jsonModalOpen"
      :title="
        previewPlatform
          ? `${previewPlatform.name} · ${t('settings.platforms.capabilities')}`
          : t('settings.platforms.capabilities')
      "
      :width="620"
    >
      <pre class="json-preview mono-text">{{
        JSON.stringify(previewPlatform?.capabilities ?? {}, null, 2)
      }}</pre>
      <template #footer>
        <a-button @click="jsonModalOpen = false">{{ t('common.close') }}</a-button>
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
  align-items: center;
  gap: 8px;
}

.filter-input {
  width: 260px;
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.code-cell {
  font-weight: 600;
}

.platform-name {
  font-weight: 500;
}

.enabled-cell {
  display: flex;
  align-items: center;
  gap: 8px;
}

.capabilities-cell {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}

.cap-tag {
  margin: 0;
  font-size: 11px;
  max-width: 100%;
  white-space: normal;
  word-break: break-word;
}

.json-btn {
  padding: 0 4px;
  height: auto;
}

.adapter-text {
  font-size: 12px;
  color: var(--text-secondary);
  word-break: break-all;
}

.muted-text {
  color: var(--text-muted);
}

.json-preview {
  margin: 0;
  padding: 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-primary);
  font-size: 12px;
  max-height: 420px;
  overflow: auto;
}
</style>
