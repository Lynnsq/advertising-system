import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { dayjs, isValidTimezone, type TimezoneId } from '@/utils/dayjs';

export type AppLocale = 'zh-CN' | 'en-US';
export type AppTheme = 'light' | 'dark';

export const APP_STORAGE_KEYS = {
  locale: 'adops.locale',
  theme: 'adops.theme',
  timezone: 'adops.timezone',
} as const;

function readStorage(key: string): string | null {
  try {
    return window.localStorage.getItem(key);
  } catch {
    return null;
  }
}

function writeStorage(key: string, value: string): void {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    // Ignore storage failures in restricted browser environments
  }
}

export function getInitialLocale(): AppLocale {
  const stored = readStorage(APP_STORAGE_KEYS.locale);
  if (stored === 'zh-CN' || stored === 'en-US') {
    return stored;
  }
  return 'zh-CN';
}

function getInitialTheme(): AppTheme {
  const stored = readStorage(APP_STORAGE_KEYS.theme);
  if (stored === 'light' || stored === 'dark') {
    return stored;
  }
  return 'light';
}

function getInitialTimezone(): TimezoneId {
  const stored = readStorage(APP_STORAGE_KEYS.timezone);
  if (isValidTimezone(stored)) {
    return stored;
  }
  return 'America/Los_Angeles';
}

export const useAppStore = defineStore('app', () => {
  const locale = ref<AppLocale>(getInitialLocale());
  const theme = ref<AppTheme>(getInitialTheme());
  const timezone = ref<TimezoneId>(getInitialTimezone());

  const isDark = computed(() => theme.value === 'dark');

  function syncThemeToDom(nextTheme: AppTheme): void {
    if (typeof document !== 'undefined') {
      document.documentElement.dataset.theme = nextTheme;
      document.documentElement.style.colorScheme = nextTheme;
    }
  }

  function syncLocaleToEnv(nextLocale: AppLocale): void {
    dayjs.locale(nextLocale === 'zh-CN' ? 'zh-cn' : 'en');
    if (typeof document !== 'undefined') {
      document.documentElement.lang = nextLocale;
    }
  }

  function syncPreferences(): void {
    syncThemeToDom(theme.value);
    syncLocaleToEnv(locale.value);
  }

  function setLocale(nextLocale: AppLocale): void {
    locale.value = nextLocale;
    writeStorage(APP_STORAGE_KEYS.locale, nextLocale);
    syncLocaleToEnv(nextLocale);
  }

  function toggleLocale(): void {
    setLocale(locale.value === 'zh-CN' ? 'en-US' : 'zh-CN');
  }

  function setTheme(nextTheme: AppTheme): void {
    theme.value = nextTheme;
    writeStorage(APP_STORAGE_KEYS.theme, nextTheme);
    syncThemeToDom(nextTheme);
  }

  function toggleTheme(): void {
    setTheme(theme.value === 'light' ? 'dark' : 'light');
  }

  function setTimezone(nextTimezone: TimezoneId): void {
    if (!isValidTimezone(nextTimezone)) {
      return;
    }
    timezone.value = nextTimezone;
    writeStorage(APP_STORAGE_KEYS.timezone, nextTimezone);
  }

  // Ensure DOM dataset.theme and dayjs.locale are immediately synced on store instantiation
  syncPreferences();

  return {
    locale,
    theme,
    timezone,
    isDark,
    syncPreferences,
    setLocale,
    toggleLocale,
    setTheme,
    toggleTheme,
    setTimezone,
  };
});
