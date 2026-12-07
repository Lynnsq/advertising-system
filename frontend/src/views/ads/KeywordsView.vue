<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import { BankOutlined } from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import { useAuthStore } from '@/stores/auth';
import KeywordsTablePanel from './components/KeywordsTablePanel.vue';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();

const requiresTenantSelection = computed(
  () => authStore.isPlatformAdmin && !authStore.activeTenant,
);

const routeAdGroupId = computed<number | undefined>(() => {
  const num = Number(route.query.ad_group_id);
  return Number.isInteger(num) && num > 0 ? num : undefined;
});

const routeCampaignId = computed<number | undefined>(() => {
  const num = Number(route.query.campaign_id);
  return Number.isInteger(num) && num > 0 ? num : undefined;
});

async function handleSwitchTenant(tenantId: number): Promise<void> {
  try {
    await authStore.switchTenant(tenantId, router);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  }
}
</script>

<template>
  <section class="workbench-page">
    <div class="b2b-card page-header-bar">
      <div>
        <h1 class="page-header-title">{{ t('ads.keywords.title') }}</h1>
        <p class="page-header-subtitle">{{ t('ads.keywords.subtitle') }}</p>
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

    <KeywordsTablePanel
      v-else
      :ad-group-id="routeAdGroupId"
      :campaign-id="routeCampaignId"
    />
  </section>
</template>

<style scoped>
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
</style>
