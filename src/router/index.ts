import type { App } from 'vue';
import { createRouter, createWebHistory } from 'vue-router';
import { initializeSession, session } from '@/platform/session';

export const router = createRouter({
  history: createWebHistory('/admin/'),
  routes: [
    {
      path: '/login',
      name: 'platform-login',
      component: () => import('@/platform/LoginView.vue'),
      meta: { public: true, title: '登录' }
    },
    {
      path: '/',
      component: () => import('@/platform/WorkspaceLayout.vue'),
      children: [
        { path: '', redirect: '/links' },
        {
          path: 'links',
          name: 'platform-links',
          component: () => import('@/platform/LinksView.vue'),
          meta: { title: '短链管理' }
        },
        {
          path: 'trash',
          name: 'platform-trash',
          component: () => import('@/platform/LinksView.vue'),
          meta: { title: '回收站' }
        },
        {
          path: 'users',
          name: 'platform-users',
          component: () => import('@/platform/UsersView.vue'),
          meta: { title: '子账号管理', admin: true }
        },
        {
          path: 'logs',
          name: 'platform-logs',
          component: () => import('@/platform/LogsView.vue'),
          meta: { title: '操作日志', admin: true }
        },
        {
          path: 'settings',
          name: 'platform-settings',
          component: () => import('@/platform/SettingsView.vue'),
          meta: { title: '个人设置' }
        }
      ]
    },
    { path: '/:pathMatch(.*)*', redirect: '/links' }
  ],
  scrollBehavior: () => ({ top: 0 })
});
router.beforeEach(async to => {
  await initializeSession();
  if (!to.meta.public && !session.user) return { name: 'platform-login', query: { redirect: to.fullPath } };
  if (to.meta.public && session.user) return '/links';
  if (to.meta.admin && session.user?.role !== 'admin') return '/links';
  document.title = `${String(to.meta.title || '短链管理')} · 短链工作台`;
  return true;
});
export async function setupRouter(app: App) {
  app.use(router);
  await router.isReady();
}
