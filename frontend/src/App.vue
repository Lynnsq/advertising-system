<script setup lang="ts">
import { computed, watch } from 'vue';
import { theme as antdTheme } from 'ant-design-vue';
import zhCN from 'ant-design-vue/es/locale/zh_CN';
import enUS from 'ant-design-vue/es/locale/en_US';
import { useI18n } from 'vue-i18n';
import { useAppStore } from '@/stores/app';

const appStore = useAppStore();
const { locale: i18nLocale } = useI18n();

const antdLocale = computed(() => (appStore.locale === 'zh-CN' ? zhCN : enUS));

const antdThemeConfig = computed(() => {
  const dark = appStore.isDark;
  return {
    algorithm: dark ? antdTheme.darkAlgorithm : antdTheme.defaultAlgorithm,
    token: {
      colorPrimary: dark ? '#3b82f6' : '#1677ff',
      borderRadius: 6,
      fontSize: 13,
      colorBgLayout: dark ? '#0b111b' : '#f3f6fa',
      colorBgContainer: dark ? '#111927' : '#ffffff',
      colorBgElevated: dark ? '#162032' : '#ffffff',
      colorBorderSecondary: dark ? '#1f2b3e' : '#e5e9f0',
    },
  };
});

watch(
  () => appStore.locale,
  (nextLocale) => {
    i18nLocale.value = nextLocale;
  },
  { immediate: true },
);

watch(
  () => appStore.theme,
  () => {
    appStore.syncPreferences();
  },
  { immediate: true },
);
</script>

<template>
  <a-config-provider :locale="antdLocale" :theme="antdThemeConfig">
    <RouterView />
  </a-config-provider>
</template>
