<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useMediaQuery } from '@vueuse/core';
import { NButton, NDropdown, NAvatar, useMessage } from 'naive-ui';
import { AdminLayout } from '@sa/materials';
import Icon from './Icon.vue';
import { session, signOut, clearSession } from './session';
import { errorText } from './types';

const route = useRoute();
const router = useRouter();
const message = useMessage();
const mobile = useMediaQuery('(max-width: 760px)');
const collapsed = ref(true);
const items = computed(() => [
  { path: '/links', label: '短链管理', icon: 'link' },
  { path: '/trash', label: '回收站', icon: 'trash' },
  ...(session.user?.role === 'admin'
    ? [
        { path: '/users', label: '子账号管理', icon: 'users' },
        { path: '/logs', label: '操作日志', icon: 'logs' }
      ]
    : []),
  { path: '/settings', label: '个人设置', icon: 'settings' }
]);
async function navigate(path: string) {
  await router.push(path);
  collapsed.value = true;
}
async function accountAction(key: string) {
  if (key === 'settings') {
    await navigate('/settings');
    return;
  }
  try {
    await signOut();
    await router.replace('/login');
  } catch (e) {
    message.error(errorText(e));
  }
}
function unauthorized() {
  clearSession();
  router.replace({ path: '/login', query: { redirect: route.fullPath } });
}
onMounted(() => window.addEventListener('shortlink:unauthorized', unauthorized));
onUnmounted(() => window.removeEventListener('shortlink:unauthorized', unauthorized));
</script>

<template>
  <AdminLayout
    class="workspace"
    mode="vertical"
    scroll-mode="wrapper"
    scroll-wrapper-class="workspace-scroll"
    :is-mobile="mobile"
    :sider-collapse="mobile ? collapsed : false"
    :header-height="76"
    :sider-width="232"
    :sider-collapsed-width="232"
    :tab-visible="false"
    :footer-visible="false"
    :fixed-top="true"
    @update:sider-collapse="collapsed = $event"
  >
    <template #sider>
      <aside class="sider-inner">
        <a class="brand sider-brand" href="/admin/links" @click.prevent="navigate('/links')">
          <span class="brand-mark"><Icon name="link" /></span>
          <div>
            短链工作台
            <small>LINKS CONSOLE</small>
          </div>
        </a>
        <div class="nav-label">工作空间</div>
        <nav class="main-nav">
          <a
            v-for="item in items"
            :key="item.path"
            :href="`/admin${item.path}`"
            :class="{ active: route.path === item.path }"
            @click.prevent="navigate(item.path)"
          >
            <Icon :name="item.icon" />
            <span>{{ item.label }}</span>
          </a>
        </nav>
        <div class="sider-footer">
          <span class="online-dot"></span>
          <span>{{ session.user?.role === 'admin' ? '总管理员' : '成员工作空间' }}</span>
          <small>简洁连接，无限可能。</small>
        </div>
      </aside>
    </template>
    <template #header>
      <header class="workspace-header">
        <div class="breadcrumb">
          <NButton v-if="mobile" text aria-label="打开导航" @click="collapsed = false"><Icon name="menu" /></NButton>
          <span class="breadcrumb-root">工作空间</span>
          <span class="breadcrumb-divider">/</span>
          <strong>{{ route.meta.title }}</strong>
        </div>
        <NDropdown
          trigger="click"
          :options="[
            { label: '个人设置', key: 'settings' },
            { label: '退出登录', key: 'logout' }
          ]"
          @select="accountAction"
        >
          <button class="account-button">
            <NAvatar round :size="32" color="#e7f5f1" style="color: #087f72">
              {{ (session.user?.displayName || session.user?.username || '我').slice(0, 1) }}
            </NAvatar>
            <span>{{ session.user?.displayName || session.user?.username }}</span>
            <svg width="12" height="12" viewBox="0 0 12 12">
              <path d="m3 4.5 3 3 3-3" fill="none" stroke="currentColor" />
            </svg>
          </button>
        </NDropdown>
      </header>
    </template>
    <div class="workspace-content">
      <RouterView @unauthorized="unauthorized" />
      <footer class="content-footer">
        短链工作台
        <span>让每一次分享，触达更多可能。</span>
      </footer>
    </div>
  </AdminLayout>
</template>
