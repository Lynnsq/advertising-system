<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { ArrowLeftOutlined, HomeOutlined } from '@ant-design/icons-vue';
import { getFirstAccessiblePath } from '@/router/dynamicRoutes';
import { useAuthStore } from '@/stores/auth';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();

const restrictedPath = computed(() =>
  typeof route.query.from === 'string' && route.query.from.trim() !== ''
    ? route.query.from
    : null,
);

function handleBackHome(): void {
  const target = authStore.isAuthenticated ? getFirstAccessiblePath(authStore.menus) : '/login';
  void router.replace(target);
}

function handleGoBack(): void {
  if (window.history.length > 1) {
    router.back();
  } else {
    handleBackHome();
  }
}
</script>

<template>
  <div class="forbidden-page">
    <div class="forbidden-card b2b-card">
      <a-result
        status="403"
        :title="t('errors.forbiddenTitle')"
        :sub-title="t('errors.forbiddenSubtitle')"
      >
        <template #extra>
          <div class="forbidden-meta">
            <div v-if="restrictedPath" class="meta-line">
              <span class="meta-label">{{ t('errors.requestedPath') }}:</span>
              <code class="mono-text">{{ restrictedPath }}</code>
            </div>
            <div v-if="authStore.roles.length > 0" class="meta-line">
              <span class="meta-label">{{ t('errors.currentRoles') }}:</span>
              <a-tag
                v-for="role in authStore.roles"
                :key="role"
                color="blue"
                class="mono-text"
              >
                {{ role }}
              </a-tag>
            </div>
          </div>

          <div class="forbidden-actions">
            <a-button @click="handleGoBack">
              <template #icon><ArrowLeftOutlined /></template>
              {{ t('errors.goBack') }}
            </a-button>
            <a-button type="primary" @click="handleBackHome">
              <template #icon><HomeOutlined /></template>
              {{ t('errors.backHome') }}
            </a-button>
          </div>
        </template>
      </a-result>
    </div>
  </div>
</template>

<style scoped>
.forbidden-page {
  min-height: 100vh;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  background-color: var(--bg-canvas);
}

.forbidden-card {
  width: 100%;
  max-width: 560px;
  padding: 16px;
}

.forbidden-meta {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  margin-bottom: 16px;
}

.meta-line {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  justify-content: center;
  font-size: 12px;
}

.meta-label {
  color: var(--text-secondary);
}

.forbidden-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
}
</style>
