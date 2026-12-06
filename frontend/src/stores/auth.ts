import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import type { Router } from 'vue-router';
import {
  fetchMe as apiFetchMe,
  login as apiLogin,
  logout as apiLogout,
  updatePreferences as apiUpdatePreferences,
} from '@/api/auth';
import {
  ApiClientError,
  readStoredTenantId,
  readStoredToken,
  setAuthContextProvider,
  writeStoredTenantId,
  writeStoredToken,
} from '@/api/http';
import {
  getFirstAccessiblePath,
  PROTECTED_ROUTE_PERMISSIONS,
  registerDynamicRoutes,
  resetDynamicRoutes,
} from '@/router/dynamicRoutes';
import { useAppStore, type AppLocale, type AppTheme } from '@/stores/app';
import type {
  AuthSessionPayload,
  LoginResponsePayload,
  MenuNode,
  ResolvedDataScope,
  TenantItem,
  UpdatePreferencesPayload,
  UserProfile,
} from '@/types/phase1';
import type { TimezoneId } from '@/utils/dayjs';

let boundRouter: Router | null = null;

export function bindAuthRouter(router: Router): void {
  boundRouter = router;
}

export const useAuthStore = defineStore('auth', () => {
  const appStore = useAppStore();

  const token = ref<string | null>(readStoredToken());
  const user = ref<UserProfile | null>(null);
  const activeTenant = ref<TenantItem | null>(null);
  const availableTenants = ref<TenantItem[]>([]);
  const roles = ref<string[]>([]);
  const permissions = ref<string[]>([]);
  const menus = ref<MenuNode[]>([]);
  const dataScope = ref<ResolvedDataScope | null>(null);
  const selectedTenantId = ref<number | null>(readStoredTenantId());
  const initialized = ref<boolean>(false);
  const routesRegistered = ref<boolean>(false);
  const switchingTenant = ref<boolean>(false);
  const contextVersion = ref<number>(0);

  let pendingFetchMe: Promise<AuthSessionPayload> | null = null;

  const isAuthenticated = computed(() => Boolean(token.value));
  const isPlatformAdmin = computed(() => Boolean(user.value?.is_platform_admin));
  const permissionSet = computed(() => new Set(permissions.value));
  const effectiveTenantId = computed(
    () => activeTenant.value?.id ?? selectedTenantId.value ?? user.value?.tenant_id ?? null,
  );

  setAuthContextProvider(() => ({
    token: token.value,
    selectedTenantId: selectedTenantId.value,
    isPlatformAdmin: Boolean(user.value?.is_platform_admin),
    hasUser: user.value !== null,
  }));

  function syncRoutes(routerInstance: Router | null = boundRouter): void {
    if (!routerInstance) {
      return;
    }
    registerDynamicRoutes(routerInstance, menus.value);
    routesRegistered.value = true;
  }

  function applySessionPayload(
    payload: AuthSessionPayload,
    routerInstance: Router | null = boundRouter,
  ): void {
    user.value = payload.user;
    activeTenant.value = payload.active_tenant ?? null;
    availableTenants.value = payload.available_tenants ?? [];
    roles.value = payload.roles ?? [];
    permissions.value = payload.permissions ?? [];
    menus.value = payload.menus ?? [];
    dataScope.value = payload.data_scope ?? null;

    if (payload.user.is_platform_admin) {
      const nextTenantId = payload.active_tenant?.id ?? null;
      selectedTenantId.value = nextTenantId;
      writeStoredTenantId(nextTenantId);
    } else {
      selectedTenantId.value = null;
      writeStoredTenantId(null);
    }

    appStore.applyUserPreferences({
      locale: payload.user.locale,
      theme: payload.user.theme,
      timezone: payload.user.timezone,
    });

    syncRoutes(routerInstance);
    initialized.value = true;
  }

  function clearSession(routerInstance: Router | null = boundRouter): void {
    token.value = null;
    user.value = null;
    activeTenant.value = null;
    availableTenants.value = [];
    roles.value = [];
    permissions.value = [];
    menus.value = [];
    dataScope.value = null;
    selectedTenantId.value = null;
    initialized.value = false;
    routesRegistered.value = false;
    pendingFetchMe = null;

    writeStoredToken(null);
    writeStoredTenantId(null);

    if (routerInstance) {
      resetDynamicRoutes(routerInstance);
    }
  }

  async function login(email: string, password: string): Promise<LoginResponsePayload> {
    selectedTenantId.value = null;
    writeStoredTenantId(null);

    const payload = await apiLogin({ email, password });
    token.value = payload.token;
    writeStoredToken(payload.token);
    applySessionPayload(payload);
    contextVersion.value += 1;

    return payload;
  }

  async function fetchMe(routerInstance: Router | null = boundRouter): Promise<AuthSessionPayload> {
    if (pendingFetchMe) {
      return pendingFetchMe;
    }

    pendingFetchMe = (async () => {
      try {
        const payload = await apiFetchMe();
        applySessionPayload(payload, routerInstance);
        return payload;
      } catch (err: unknown) {
        if (
          err instanceof ApiClientError &&
          (err.status === 403 || err.status === 404) &&
          user.value === null &&
          selectedTenantId.value !== null
        ) {
          // Recover from stale X-Tenant-Id persisted from a previous session
          selectedTenantId.value = null;
          writeStoredTenantId(null);
          const retryPayload = await apiFetchMe();
          applySessionPayload(retryPayload, routerInstance);
          return retryPayload;
        }
        throw err;
      } finally {
        pendingFetchMe = null;
      }
    })();

    return pendingFetchMe;
  }

  async function logout(skipApi = false): Promise<void> {
    try {
      if (!skipApi && token.value) {
        await apiLogout();
      }
    } catch {
      // Clear local session regardless of server-side token revocation result
    } finally {
      clearSession();
    }
  }

  function hasPermission(
    perm: string | string[] | undefined | null,
    requireAll = false,
  ): boolean {
    if (!perm) {
      return true;
    }
    if (user.value?.is_platform_admin) {
      return true;
    }
    const list = Array.isArray(perm) ? perm.filter(Boolean) : [perm];
    if (list.length === 0) {
      return true;
    }
    if (requireAll) {
      return list.every((item) => permissionSet.value.has(item));
    }
    return list.some((item) => permissionSet.value.has(item));
  }

  async function switchTenant(
    tenantId: number | null,
    routerInstance: Router | null = boundRouter,
  ): Promise<void> {
    if (!user.value?.is_platform_admin) {
      return;
    }

    const previousTenantId = selectedTenantId.value;
    switchingTenant.value = true;
    selectedTenantId.value = tenantId;
    writeStoredTenantId(tenantId);

    try {
      await fetchMe(routerInstance);
      contextVersion.value += 1;

      if (routerInstance) {
        const currentRoute = routerInstance.currentRoute.value;
        const currentPath = currentRoute.path;
        const resolved = routerInstance.resolve(currentPath);
        const requiredPerm =
          (typeof resolved.meta.permission === 'string' ? resolved.meta.permission : undefined) ??
          PROTECTED_ROUTE_PERMISSIONS[currentPath];

        if (
          currentRoute.name === 'forbidden' ||
          resolved.name === 'not-found' ||
          (requiredPerm && !hasPermission(requiredPerm))
        ) {
          await routerInstance.replace(getFirstAccessiblePath(menus.value));
        }
      }
    } catch (err: unknown) {
      selectedTenantId.value = previousTenantId;
      writeStoredTenantId(previousTenantId);
      throw err;
    } finally {
      switchingTenant.value = false;
    }
  }

  async function updatePreferences(prefs: {
    locale?: AppLocale;
    theme?: AppTheme;
    timezone?: TimezoneId;
  }): Promise<UserProfile | null> {
    appStore.applyUserPreferences(prefs);

    if (!token.value) {
      return user.value;
    }

    const payload: UpdatePreferencesPayload = {};
    if (prefs.locale) {
      payload.locale = prefs.locale;
    }
    if (prefs.theme) {
      payload.theme = prefs.theme;
    }
    if (prefs.timezone) {
      payload.timezone = prefs.timezone;
    }

    const updated = await apiUpdatePreferences(payload);
    user.value = {
      ...(user.value ?? ({} as UserProfile)),
      ...updated,
    };
    appStore.applyUserPreferences({
      locale: updated.locale,
      theme: updated.theme,
      timezone: updated.timezone,
    });
    return user.value;
  }

  return {
    token,
    user,
    activeTenant,
    availableTenants,
    roles,
    permissions,
    menus,
    dataScope,
    selectedTenantId,
    initialized,
    routesRegistered,
    switchingTenant,
    contextVersion,
    isAuthenticated,
    isPlatformAdmin,
    effectiveTenantId,
    login,
    logout,
    fetchMe,
    switchTenant,
    updatePreferences,
    hasPermission,
    clearSession,
    syncRoutes,
  };
});
