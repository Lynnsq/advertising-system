import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import FoundationLayout from '@/layouts/FoundationLayout.vue';
import HealthView from '@/views/HealthView.vue';

const routes: RouteRecordRaw[] = [
  {
    path: '/',
    component: FoundationLayout,
    children: [
      {
        path: '',
        name: 'health',
        component: HealthView,
        meta: {
          title: 'AdOps Workbench · Phase 0 Health Diagnostics',
        },
      },
    ],
  },
  {
    path: '/:pathMatch(.*)*',
    redirect: { name: 'health' },
  },
];

export const router = createRouter({
  history: createWebHistory(),
  routes,
});

router.afterEach((to) => {
  if (typeof to.meta.title === 'string') {
    document.title = to.meta.title;
  }
});

export default router;
