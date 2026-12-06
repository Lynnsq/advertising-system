import { createApp } from 'vue';
import { createPinia } from 'pinia';
import Antd from 'ant-design-vue';
import 'ant-design-vue/dist/reset.css';
import '@/styles/theme.css';

import App from './App.vue';
import router from './router';
import i18n from './i18n';
import { setUnauthorizedHandler } from './api/http';
import permissionDirective from './directives/permission';
import { useAuthStore } from './stores/auth';

const app = createApp(App);
const pinia = createPinia();

app.use(pinia);
app.use(router);
app.use(i18n);
app.use(Antd);
app.directive('permission', permissionDirective);

const authStore = useAuthStore(pinia);
setUnauthorizedHandler(async () => {
  authStore.clearSession(router);
  const current = router.currentRoute.value;
  if (current.name !== 'login') {
    await router.replace({
      name: 'login',
      query:
        current.fullPath && current.fullPath !== '/' && current.fullPath !== '/login'
          ? { redirect: current.fullPath }
          : undefined,
    });
  }
});

app.mount('#app');
