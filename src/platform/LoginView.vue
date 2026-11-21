<script setup lang="ts">
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { NButton, NInput, NForm, NFormItem, NAlert } from 'naive-ui';
import Icon from './Icon.vue';
import { signIn } from './session';
import { errorText } from './types';

const route = useRoute();
const router = useRouter();
const username = ref('');
const password = ref('');
const loading = ref(false);
const error = ref('');
async function login() {
  if (!username.value.trim() || !password.value) {
    error.value = '请输入账号和密码。';
    return;
  }
  loading.value = true;
  error.value = '';
  try {
    await signIn(username.value.trim(), password.value);
    password.value = '';
    const redirect = String(route.query.redirect || '/links');
    await router.replace(redirect.startsWith('/') && !redirect.startsWith('//') ? redirect : '/links');
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}
</script>

<template>
  <main class="login-page">
    <div class="login-intro">
      <a class="brand login-brand" href="/admin/">
        <span class="brand-mark"><Icon name="link" :size="24" /></span>
        短链工作台
      </a>
      <div class="intro-copy">
        <span class="eyebrow">让分享，更进一步</span>
        <h1>
          链接很长，
          <br />
          分享可以很简单。
        </h1>
        <p>
          从一个短码开始，把内容送到更多人面前。
          <br />
          统一管理链接、访问数据与高清二维码。
        </p>
        <div class="intro-line">
          <span></span>
          每一次连接，都有迹可循
        </div>
      </div>
      <span class="intro-footer">LINKS, SIMPLIFIED.</span>
    </div>
    <section class="login-side">
      <div class="login-card">
        <span class="eyebrow">你的链接管理空间</span>
        <h2>欢迎回来</h2>
        <p class="muted">登录工作台，管理你的每一次分享。</p>
        <NAlert v-if="error" type="error" :show-icon="false" class="form-alert">{{ error }}</NAlert>
        <NForm @submit.prevent="login">
          <NFormItem label="账号">
            <NInput
              v-model:value="username"
              placeholder="输入登录账号"
              size="large"
              autocomplete="username"
              :disabled="loading"
            />
          </NFormItem>
          <NFormItem label="密码">
            <NInput
              v-model:value="password"
              type="password"
              show-password-on="click"
              placeholder="输入登录密码"
              size="large"
              autocomplete="current-password"
              :disabled="loading"
              @keydown.enter.prevent="login"
            />
          </NFormItem>
          <NButton type="primary" size="large" block :loading="loading" @click="login">
            登录工作台
            <template #icon><Icon name="arrow" /></template>
          </NButton>
        </NForm>
        <p class="login-note">
          <Icon name="lock" :size="14" />
          登录状态保留 30 天，请使用自己的账号
        </p>
      </div>
      <p class="login-bottom">短链工作台 · 安全、有序地管理你的链接</p>
    </section>
  </main>
</template>
