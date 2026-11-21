<script setup lang="ts">
import { reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { NAlert, NButton, NForm, NFormItem, NInput, useMessage } from 'naive-ui';
import { api } from './api';
import Icon from './Icon.vue';
import { session, clearSession } from './session';
import { errorText, formatDate } from './types';

const router = useRouter();
const message = useMessage();
const form = reactive({ currentPassword: '', newPassword: '', confirmPassword: '' });
const busy = ref(false);
const error = ref('');
async function save() {
  error.value = '';
  if (
    !form.currentPassword ||
    form.newPassword.length < 10 ||
    !/[A-Za-z]/.test(form.newPassword) ||
    !/[0-9]/.test(form.newPassword)
  ) {
    error.value = '请填写当前密码，新密码至少 10 位并包含字母和数字。';
    return;
  }
  if (form.newPassword !== form.confirmPassword) {
    error.value = '两次输入的新密码不一致。';
    return;
  }
  busy.value = true;
  try {
    await api('auth/password', { currentPassword: form.currentPassword, newPassword: form.newPassword });
    Object.assign(form, { currentPassword: '', newPassword: '', confirmPassword: '' });
    clearSession();
    message.success('密码已更新，请使用新密码重新登录');
    await router.replace('/login');
  } catch (e) {
    error.value = errorText(e);
  } finally {
    busy.value = false;
    form.currentPassword = '';
  }
}
</script>

<template>
  <div class="page-heading">
    <div>
      <span class="eyebrow">你的专属工作空间</span>
      <h1>个人设置</h1>
      <p>查看账号信息，维护登录安全。</p>
    </div>
  </div>
  <div class="settings-grid">
    <section class="surface settings-profile">
      <span class="profile-initial">
        {{ (session.user?.displayName || session.user?.username || '我').slice(0, 1) }}
      </span>
      <h2>{{ session.user?.displayName }}</h2>
      <span class="soft-label">{{ session.user?.role === 'admin' ? '总管理员' : '子账号' }}</span>
      <dl>
        <div>
          <dt>登录账号</dt>
          <dd>{{ session.user?.username }}</dd>
        </div>
        <div>
          <dt>创建时间</dt>
          <dd>{{ formatDate(session.user?.createdAt) }}</dd>
        </div>
        <div>
          <dt>登录保持</dt>
          <dd>30 天（到期后重新登录）</dd>
        </div>
      </dl>
      <p class="helper-text">
        {{ session.user?.role === 'admin' ? '你可以管理平台全部短链及子账号。' : '你拥有自己创建短链的全部管理权限。' }}
      </p>
    </section>
    <section class="surface password-settings">
      <div class="section-head">
        <h2>修改密码</h2>
        <Icon name="lock" :size="20" />
      </div>
      <p class="muted">修改后将撤销当前及其他设备的登录，需要重新登录。</p>
      <NAlert v-if="error" type="error" :show-icon="false" class="form-alert">{{ error }}</NAlert>
      <NForm>
        <NFormItem label="当前密码">
          <NInput
            v-model:value="form.currentPassword"
            type="password"
            autocomplete="current-password"
            placeholder="输入当前密码"
            :disabled="busy"
          />
        </NFormItem>
        <NFormItem label="新密码">
          <NInput
            v-model:value="form.newPassword"
            type="password"
            show-password-on="click"
            autocomplete="new-password"
            placeholder="至少 10 位，建议混合字母、数字与符号"
            :disabled="busy"
          />
        </NFormItem>
        <NFormItem label="再次输入新密码">
          <NInput
            v-model:value="form.confirmPassword"
            type="password"
            autocomplete="new-password"
            placeholder="再次输入新密码"
            :disabled="busy"
          />
        </NFormItem>
        <NButton type="primary" :loading="busy" @click="save">更新密码</NButton>
      </NForm>
    </section>
  </div>
</template>
