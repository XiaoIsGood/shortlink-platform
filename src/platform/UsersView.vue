<script setup lang="ts">
import { h, onMounted, reactive, ref } from 'vue';
import { useMediaQuery } from '@vueuse/core';
import {
  NAlert,
  NButton,
  NDataTable,
  NDrawer,
  NDrawerContent,
  NForm,
  NFormItem,
  NInput,
  NModal,
  NPagination,
  NSwitch,
  NTag,
  useDialog,
  useMessage
} from 'naive-ui';
import type { DataTableColumns } from 'naive-ui';
import { api, ApiError } from './api';
import Icon from './Icon.vue';
import { session } from './session';
import { errorText, formatDate } from './types';
import type { PlatformUser } from './types';

const emit = defineEmits<{ unauthorized: [] }>();
const mobile = useMediaQuery('(max-width: 760px)');
const message = useMessage();
const dialog = useDialog();
const items = ref<PlatformUser[]>([]);
const total = ref(0);
const page = ref(1);
const searchText = ref('');
const loading = ref(false);
const error = ref('');
async function load() {
  loading.value = true;
  error.value = '';
  try {
    const result = await api<{ items: PlatformUser[]; total: number }>('users/list', {
      page: page.value,
      pageSize: 15,
      search: searchText.value
    });
    items.value = result.items;
    total.value = result.total;
  } catch (e) {
    error.value = errorText(e);
    if (e instanceof ApiError && e.status === 401) emit('unauthorized');
  } finally {
    loading.value = false;
  }
}
const formOpen = ref(false);
const saving = ref(false);
const formError = ref('');
const editing = ref<PlatformUser | null>(null);
const form = reactive({ username: '', displayName: '', password: '', enabled: true });
function open(user?: PlatformUser) {
  editing.value = user || null;
  formError.value = '';
  Object.assign(form, {
    username: user?.username || '',
    displayName: user?.displayName || '',
    password: '',
    enabled: user?.enabled ?? true
  });
  formOpen.value = true;
}
async function save() {
  formError.value = '';
  if (!editing.value && !/^[A-Za-z][A-Za-z0-9_.-]{2,31}$/.test(form.username)) {
    formError.value = '账号以字母开头，使用 3–32 位字母、数字、点、下划线或短横线。';
    return;
  }
  if (!form.displayName.trim()) {
    formError.value = '请填写显示名称。';
    return;
  }
  if (
    !editing.value &&
    (form.password.length < 10 || !/[A-Za-z]/.test(form.password) || !/[0-9]/.test(form.password))
  ) {
    formError.value = '初始密码至少 10 位，并包含字母和数字。';
    return;
  }
  saving.value = true;
  try {
    await api(
      editing.value ? 'users/update' : 'users/create',
      editing.value
        ? { id: editing.value.id, displayName: form.displayName.trim(), enabled: form.enabled }
        : { username: form.username.toLowerCase(), displayName: form.displayName.trim(), password: form.password }
    );
    form.password = '';
    formOpen.value = false;
    message.success(editing.value ? '账号信息已更新' : '子账号已创建');
    await load();
  } catch (e) {
    formError.value = errorText(e);
  } finally {
    saving.value = false;
  }
}
async function toggle(user: PlatformUser) {
  if (user.role === 'admin') return;
  dialog.warning({
    title: user.enabled ? '禁用子账号' : '启用子账号',
    content: user.enabled
      ? `禁用「${user.displayName}」后，其登录会话立即失效；已创建的短链继续运行。`
      : `启用后「${user.displayName}」可以重新登录。`,
    positiveText: user.enabled ? '确认禁用' : '确认启用',
    negativeText: '取消',
    onPositiveClick: async () => {
      try {
        await api('users/update', { id: user.id, displayName: user.displayName, enabled: !user.enabled });
        message.success(user.enabled ? '已禁用账号' : '已启用账号');
        await load();
      } catch (e) {
        message.error(errorText(e));
      }
    }
  });
}
const resetOpen = ref(false);
const resetUser = ref<PlatformUser | null>(null);
const newPassword = ref('');
const resetError = ref('');
const resetting = ref(false);
function openReset(user: PlatformUser) {
  resetUser.value = user;
  newPassword.value = '';
  resetError.value = '';
  resetOpen.value = true;
}
async function resetPassword() {
  if (
    !resetUser.value ||
    newPassword.value.length < 10 ||
    !/[A-Za-z]/.test(newPassword.value) ||
    !/[0-9]/.test(newPassword.value)
  ) {
    resetError.value = '新密码至少 10 位，并包含字母和数字。';
    return;
  }
  resetting.value = true;
  try {
    await api('users/reset-password', { id: resetUser.value.id, password: newPassword.value });
    resetOpen.value = false;
    message.success('密码已重置，该账号的旧登录会话已撤销');
  } catch (e) {
    resetError.value = errorText(e);
  } finally {
    resetting.value = false;
    newPassword.value = '';
  }
}
const columns: DataTableColumns<PlatformUser> = [
  {
    title: '账号',
    key: 'username',
    minWidth: 200,
    render: user =>
      h('div', { class: 'user-cell' }, [
        h('span', { class: 'user-initial' }, (user.displayName || user.username).slice(0, 1)),
        h('div', [h('strong', user.displayName), h('small', user.username)])
      ])
  },
  { title: '角色', key: 'role', width: 115, render: user => (user.role === 'admin' ? '总管理员' : '子账号') },
  {
    title: '状态',
    key: 'enabled',
    width: 100,
    render: user =>
      h(
        NTag,
        { type: user.enabled ? 'success' : 'default', bordered: false, round: true, size: 'small' },
        { default: () => (user.enabled ? '正常' : '已禁用') }
      )
  },
  { title: '创建时间', key: 'createdAt', width: 150, render: user => formatDate(user.createdAt) },
  {
    title: '操作',
    key: 'actions',
    width: 250,
    render: user =>
      user.role === 'admin'
        ? h('span', { class: 'table-muted' }, user.id === session.user?.id ? '在个人设置中管理' : '总管理员')
        : h('div', { class: 'inline-actions' }, [
            h(NButton, { text: true, type: 'primary', onClick: () => open(user) }, { default: () => '编辑' }),
            ...(user.role === 'member'
              ? [
                  h(NButton, { text: true, onClick: () => openReset(user) }, { default: () => '重置密码' }),
                  h(
                    NButton,
                    { text: true, type: user.enabled ? 'error' : 'primary', onClick: () => toggle(user) },
                    { default: () => (user.enabled ? '禁用' : '启用') }
                  )
                ]
              : [])
          ])
  }
];
onMounted(load);
</script>

<template>
  <div class="page-heading">
    <div>
      <span class="eyebrow">每位成员，都有自己的空间</span>
      <h1>子账号管理</h1>
      <p>分配独立账号，成员可完整管理自己创建的短链。</p>
    </div>
    <NButton type="primary" size="large" @click="open()">
      <template #icon><Icon name="plus" :size="18" /></template>
      新增子账号
    </NButton>
  </div>
  <div class="info-banner">
    <Icon name="users" :size="21" />
    <div>
      <strong>清晰的归属，独立的权限</strong>
      <p>子账号之间的数据相互隔离。禁用账号只限制登录，不会自动停用其短链。</p>
    </div>
  </div>
  <section class="list-panel">
    <div class="list-panel-title">
      <h2>
        平台账号
        <span>{{ total }}</span>
      </h2>
    </div>
    <div class="filter-row">
      <NInput
        v-model:value="searchText"
        placeholder="搜索账号或显示名称"
        clearable
        class="search-input"
        @keydown.enter="
          page = 1;
          load();
        "
      >
        <template #prefix><Icon name="search" :size="16" /></template>
      </NInput>
      <NButton
        @click="
          page = 1;
          load();
        "
      >
        搜索
      </NButton>
    </div>
    <NAlert v-if="error" type="error" class="list-error">{{ error }}</NAlert>
    <NDataTable v-if="!mobile" :columns="columns" :data="items" :loading="loading" :bordered="false" :scroll-x="850" />
    <div v-else class="mobile-links">
      <article v-for="user in items" :key="user.id" class="mobile-link-card">
        <div class="mobile-link-top">
          <div class="user-cell">
            <span class="user-initial">{{ (user.displayName || user.username).slice(0, 1) }}</span>
            <div>
              <strong>{{ user.displayName }}</strong>
              <small>{{ user.username }}</small>
            </div>
          </div>
          <NTag :type="user.enabled ? 'success' : 'default'" :bordered="false" size="small">
            {{ user.enabled ? '正常' : '已禁用' }}
          </NTag>
        </div>
        <p class="helper-text">
          {{ user.role === 'admin' ? '总管理员' : '子账号' }} · 创建于 {{ formatDate(user.createdAt) }}
        </p>
        <div class="inline-actions">
          <NButton v-if="user.role === 'member'" size="small" @click="open(user)">编辑</NButton>
          <NButton v-if="user.role === 'member'" size="small" @click="openReset(user)">重置密码</NButton>
          <NButton
            v-if="user.role === 'member'"
            size="small"
            :type="user.enabled ? 'error' : 'primary'"
            secondary
            @click="toggle(user)"
          >
            {{ user.enabled ? '禁用' : '启用' }}
          </NButton>
        </div>
      </article>
    </div>
    <div class="pagination-row">
      <span>共 {{ total }} 个账号</span>
      <NPagination
        v-model:page="page"
        :page-size="15"
        :item-count="total"
        :page-slot="mobile ? 3 : 7"
        @update:page="load"
      />
    </div>
  </section>
  <NDrawer
    v-model:show="formOpen"
    :width="mobile ? '100%' : 460"
    :mask-closable="!saving"
    :close-on-esc="!saving"
    @after-leave="form.password = ''"
  >
    <NDrawerContent :title="editing ? '编辑账号' : '新增子账号'" closable>
      <p class="drawer-intro">
        {{ editing ? '账号名称保持不变，可更新显示名称和状态。' : '创建后，成员可通过独立账号登录并管理自己的短链。' }}
      </p>
      <NAlert v-if="formError" type="error" :show-icon="false" class="form-alert">{{ formError }}</NAlert>
      <NForm>
        <NFormItem label="登录账号" required>
          <NInput
            v-model:value="form.username"
            :disabled="!!editing || saving"
            placeholder="3–32 位字母、数字或 _ . -"
            autocomplete="off"
          />
        </NFormItem>
        <NFormItem label="显示名称" required>
          <NInput v-model:value="form.displayName" :disabled="saving" placeholder="例如：品牌运营" maxlength="80" />
        </NFormItem>
        <NFormItem v-if="!editing" label="初始密码" required>
          <NInput
            v-model:value="form.password"
            :disabled="saving"
            type="password"
            show-password-on="click"
            autocomplete="new-password"
            placeholder="至少 10 位，建议混合字符"
          />
        </NFormItem>
        <NFormItem v-if="editing?.role === 'member'" label="账号状态">
          <NSwitch v-model:value="form.enabled" :disabled="saving" />
          <span class="switch-text">{{ form.enabled ? '正常，可登录' : '禁用，撤销现有登录' }}</span>
        </NFormItem>
      </NForm>
      <template #footer>
        <NButton :disabled="saving" @click="formOpen = false">取消</NButton>
        <NButton type="primary" :loading="saving" @click="save">{{ editing ? '保存修改' : '创建子账号' }}</NButton>
      </template>
    </NDrawerContent>
  </NDrawer>
  <NModal
    v-model:show="resetOpen"
    preset="card"
    title="重置子账号密码"
    class="password-modal"
    :mask-closable="!resetting"
    @after-leave="newPassword = ''"
  >
    <p class="muted">为「{{ resetUser?.displayName }}」设置新密码后，该账号的旧会话会立即失效。</p>
    <NAlert v-if="resetError" type="error" :show-icon="false" class="form-alert">{{ resetError }}</NAlert>
    <NFormItem label="新密码">
      <NInput
        v-model:value="newPassword"
        type="password"
        show-password-on="click"
        autocomplete="new-password"
        placeholder="至少 10 位，包含字母和数字"
        :disabled="resetting"
      />
    </NFormItem>
    <template #footer>
      <div class="modal-footer">
        <NButton :disabled="resetting" @click="resetOpen = false">取消</NButton>
        <NButton type="primary" :loading="resetting" @click="resetPassword">重置密码</NButton>
      </div>
    </template>
  </NModal>
</template>
