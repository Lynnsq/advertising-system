<script setup lang="ts">
import { reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import {
  GlobalOutlined,
  LockOutlined,
  LoginOutlined,
  MailOutlined,
  SafetyCertificateOutlined,
  UserSwitchOutlined,
} from '@ant-design/icons-vue';
import { extractApiError } from '@/api/http';
import { getFirstAccessiblePath } from '@/router/dynamicRoutes';
import { useAppStore, type AppLocale } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';

interface DemoAccountItem {
  email: string;
  password: string;
  labelZh: string;
  labelEn: string;
  scopeBadge: string;
  tagColor: string;
}

const DEMO_ACCOUNTS: readonly DemoAccountItem[] = [
  {
    email: 'superadmin@adops.test',
    password: 'Password123!',
    labelZh: '平台超级管理员（跨租户切换）',
    labelEn: 'Platform Super Admin (Cross-Tenant)',
    scopeBadge: 'Platform Admin',
    tagColor: 'purple',
  },
  {
    email: 'admin@acme.test',
    password: 'Password123!',
    labelZh: 'Acme 租户管理员（全量范围）',
    labelEn: 'Acme Tenant Admin (All Scope)',
    scopeBadge: 'acme_global · admin',
    tagColor: 'blue',
  },
  {
    email: 'operator@acme.test',
    password: 'Password123!',
    labelZh: 'Acme 3P 投放运营（单店/单号白名单）',
    labelEn: 'Acme 3P Operator (Scoped)',
    scopeBadge: 'acme_global · operator',
    tagColor: 'cyan',
  },
  {
    email: 'analyst@acme.test',
    password: 'Password123!',
    labelZh: 'Acme 数据分析师（只读+审计+双店）',
    labelEn: 'Acme Analyst (Read-Only + Audit)',
    scopeBadge: 'acme_global · analyst',
    tagColor: 'green',
  },
  {
    email: 'admin@nova.test',
    password: 'Password123!',
    labelZh: 'Nova 租户管理员（独立隔离租户）',
    labelEn: 'Nova Tenant Admin (Isolated)',
    scopeBadge: 'nova_brands · admin',
    tagColor: 'orange',
  },
];

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const appStore = useAppStore();
const authStore = useAuthStore();

const formState = reactive({
  email: '',
  password: '',
});

const submitting = ref(false);
const activeDemoPanel = ref<string[]>(['demo']);
const errorBanner = ref<{ message: string; traceId?: string } | null>(null);

function fillDemoAccount(account: DemoAccountItem): void {
  formState.email = account.email;
  formState.password = account.password;
  errorBanner.value = null;
}

function handleLocaleSwitch(locale: AppLocale): void {
  appStore.setLocale(locale);
}

function resolvePostLoginTarget(): string {
  const rawRedirect = route.query.redirect;
  if (
    typeof rawRedirect === 'string' &&
    rawRedirect.startsWith('/') &&
    !rawRedirect.startsWith('//') &&
    !rawRedirect.startsWith('/login')
  ) {
    return rawRedirect;
  }
  return getFirstAccessiblePath(authStore.menus);
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) {
    return;
  }
  errorBanner.value = null;
  submitting.value = true;

  try {
    await authStore.login(formState.email.trim(), formState.password);
    message.success(t('auth.loginSuccess'));
    await router.replace(resolvePostLoginTarget());
  } catch (err: unknown) {
    const apiErr = extractApiError(err);
    errorBanner.value = {
      message: apiErr.message || t('common.requestFailed'),
      traceId: apiErr.traceId,
    };
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <div class="login-page">
    <div class="login-topbar">
      <div class="brand-cluster">
        <div class="brand-mark" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none">
            <rect x="2" y="12" width="4.5" height="9" rx="1.2" fill="currentColor" opacity="0.7" />
            <rect x="9.75" y="4" width="4.5" height="17" rx="1.2" fill="currentColor" />
            <rect x="17.5" y="8" width="4.5" height="13" rx="1.2" fill="currentColor" opacity="0.85" />
          </svg>
        </div>
        <div>
          <div class="brand-title">{{ t('app.brandName') }}</div>
          <div class="brand-subtitle">{{ t('app.brandSubtitle') }}</div>
        </div>
      </div>

      <div class="login-topbar-controls">
        <div class="segmented-switch" role="group" :aria-label="t('controls.languageLabel')">
          <button
            type="button"
            class="switch-btn"
            :class="{ active: appStore.locale === 'zh-CN' }"
            @click="handleLocaleSwitch('zh-CN')"
          >
            <GlobalOutlined />
            <span>{{ t('controls.zhLabel') }}</span>
          </button>
          <button
            type="button"
            class="switch-btn"
            :class="{ active: appStore.locale === 'en-US' }"
            @click="handleLocaleSwitch('en-US')"
          >
            <span>{{ t('controls.enLabel') }}</span>
          </button>
        </div>

        <button
          type="button"
          class="theme-toggle-btn"
          :aria-label="t('controls.themeLabel')"
          @click="appStore.toggleTheme()"
        >
          <span>{{ appStore.isDark ? t('controls.themeDark') : t('controls.themeLight') }}</span>
        </button>
      </div>
    </div>

    <div class="login-center">
      <div class="login-card b2b-card">
        <div class="login-card-header">
          <a-tag color="blue" class="phase-tag">
            <template #icon><SafetyCertificateOutlined /></template>
            {{ t('auth.phaseTag') }}
          </a-tag>
          <h1 class="login-title">{{ t('auth.loginTitle') }}</h1>
          <p class="login-subtitle">{{ t('auth.loginSubtitle') }}</p>
        </div>

        <a-alert
          v-if="errorBanner"
          id="login-error-alert"
          type="error"
          show-icon
          closable
          class="login-error-alert"
          :message="errorBanner.message"
          @close="errorBanner = null"
        >
          <template v-if="errorBanner.traceId" #description>
            <span class="mono-text">Trace ID: {{ errorBanner.traceId }}</span>
          </template>
        </a-alert>

        <a-form
          layout="vertical"
          :model="formState"
          @finish="handleSubmit"
        >
          <a-form-item
            name="email"
            :label="t('auth.email')"
            :rules="[
              { required: true, message: t('auth.emailRequired') },
              { type: 'email', message: t('auth.emailInvalid') },
            ]"
          >
            <a-input
              id="login-email-input"
              v-model:value="formState.email"
              size="large"
              autocomplete="username"
              :placeholder="t('auth.emailPlaceholder')"
            >
              <template #prefix><MailOutlined /></template>
            </a-input>
          </a-form-item>

          <a-form-item
            name="password"
            :label="t('auth.password')"
            :rules="[{ required: true, message: t('auth.passwordRequired') }]"
          >
            <a-input-password
              id="login-password-input"
              v-model:value="formState.password"
              size="large"
              autocomplete="current-password"
              :placeholder="t('auth.passwordPlaceholder')"
            >
              <template #prefix><LockOutlined /></template>
            </a-input-password>
          </a-form-item>

          <a-button
            id="login-submit-btn"
            type="primary"
            html-type="submit"
            size="large"
            block
            :loading="submitting"
          >
            <template #icon><LoginOutlined /></template>
            {{ submitting ? t('auth.signingIn') : t('auth.signIn') }}
          </a-button>
        </a-form>

        <a-collapse v-model:activeKey="activeDemoPanel" ghost class="demo-collapse">
          <a-collapse-panel key="demo">
            <template #header>
              <span class="demo-header">
                <UserSwitchOutlined />
                <span>{{ t('auth.demoAccountsTitle') }}</span>
              </span>
            </template>

            <p class="demo-hint">{{ t('auth.demoAccountsHint') }}</p>
            <div class="demo-accounts-list">
              <button
                v-for="account in DEMO_ACCOUNTS"
                :key="account.email"
                type="button"
                class="demo-account-item"
                :class="{ selected: formState.email === account.email }"
                @click="fillDemoAccount(account)"
              >
                <div class="demo-account-main">
                  <span class="demo-email mono-text">{{ account.email }}</span>
                  <span class="demo-desc">
                    {{ appStore.locale === 'zh-CN' ? account.labelZh : account.labelEn }}
                  </span>
                </div>
                <a-tag :color="account.tagColor" class="demo-tag mono-text">
                  {{ account.scopeBadge }}
                </a-tag>
              </button>
            </div>
          </a-collapse-panel>
        </a-collapse>
      </div>
    </div>
  </div>
</template>

<style scoped>
.login-page {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  background-color: var(--bg-canvas);
}

.login-topbar {
  height: var(--header-height);
  padding: 0 24px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-bottom: 1px solid var(--border-subtle);
  background-color: var(--bg-header);
}

.brand-cluster {
  display: flex;
  align-items: center;
  gap: 10px;
}

.brand-mark {
  width: 32px;
  height: 32px;
  border-radius: 7px;
  background-color: var(--accent-primary);
  color: #ffffff;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.brand-title {
  font-size: 14px;
  font-weight: 700;
  color: var(--text-primary);
}

.brand-subtitle {
  font-size: 11px;
  color: var(--text-muted);
}

.login-topbar-controls {
  display: flex;
  align-items: center;
  gap: 8px;
}

.segmented-switch {
  display: inline-flex;
  align-items: center;
  padding: 2px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
}

.switch-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  border: none;
  background: transparent;
  color: var(--text-secondary);
  font-size: 12px;
  padding: 2px 8px;
  border-radius: 4px;
  cursor: pointer;
}

.switch-btn.active {
  background-color: var(--bg-surface);
  color: var(--accent-primary);
  font-weight: 600;
}

.theme-toggle-btn {
  height: 26px;
  padding: 0 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-primary);
  font-size: 12px;
  cursor: pointer;
}

.login-center {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px 16px;
}

.login-card {
  width: 100%;
  max-width: 480px;
  padding: 24px 26px;
}

.login-card-header {
  margin-bottom: 18px;
}

.phase-tag {
  margin-bottom: 8px;
  font-size: 11px;
  font-weight: 600;
}

.login-title {
  margin: 0;
  font-size: 20px;
  font-weight: 700;
  color: var(--text-primary);
}

.login-subtitle {
  margin: 4px 0 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.login-error-alert {
  margin-bottom: 16px;
}

.demo-collapse {
  margin-top: 16px;
  border-top: 1px solid var(--border-subtle);
  padding-top: 8px;
}

.demo-collapse :deep(.ant-collapse-header) {
  padding: 6px 0 !important;
}

.demo-collapse :deep(.ant-collapse-content-box) {
  padding: 4px 0 0 !important;
}

.demo-header {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 600;
  color: var(--text-secondary);
}

.demo-hint {
  margin: 0 0 8px;
  font-size: 11px;
  color: var(--text-muted);
}

.demo-accounts-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.demo-account-item {
  width: 100%;
  padding: 7px 10px;
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-sm);
  background-color: var(--bg-surface-subtle);
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  text-align: left;
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease;
}

.demo-account-item:hover,
.demo-account-item.selected {
  border-color: var(--accent-primary);
  background-color: var(--accent-primary-soft);
}

.demo-account-main {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.demo-email {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.demo-desc {
  font-size: 11px;
  color: var(--text-secondary);
}

.demo-tag {
  margin: 0;
  font-size: 10px;
  flex-shrink: 0;
}
</style>
