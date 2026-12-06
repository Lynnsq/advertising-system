import { createI18n } from 'vue-i18n';
import { getInitialLocale } from '@/stores/app';
import zhCN from './zh-CN';
import enUS from './en-US';

export type MessageSchema = typeof zhCN;

export const i18n = createI18n({
  legacy: false,
  locale: getInitialLocale(),
  fallbackLocale: 'en-US',
  messages: {
    'zh-CN': zhCN,
    'en-US': enUS,
  },
});

export default i18n;
