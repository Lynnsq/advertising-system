import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import i18n from '@/i18n';
import WorkbenchLayout from '@/layouts/WorkbenchLayout.vue';
import {
  getFirstAccessiblePath,
  normalizeAbsoluteRoutePath,
  PROTECTED_ROUTE_PERMISSIONS,
} from '@/router/dynamicRoutes';
import { bindAuthRouter, useAuthStore } from '@/stores/auth';
import HealthView from '@/views/HealthView.vue';
import LoginView from '@/views/auth/LoginView.vue';
import ForbiddenView from '@/views/errors/ForbiddenView.vue';

const routes: RouteRecordRaw[] = [
  {
    path: '/login',
    name: 'login',
    component: LoginView,
    meta: {
      public: true,
      i18nKey: 'auth.loginTitle',
      title: 'Sign In',
    },
  },
  {
    path: '/403',
    name: 'forbidden',
    component: ForbiddenView,
    meta: {
      i18nKey: 'errors.forbiddenTitle',
      title: '403 Forbidden',
    },
  },
  {
    path: '/',
    name: 'workbench',
    component: WorkbenchLayout,
    children: [
      {
        path: 'overview',
        name: 'overview-redirect',
        redirect: '/dashboard',
      },
      {
        path: 'health',
        name: 'health-fallback',
        component: HealthView,
        meta: {
          i18nKey: 'menu.health',
          title: 'System Health',
        },
      },
    ],
  },
  {
    path: '/:pathMatch(.*)*',
    name: 'not-found',
    component: ForbiddenView,
    meta: {
      title: 'Not Found',
    },
  },
];

export const router = createRouter({
  history: createWebHistory(),
  routes,
});

bindAuthRouter(router);

router.beforeEach(async (to) => {
  const authStore = useAuthStore();

  if (!authStore.token) {
    if (to.name === 'login') {
      return true;
    }
    return {
      name: 'login',
      query: to.fullPath && to.fullPath !== '/' ? { redirect: to.fullPath } : undefined,
    };
  }

  if (!authStore.initialized) {
    try {
      await authStore.fetchMe(router);
    } catch {
      authStore.clearSession(router);
      return {
        name: 'login',
        query:
          to.name !== 'login' && to.fullPath && to.fullPath !== '/'
            ? { redirect: to.fullPath }
            : undefined,
      };
    }

    if (to.name === 'login' || to.path === '/') {
      return getFirstAccessiblePath(authStore.menus);
    }

    return { path: to.fullPath, replace: true };
  }

  if (to.name === 'login' || to.path === '/') {
    return getFirstAccessiblePath(authStore.menus);
  }

  if (to.name === 'not-found') {
    const normalizedPath = normalizeAbsoluteRoutePath(to.path);
    if (normalizedPath && normalizedPath in PROTECTED_ROUTE_PERMISSIONS) {
      const requiredPerm = PROTECTED_ROUTE_PERMISSIONS[normalizedPath];
      if (!authStore.hasPermission(requiredPerm)) {
        return {
          name: 'forbidden',
          query: { from: to.path },
        };
      }
    }
    return getFirstAccessiblePath(authStore.menus);
  }

  const requiredPermission = to.meta.permission as string | string[] | undefined;
  if (requiredPermission && !authStore.hasPermission(requiredPermission)) {
    return {
      name: 'forbidden',
      query: { from: to.path },
    };
  }

  return true;
});

router.afterEach((to) => {
  const brandName = String(i18n.global.t('app.brandName'));
  const i18nKey = typeof to.meta.i18nKey === 'string' ? to.meta.i18nKey : null;
  if (i18nKey && i18n.global.te(i18nKey)) {
    document.title = `${String(i18n.global.t(i18nKey))} · ${brandName}`;
    return;
  }
  if (typeof to.meta.title === 'string' && to.meta.title.trim() !== '') {
    document.title = `${to.meta.title} · ${brandName}`;
    return;
  }
  document.title = brandName;
});

export default router;
