<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { ClockCircleOutlined, GlobalOutlined } from '@ant-design/icons-vue';
import { useAppStore } from '@/stores/app';
import { TIMEZONE_OPTIONS, type TimezoneId } from '@/utils/dayjs';

const { t } = useI18n();
const appStore = useAppStore();

const timezoneSelectOptions = computed(() =>
  TIMEZONE_OPTIONS.map((item) => ({
    value: item.value,
    label: appStore.locale === 'zh-CN' ? item.labelZh : item.labelEn,
  })),
);

function handleTimezoneChange(value: unknown): void {
  if (typeof value === 'string') {
    appStore.setTimezone(value as TimezoneId);
  }
}
</script>

<template>
  <div class="foundation-shell">
    <header class="foundation-header">
      <div class="header-inner">
        <div class="brand-cluster">
          <div class="brand-mark" aria-hidden="true">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
              <rect x="2" y="12" width="4.5" height="9" rx="1.2" fill="currentColor" opacity="0.7" />
              <rect x="9.75" y="4" width="4.5" height="17" rx="1.2" fill="currentColor" />
              <rect x="17.5" y="8" width="4.5" height="13" rx="1.2" fill="currentColor" opacity="0.85" />
            </svg>
          </div>
          <div class="brand-text">
            <div class="brand-title-row">
              <span class="brand-title">{{ t('app.brandName') }}</span>
              <a-tag color="blue" class="phase-tag">{{ t('app.phaseTag') }}</a-tag>
            </div>
            <span class="brand-subtitle">{{ t('app.brandSubtitle') }}</span>
          </div>
        </div>

        <div class="header-controls">
          <div class="control-group">
            <span class="control-label">
              <ClockCircleOutlined />
              <span class="control-label-text">{{ t('controls.timezoneLabel') }}</span>
            </span>
            <a-select
              id="timezone-selector"
              :value="appStore.timezone"
              :options="timezoneSelectOptions"
              size="small"
              class="timezone-select"
              :aria-label="t('controls.timezoneLabel')"
              @change="handleTimezoneChange"
            />
          </div>

          <div class="control-divider" />

          <div class="segmented-switch" role="group" :aria-label="t('controls.languageLabel')">
            <button
              id="lang-zh-btn"
              type="button"
              class="switch-btn"
              :class="{ active: appStore.locale === 'zh-CN' }"
              @click="appStore.setLocale('zh-CN')"
            >
              <GlobalOutlined class="btn-icon" />
              <span>{{ t('controls.zhLabel') }}</span>
            </button>
            <button
              id="lang-en-btn"
              type="button"
              class="switch-btn"
              :class="{ active: appStore.locale === 'en-US' }"
              @click="appStore.setLocale('en-US')"
            >
              <span>{{ t('controls.enLabel') }}</span>
            </button>
          </div>

          <button
            id="theme-toggle-btn"
            type="button"
            class="theme-toggle-btn"
            :aria-label="t('controls.themeLabel')"
            @click="appStore.toggleTheme()"
          >
            <svg
              v-if="appStore.isDark"
              class="theme-svg"
              width="14"
              height="14"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <circle cx="12" cy="12" r="4" />
              <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" />
            </svg>
            <svg
              v-else
              class="theme-svg"
              width="14"
              height="14"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z" />
            </svg>
            <span>{{ appStore.isDark ? t('controls.themeDark') : t('controls.themeLight') }}</span>
          </button>
        </div>
      </div>
    </header>

    <main class="foundation-main">
      <div class="main-inner">
        <RouterView />
      </div>
    </main>

    <footer class="foundation-footer">
      <div class="footer-inner">
        <span>{{ t('app.footerLeft') }}</span>
        <span class="mono-text">{{ t('app.footerRight') }}</span>
      </div>
    </footer>
  </div>
</template>

<style scoped>
.foundation-shell {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  background-color: var(--bg-canvas);
}

.foundation-header {
  position: sticky;
  top: 0;
  z-index: 50;
  height: var(--header-height);
  background-color: var(--bg-header);
  backdrop-filter: blur(10px);
  border-bottom: 1px solid var(--border-subtle);
}

.header-inner {
  max-width: 1440px;
  height: 100%;
  margin: 0 auto;
  padding: 0 20px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.brand-cluster {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}

.brand-mark {
  width: 34px;
  height: 34px;
  border-radius: 8px;
  background-color: var(--accent-primary);
  color: #ffffff;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.brand-text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.brand-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.brand-title {
  font-size: 14px;
  font-weight: 700;
  color: var(--text-primary);
  letter-spacing: -0.01em;
  white-space: nowrap;
}

.phase-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
  font-weight: 600;
}

.brand-subtitle {
  font-size: 11px;
  color: var(--text-muted);
  white-space: nowrap;
}

.header-controls {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.control-group {
  display: flex;
  align-items: center;
  gap: 6px;
}

.control-label {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 12px;
  color: var(--text-secondary);
}

.timezone-select {
  width: 230px;
}

.control-divider {
  width: 1px;
  height: 18px;
  background-color: var(--border-subtle);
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
  font-weight: 500;
  padding: 3px 9px;
  border-radius: 4px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.switch-btn:hover {
  color: var(--text-primary);
}

.switch-btn.active {
  background-color: var(--bg-surface);
  color: var(--accent-primary);
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
  font-weight: 600;
}

.theme-toggle-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 28px;
  padding: 0 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  color: var(--text-primary);
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
  transition: all 0.15s ease;
}

.theme-toggle-btn:hover {
  border-color: var(--accent-primary);
  color: var(--accent-primary);
}

.theme-svg {
  flex-shrink: 0;
}

.foundation-main {
  flex: 1;
  padding: 20px;
}

.main-inner {
  max-width: 1440px;
  margin: 0 auto;
}

.foundation-footer {
  border-top: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  padding: 10px 20px;
}

.footer-inner {
  max-width: 1440px;
  margin: 0 auto;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  font-size: 11px;
  color: var(--text-muted);
}

@media (max-width: 900px) {
  .foundation-header {
    height: auto;
    padding: 8px 0;
  }

  .header-inner {
    flex-direction: column;
    align-items: flex-start;
  }

  .control-label-text,
  .control-divider {
    display: none;
  }

  .timezone-select {
    width: 190px;
  }
}
</style>
