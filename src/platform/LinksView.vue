<script setup lang="ts">
import { computed, h, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useMediaQuery } from '@vueuse/core';
import {
  NAlert,
  NButton,
  NDataTable,
  NDrawer,
  NDrawerContent,
  NEmpty,
  NForm,
  NFormItem,
  NInput,
  NModal,
  NPagination,
  NRadioButton,
  NRadioGroup,
  NSelect,
  NSkeleton,
  NSpin,
  NSwitch,
  useDialog,
  NTag,
  useMessage
} from 'naive-ui';
import type { DataTableColumns } from 'naive-ui';
import { api, ApiError } from './api';
import Icon from './Icon.vue';
import QrPreview from './QrPreview.vue';
import { session } from './session';
import { errorText, formatDate, numberText } from './types';
import type { LinkDetail, LinkList, PlatformUser, ShortLink } from './types';

const emit = defineEmits<{ unauthorized: [] }>();
const route = useRoute();
const message = useMessage();
const dialog = useDialog();
const mobile = useMediaQuery('(max-width: 760px)');
const isTrash = computed(() => route.path === '/trash');
const isAdmin = computed(() => session.user?.role === 'admin');
const loading = ref(false);
const error = ref('');
const data = ref<LinkList>({
  items: [],
  total: 0,
  page: 1,
  pageSize: 15,
  summary: { links: 0, clicks: 0, todayClicks: 0 }
});
const filters = reactive({
  search: '',
  status: 'all',
  ownerId: null as number | null,
  sort: 'created_at',
  order: 'desc',
  page: 1,
  pageSize: 15
});
const owners = ref<PlatformUser[]>([]);
const exporting = ref(false);
let listRequest = 0;
function failure(e: unknown) {
  if (e instanceof ApiError && e.status === 401) emit('unauthorized');
  else message.error(errorText(e));
}
function query() {
  return { ...filters, ownerId: filters.ownerId || undefined, status: isTrash.value ? 'trash' : filters.status };
}
async function load() {
  const request = ++listRequest;
  loading.value = true;
  error.value = '';
  try {
    const result = await api<LinkList>('links/list', query());
    if (request === listRequest) data.value = result;
  } catch (e) {
    if (request === listRequest) error.value = errorText(e);
    if (e instanceof ApiError && e.status === 401) emit('unauthorized');
  } finally {
    if (request === listRequest) loading.value = false;
  }
}
async function loadOwners() {
  if (isAdmin.value) {
    try {
      const collected: PlatformUser[] = [];
      let page = 1;
      let total = 1;
      while (collected.length < total) {
        const result = await api<{ items: PlatformUser[]; total: number }>('users/list', { page, pageSize: 100 });
        total = result.total;
        collected.push(...result.items);
        if (!result.items.length) break;
        page += 1;
      }
      owners.value = collected;
    } catch {
      /* 用户筛选不阻断短链列表 */
    }
  }
}
function search() {
  filters.page = 1;
  load();
}
watch(
  () => route.path,
  () => {
    filters.page = 1;
    filters.status = 'all';
    filters.search = '';
    load();
  }
);
const ownerOptions = computed(() =>
  owners.value.map(owner => ({
    label: `${owner.displayName || owner.username}${owner.enabled ? '' : '（已禁用）'}`,
    value: owner.id
  }))
);
const transferOptions = computed(() =>
  ownerOptions.value.map(option => ({
    ...option,
    disabled: !owners.value.find(owner => owner.id === option.value)?.enabled
  }))
);

const formOpen = ref(false);
const formBusy = ref(false);
const formError = ref('');
const editing = ref<ShortLink | null>(null);
const form = reactive({ title: '', targetUrl: '', mode: 'random', code: '', enabled: true });
const titleLoading = ref(false);
const titleHint = ref('填写网址后会自动获取标题，也可以手动填写。');
let formVersion = 0;
let titleRequest = 0;
let titleTimer: ReturnType<typeof setTimeout> | undefined;
let titleEdited = false;
let lastTitleUrl = '';
function resetTitleLookup(manualTitle = false) {
  formVersion += 1;
  titleRequest += 1;
  clearTimeout(titleTimer);
  titleLoading.value = false;
  titleEdited = manualTitle;
  lastTitleUrl = '';
  titleHint.value = '填写网址后会自动获取标题，也可以手动填写。';
}
function changeTitle(value: string) {
  titleEdited = true;
  form.title = value;
}
async function fetchTitle(force = false) {
  clearTimeout(titleTimer);
  const targetUrl = form.targetUrl.trim();
  if (!formOpen.value || formBusy.value || !targetUrl || !validUrl(targetUrl) || (titleEdited && !force)) return;
  if (!force && lastTitleUrl === targetUrl) return;
  const request = ++titleRequest;
  const version = formVersion;
  const originalTitle = form.title;
  lastTitleUrl = targetUrl;
  titleLoading.value = true;
  titleHint.value = '正在读取网页标题…';
  try {
    const result = await api<{ title: string }>('links/title', { targetUrl });
    if (request !== titleRequest || version !== formVersion || !formOpen.value || targetUrl !== form.targetUrl.trim())
      return;
    if (form.title !== originalTitle || (titleEdited && !force)) return;
    if (result.title) {
      form.title = result.title;
      titleEdited = false;
      titleHint.value = '已自动填写网页标题，可以继续修改。';
    } else titleHint.value = '这个网页没有可用标题，请手动填写。';
  } catch (e) {
    if (request !== titleRequest || version !== formVersion || !formOpen.value) return;
    titleHint.value = `${errorText(e)} 你仍可手动填写标题。`;
  } finally {
    if (request === titleRequest && version === formVersion) titleLoading.value = false;
  }
}
watch(
  () => form.targetUrl,
  () => {
    titleRequest += 1;
    lastTitleUrl = '';
    clearTimeout(titleTimer);
    titleLoading.value = false;
    if (!form.targetUrl.trim()) {
      titleHint.value = '暂不填写目标网址时，短链会展示“项目开发中”。';
      return;
    }
    if (formOpen.value && !titleEdited && validUrl(form.targetUrl.trim()))
      titleTimer = setTimeout(() => fetchTitle(), 650);
  }
);
watch(formOpen, open => {
  if (!open) resetTitleLookup();
});
onBeforeUnmount(() => {
  clearTimeout(titleTimer);
  titleRequest += 1;
});
function create() {
  resetTitleLookup();
  editing.value = null;
  Object.assign(form, { title: '', targetUrl: '', mode: 'random', code: '', enabled: true });
  formError.value = '';
  formOpen.value = true;
}
function edit(link: ShortLink) {
  resetTitleLookup(Boolean(link.title));
  editing.value = link;
  Object.assign(form, {
    title: link.title,
    targetUrl: link.targetUrl,
    mode: 'custom',
    code: link.code,
    enabled: link.enabled
  });
  formError.value = '';
  formOpen.value = true;
}
function validUrl(value: string) {
  try {
    const url = new URL(value);
    return ['https:', 'http:'].includes(url.protocol) && !url.username && !url.password;
  } catch {
    return false;
  }
}
async function save() {
  formError.value = '';
  if (new TextEncoder().encode(form.title.trim()).length > 500) {
    formError.value = '标题过长，请控制在 500 UTF-8 字节以内（约 166 个汉字）。';
    return;
  }
  if (form.targetUrl.trim() && !validUrl(form.targetUrl.trim())) {
    formError.value = '请输入完整的 http:// 或 https:// 网址，不要包含账号密码。';
    return;
  }
  if (!editing.value && form.mode === 'custom' && !/^[A-Za-z0-9_-]{3,32}$/.test(form.code)) {
    formError.value = '自定义短码需要 3–32 位字母、数字、下划线或短横线。';
    return;
  }
  formBusy.value = true;
  titleRequest += 1;
  titleLoading.value = false;
  clearTimeout(titleTimer);
  try {
    const link = await api<ShortLink>(
      editing.value ? 'links/update' : 'links/create',
      editing.value
        ? { id: editing.value.id, title: form.title.trim(), targetUrl: form.targetUrl.trim(), enabled: form.enabled }
        : {
            title: form.title.trim(),
            targetUrl: form.targetUrl.trim(),
            mode: form.mode,
            code: form.mode === 'custom' ? form.code : undefined
          }
    );
    formOpen.value = false;
    message.success(editing.value ? '修改已保存' : '短链已创建');
    await load();
    await showDetail(link, mobile.value ? 'qr' : 'overview');
  } catch (e) {
    formError.value = errorText(e);
  } finally {
    formBusy.value = false;
  }
}

const detailOpen = ref(false);
const detailPanel = ref<'overview' | 'qr'>('overview');
const detailLoading = ref(false);
const detailError = ref('');
const detail = ref<LinkDetail | null>(null);
const transferOwner = ref<number | null>(null);
const transferring = ref(false);
let detailRequest = 0;
async function showDetail(link: ShortLink | number | { code: string }, panel: 'overview' | 'qr' = 'overview') {
  detailPanel.value = panel;
  const request = ++detailRequest;
  detail.value = typeof link !== 'number' && 'id' in link ? { link, dailyClicks: [] } : null;
  detailOpen.value = true;
  detailLoading.value = true;
  detailError.value = '';
  try {
    const result = await api<LinkDetail>(
      'links/detail',
      typeof link === 'number' ? { id: link } : 'id' in link ? { id: link.id } : { code: link.code }
    );
    if (request === detailRequest) {
      detail.value = result;
      transferOwner.value = result.link.ownerId;
    }
  } catch (e) {
    if (request === detailRequest) {
      detail.value = null;
      detailError.value = errorText(e);
    }
  } finally {
    if (request === detailRequest) detailLoading.value = false;
  }
}
const maxDaily = computed(() => Math.max(...(detail.value?.dailyClicks.map(day => day.clicks) || [0]), 1));
async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text);
    message.success('已复制短链');
  } catch {
    message.info('浏览器未允许自动复制，请选中短链手动复制。');
  }
}
async function transfer() {
  if (!detail.value || !transferOwner.value) return;
  transferring.value = true;
  try {
    const link = await api<ShortLink>('links/transfer', { id: detail.value.link.id, ownerId: transferOwner.value });
    detail.value.link = link;
    message.success('归属已更新');
    await load();
  } catch (e) {
    failure(e);
  } finally {
    transferring.value = false;
  }
}
const togglingIds = ref<number[]>([]);
function confirmDisable(code: string) {
  return new Promise<boolean>(resolve => {
    let confirmed = false;
    dialog.warning({
      title: '确认禁用短链？',
      content: `禁用后，短链 ${code} 将暂停访问。你可以随时重新启用。`,
      positiveText: '确认禁用',
      negativeText: '取消',
      onPositiveClick: () => {
        confirmed = true;
        resolve(true);
      },
      onNegativeClick: () => resolve(false),
      onAfterLeave: () => {
        if (!confirmed) resolve(false);
      }
    });
  });
}
async function changeEnabled(enabled: boolean) {
  if (!enabled && !(await confirmDisable(form.code))) return;
  form.enabled = enabled;
}
function openLink(link: ShortLink) {
  window.open(link.shortUrl, '_blank', 'noopener,noreferrer');
}
async function toggle(link: ShortLink) {
  if (togglingIds.value.includes(link.id)) return;
  togglingIds.value = [...togglingIds.value, link.id];
  try {
    if (link.enabled && !(await confirmDisable(link.code))) return;
    await api('links/status', { id: link.id, enabled: !link.enabled });
    message.success(link.enabled ? '短链已禁用' : '短链已启用');
    await load();
    if (detailOpen.value && detail.value?.link.id === link.id) await showDetail(link.id, detailPanel.value);
  } catch (e) {
    failure(e);
  } finally {
    togglingIds.value = togglingIds.value.filter(id => id !== link.id);
  }
}
const deleteOpen = ref(false);
const deleting = ref(false);
const deletePassword = ref('');
const deleteError = ref('');
const deleteTarget = ref<ShortLink | null>(null);
function confirmDelete(link: ShortLink) {
  deleteTarget.value = link;
  deletePassword.value = '';
  deleteError.value = '';
  deleteOpen.value = true;
}
function clearDelete() {
  if (!deleting.value) {
    deletePassword.value = '';
    deleteError.value = '';
    deleteTarget.value = null;
  }
}
async function deleteLink() {
  if (!deleteTarget.value || !deletePassword.value) {
    deleteError.value = '请重新输入当前账号的密码。';
    return;
  }
  deleting.value = true;
  try {
    await api('links/delete', { id: deleteTarget.value.id, password: deletePassword.value });
    deleteOpen.value = false;
    detailOpen.value = false;
    message.success('已移入回收站，可随时恢复');
    await load();
  } catch (e) {
    deleteError.value = errorText(e);
  } finally {
    deleting.value = false;
    deletePassword.value = '';
  }
}
async function restore(link: ShortLink) {
  try {
    await api('links/restore', { id: link.id });
    message.success('短链已恢复');
    await load();
  } catch (e) {
    failure(e);
  }
}
async function exportLinks() {
  exporting.value = true;
  try {
    const result = await api<{ downloadToken: string }>('links/export', query());
    const response = await fetch(`/api/download?token=${encodeURIComponent(result.downloadToken)}`, {
      credentials: 'same-origin'
    });
    if (!response.ok) throw new Error('导出下载失败，请重新导出。');
    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `短链${isTrash.value ? '回收站' : '列表'}-${new Date().toISOString().slice(0, 10)}.xlsx`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    message.success('导出完成');
  } catch (e) {
    failure(e);
  } finally {
    exporting.value = false;
  }
}
const columns = computed<DataTableColumns<ShortLink>>(() => [
  {
    title: '短链 / 目标网址',
    key: 'code',
    minWidth: 300,
    render: link =>
      h('div', { class: 'link-table-info' }, [
        h('button', { class: 'link-code', onClick: () => showDetail(link) }, link.code),
        h('span', { class: 'table-title' }, link.title || '未命名短链'),
        h(
          'span',
          { class: ['table-url', { 'pending-target': !link.targetUrl }], title: link.targetUrl },
          link.targetUrl || '项目开发中'
        )
      ])
  },
  {
    title: '累计访问',
    key: 'clicks',
    width: 105,
    render: link => h('span', { class: 'click-number' }, numberText(link.clicks))
  },
  {
    title: '今日访问',
    key: 'todayClicks',
    width: 100,
    render: link => h('span', { class: 'click-number today-number' }, numberText(link.todayClicks))
  },
  ...(isAdmin.value ? [{ title: '创建人', key: 'ownerName', width: 125, ellipsis: { tooltip: true } }] : []),
  {
    title: isTrash.value ? '删除时间' : '创建时间',
    key: 'createdAt',
    width: 140,
    render: link => h('span', { class: 'table-muted' }, formatDate(isTrash.value ? link.deletedAt : link.createdAt))
  },
  {
    title: '状态',
    key: 'enabled',
    width: 90,
    render: link =>
      h(
        NTag,
        {
          type: isTrash.value ? 'default' : link.enabled ? 'success' : 'warning',
          size: 'small',
          bordered: false,
          round: true
        },
        { default: () => (isTrash.value ? '已删除' : link.enabled ? '已启用' : '已禁用') }
      )
  },
  {
    title: '操作',
    key: 'actions',
    width: isTrash.value ? 130 : 260,
    fixed: 'right',
    render: link =>
      h(
        'div',
        { class: 'row-actions text-actions' },
        isTrash.value
          ? [
              h(NButton, { text: true, size: 'small', onClick: () => showDetail(link) }, { default: () => '详情' }),
              h(
                NButton,
                { text: true, type: 'primary', size: 'small', onClick: () => restore(link) },
                { default: () => '恢复' }
              )
            ]
          : [
              h(
                NButton,
                { text: true, type: 'primary', size: 'small', onClick: () => showDetail(link) },
                { default: () => '详情' }
              ),
              h(NButton, { text: true, size: 'small', onClick: () => openLink(link) }, { default: () => '打开' }),
              h(NButton, { text: true, size: 'small', onClick: () => copy(link.shortUrl) }, { default: () => '复制' }),
              h(
                NButton,
                {
                  text: true,
                  type: link.enabled ? 'warning' : 'primary',
                  size: 'small',
                  loading: togglingIds.value.includes(link.id),
                  onClick: () => toggle(link)
                },
                { default: () => (link.enabled ? '禁用' : '启用') }
              )
            ]
      )
  }
]);
async function openRouteDetail() {
  if (
    typeof route.query.id === 'string' &&
    /^\d+$/.test(route.query.id) &&
    Number.isSafeInteger(Number(route.query.id)) &&
    Number(route.query.id) > 0
  )
    await showDetail(Number(route.query.id));
  else if (typeof route.query.code === 'string' && route.query.code) await showDetail({ code: route.query.code });
}
watch(() => [route.query.id, route.query.code], openRouteDetail, { immediate: true });
onMounted(async () => {
  await Promise.all([load(), loadOwners()]);
});
</script>

<template>
  <div class="page-heading">
    <div>
      <span class="eyebrow">{{ isTrash ? '有序管理，放心恢复' : '每一次分享，都值得被看见' }}</span>
      <h1>{{ isTrash ? '回收站' : '短链管理' }}</h1>
      <p>
        {{
          isTrash
            ? '删除的短链保留短码占用，恢复后继续使用原链接。'
            : isAdmin
              ? '让链接更简洁，让管理更高效。'
              : '这里是你创建的短链，所有操作都只作用于你的链接。'
        }}
      </p>
    </div>
    <NButton v-if="!isTrash" type="primary" size="large" @click="create">
      <template #icon><Icon name="plus" :size="18" /></template>
      新建短链
    </NButton>
  </div>
  <div v-if="!isTrash" class="metrics-grid">
    <section class="metric-card">
      <div>
        <span>短链总数</span>
        <strong>{{ numberText(data.summary.links) }}</strong>
        <small>{{ isAdmin ? '当前管理范围的短链接' : '你创建的全部短链接' }}</small>
      </div>
      <span class="metric-icon"><Icon name="link" :size="21" /></span>
    </section>
    <section class="metric-card">
      <div>
        <span>累计访问</span>
        <strong>{{ numberText(data.summary.clicks) }}</strong>
        <small>成功跳转的累计访问次数</small>
      </div>
      <span class="metric-icon blue"><Icon name="chart" :size="21" /></span>
    </section>
    <section class="metric-card">
      <div>
        <span>今日访问</span>
        <strong>{{ numberText(data.summary.todayClicks) }}</strong>
        <small>北京时间今日的访问次数</small>
      </div>
      <span class="metric-icon amber"><Icon name="clock" :size="21" /></span>
    </section>
  </div>
  <section class="list-panel">
    <div class="list-panel-title">
      <h2>
        {{ isTrash ? '已删除的短链' : '全部短链' }}
        <span>{{ numberText(data.total) }}</span>
      </h2>
      <div class="inline-actions">
        <NButton secondary :loading="exporting" @click="exportLinks">
          <template #icon><Icon name="download" :size="16" /></template>
          导出 Excel
        </NButton>
        <NButton quaternary aria-label="刷新短链列表" :loading="loading" @click="load">
          <template #icon><Icon name="refresh" :size="18" /></template>
        </NButton>
      </div>
    </div>
    <div class="filter-row">
      <NInput
        v-model:value="filters.search"
        clearable
        placeholder="搜索短码、标题或目标网址"
        class="search-input"
        @keydown.enter="search"
      >
        <template #prefix><Icon name="search" :size="16" /></template>
      </NInput>
      <NSelect
        v-if="!isTrash"
        v-model:value="filters.status"
        aria-label="筛选状态"
        :options="[
          { label: '全部状态', value: 'all' },
          { label: '已启用', value: 'active' },
          { label: '已禁用', value: 'disabled' }
        ]"
        class="filter-select"
        @update:value="search"
      />
      <NSelect
        v-if="isAdmin"
        v-model:value="filters.ownerId"
        aria-label="筛选创建人"
        clearable
        :options="ownerOptions"
        placeholder="全部创建人"
        class="filter-select"
        @update:value="search"
      />
      <NSelect
        v-model:value="filters.sort"
        aria-label="排序方式"
        :options="[
          { label: '最新创建', value: 'created_at' },
          { label: '访问最多', value: 'clicks' },
          { label: '今日访问最多', value: 'today_clicks' }
        ]"
        class="filter-select"
        @update:value="search"
      />
      <NButton @click="search">搜索</NButton>
    </div>
    <NAlert v-if="error" type="error" :show-icon="false" class="list-error">
      {{ error }}
      <NButton text @click="load">重试</NButton>
    </NAlert>
    <NDataTable
      v-if="!mobile"
      :columns="columns"
      :data="data.items"
      :loading="loading"
      :row-key="(row: ShortLink) => row.id"
      :bordered="false"
      :scroll-x="isAdmin ? 1180 : 1050"
    >
      <template #empty>
        <div class="empty-state">
          <Icon :name="isTrash ? 'trash' : 'link'" :size="35" />
          <h3>{{ isTrash ? '回收站是空的' : filters.search ? '没有找到匹配的短链' : '创建你的第一条短链' }}</h3>
          <p>{{ isTrash ? '删除的短链会显示在这里。' : '把冗长的网址，变成轻巧的分享入口。' }}</p>
          <NButton v-if="!isTrash && !filters.search" type="primary" @click="create">新建短链</NButton>
        </div>
      </template>
    </NDataTable>
    <NSpin v-else :show="loading">
      <div class="mobile-links">
        <article v-for="link in data.items" :key="link.id" class="mobile-link-card">
          <div class="mobile-link-top">
            <button class="link-code" @click="showDetail(link)">{{ link.code }}</button>
            <NTag
              :type="isTrash ? 'default' : link.enabled ? 'success' : 'warning'"
              :bordered="false"
              size="small"
              round
            >
              {{ isTrash ? '已删除' : link.enabled ? '已启用' : '已禁用' }}
            </NTag>
          </div>
          <h3>{{ link.title || '未命名短链' }}</h3>
          <p class="card-url" :class="{ 'pending-target': !link.targetUrl }">{{ link.targetUrl || '项目开发中' }}</p>
          <div class="mobile-link-stats">
            <span>
              <small>累计访问</small>
              <strong>{{ numberText(link.clicks) }}</strong>
            </span>
            <span>
              <small>今日访问</small>
              <strong>{{ numberText(link.todayClicks) }}</strong>
            </span>
            <NButton class="card-qr-button" secondary size="small" @click="showDetail(link, 'qr')">
              <template #icon><Icon name="qr" :size="16" /></template>
              二维码
            </NButton>
          </div>
          <div class="mobile-link-meta">
            <span>{{ isAdmin ? link.ownerName : '我的短链' }}</span>
            <span>{{ formatDate(isTrash ? link.deletedAt : link.createdAt) }}</span>
          </div>
          <div class="mobile-link-actions">
            <NButton text type="primary" @click="showDetail(link)">详情</NButton>
            <template v-if="!isTrash">
              <NButton text @click="openLink(link)">打开</NButton>
              <NButton text @click="copy(link.shortUrl)">复制</NButton>
              <NButton
                text
                :type="link.enabled ? 'warning' : 'primary'"
                :loading="togglingIds.includes(link.id)"
                @click="toggle(link)"
              >
                {{ link.enabled ? '禁用' : '启用' }}
              </NButton>
            </template>
            <NButton v-else text type="primary" @click="restore(link)">恢复</NButton>
          </div>
        </article>
        <NEmpty
          v-if="!data.items.length && !loading"
          :description="isTrash ? '回收站是空的' : '暂无短链，创建第一条吧'"
        />
      </div>
    </NSpin>
    <div class="pagination-row">
      <span>共 {{ numberText(data.total) }} 条{{ mobile ? '' : '，每条链接都是一次新的连接' }}</span>
      <NPagination
        v-model:page="filters.page"
        :page-size="filters.pageSize"
        :item-count="data.total"
        :page-slot="mobile ? 3 : 7"
        @update:page="load"
      />
    </div>
  </section>

  <NDrawer
    v-model:show="formOpen"
    :width="mobile ? '100%' : 480"
    :mask-closable="!formBusy"
    :close-on-esc="!formBusy"
    placement="right"
  >
    <NDrawerContent :title="editing ? '编辑短链' : '新建短链'" closable>
      <p class="drawer-intro">
        {{ editing ? '修改目标网址后，原短链和二维码继续有效。' : '给链接一个更简洁的入口。' }}
      </p>
      <NAlert v-if="formError" type="error" :show-icon="false" class="form-alert">{{ formError }}</NAlert>
      <NForm label-placement="top">
        <NFormItem label="目标网址（选填）">
          <NInput
            v-model:value="form.targetUrl"
            type="textarea"
            :rows="3"
            placeholder="https://example.com/your-page，可稍后填写"
            :disabled="formBusy"
            @blur="fetchTitle()"
          />
        </NFormItem>
        <p class="helper-text target-helper">目标网址暂时留空时，访问短链会显示统一的“项目开发中”页面。</p>
        <NFormItem label="链接标题">
          <NInput
            :value="form.title"
            @update:value="changeTitle"
            maxlength="200"
            show-count
            placeholder="起一个便于识别的名字（选填）"
            :disabled="formBusy"
          />
        </NFormItem>
        <div class="title-lookup-hint" :class="{ loading: titleLoading }">
          <span>{{ titleHint }}</span>
          <NButton
            v-if="form.targetUrl.trim() && validUrl(form.targetUrl.trim())"
            text
            type="primary"
            size="tiny"
            :loading="titleLoading"
            :disabled="formBusy"
            @click="fetchTitle(true)"
          >
            获取标题
          </NButton>
        </div>
        <template v-if="!editing">
          <NFormItem label="短码方式">
            <NRadioGroup v-model:value="form.mode" :disabled="formBusy">
              <NRadioButton value="random">随机生成</NRadioButton>
              <NRadioButton value="custom">自定义短码</NRadioButton>
            </NRadioGroup>
          </NFormItem>
          <NFormItem v-if="form.mode === 'custom'" label="自定义短码" required>
            <NInput v-model:value="form.code" maxlength="32" placeholder="例如 summer-2026" :disabled="formBusy" />
          </NFormItem>
          <p class="helper-text">
            {{
              form.mode === 'random'
                ? '系统会生成 5 位小写英文字母短码，自动检查是否重复。'
                : '支持 3–32 位英文字母、数字、下划线与短横线。区分大小写，整个站点不可重复。'
            }}
          </p>
        </template>
        <template v-else>
          <NFormItem label="短码"><NInput :value="form.code" readonly /></NFormItem>
          <NFormItem label="链接状态">
            <NSwitch :value="form.enabled" :disabled="formBusy" @update:value="changeEnabled" />
            <span class="switch-text">{{ form.enabled ? '启用，允许访问跳转' : '禁用，暂时停止访问' }}</span>
          </NFormItem>
        </template>
      </NForm>
      <template #footer>
        <NButton :disabled="formBusy" @click="formOpen = false">取消</NButton>
        <NButton type="primary" :loading="formBusy" @click="save">{{ editing ? '保存修改' : '生成短链' }}</NButton>
      </template>
    </NDrawerContent>
  </NDrawer>

  <NDrawer
    v-model:show="detailOpen"
    :width="mobile ? '100%' : 560"
    placement="right"
    :mask-closable="true"
    :close-on-esc="true"
  >
    <NDrawerContent title="短链详情" closable class="link-detail-drawer">
      <div v-if="mobile && detail" class="detail-tabs" aria-label="详情内容切换">
        <button
          :class="{ active: detailPanel === 'overview' }"
          :aria-pressed="detailPanel === 'overview'"
          @click="detailPanel = 'overview'"
        >
          链接详情
        </button>
        <button
          :class="{ active: detailPanel === 'qr' }"
          :aria-pressed="detailPanel === 'qr'"
          @click="detailPanel = 'qr'"
        >
          高清二维码
        </button>
      </div>
      <p v-if="!mobile" class="drawer-intro">链接信息与高清二维码，随时查看、随手分享。</p>
      <NAlert v-if="detailError" type="error" :show-icon="false">{{ detailError }}</NAlert>
      <NSkeleton v-if="detailLoading && !detail" :repeat="4" text />
      <template v-if="detail">
        <section v-show="!mobile || detailPanel === 'overview'" class="detail-section">
          <div class="section-head">
            <h3>{{ detail.link.title || '未命名短链' }}</h3>
            <NTag
              :type="detail.link.deletedAt ? 'default' : detail.link.enabled ? 'success' : 'warning'"
              size="small"
              :bordered="false"
            >
              {{ detail.link.deletedAt ? '已删除' : detail.link.enabled ? '已启用' : '已禁用' }}
            </NTag>
          </div>
          <label class="detail-label">你的短链</label>
          <div class="copy-link">
            <NInput :value="detail.link.shortUrl" readonly aria-label="短链地址" />
            <NButton secondary aria-label="复制短链" @click="copy(detail.link.shortUrl)">
              <Icon name="copy" :size="17" />
              <span>复制</span>
            </NButton>
            <NButton secondary aria-label="打开短链" @click="openLink(detail.link)">
              <Icon name="arrow" :size="17" />
              <span>打开</span>
            </NButton>
          </div>
          <label class="detail-label">目标网址</label>
          <a
            v-if="detail.link.targetUrl"
            :href="detail.link.targetUrl"
            target="_blank"
            rel="noopener noreferrer"
            class="detail-url"
          >
            {{ detail.link.targetUrl }}
          </a>
          <div v-else class="development-note">
            <Icon name="clock" :size="18" />
            <span>
              项目开发中
              <small>填写目标网址后即可开始跳转。</small>
            </span>
          </div>
          <div class="detail-metadata">
            <span>
              创建人
              <strong>{{ detail.link.ownerName }}</strong>
            </span>
            <span>
              创建时间
              <strong>{{ formatDate(detail.link.createdAt) }}</strong>
            </span>
            <span>
              累计访问
              <strong>{{ numberText(detail.link.clicks) }}</strong>
            </span>
            <span>
              今日访问
              <strong>{{ numberText(detail.link.todayClicks) }}</strong>
            </span>
          </div>
        </section>
        <QrPreview v-show="!mobile || detailPanel === 'qr'" :text="detail.link.shortUrl" :code="detail.link.code" />
        <section v-if="detail.dailyClicks.length" v-show="!mobile || detailPanel === 'overview'" class="detail-section">
          <div class="section-head">
            <h3>最近访问</h3>
            <span class="muted small">按北京时间统计</span>
          </div>
          <div class="mini-chart">
            <div
              v-for="day in detail.dailyClicks.slice(-14)"
              :key="day.date"
              class="chart-day"
              :title="`${day.date}：${day.clicks} 次`"
            >
              <span class="chart-value">{{ day.clicks }}</span>
              <div class="chart-track">
                <i :style="{ height: `${Math.max(3, (day.clicks / maxDaily) * 100)}%` }"></i>
              </div>
              <small>{{ day.date.slice(5) }}</small>
            </div>
          </div>
        </section>
        <section
          v-if="isAdmin && !detail.link.deletedAt"
          v-show="!mobile || detailPanel === 'overview'"
          class="detail-section"
        >
          <h3>短链归属</h3>
          <p class="helper-text">转交后，目标账号拥有这条短链的全部管理权限。</p>
          <div class="transfer-row">
            <NSelect v-model:value="transferOwner" :options="transferOptions" aria-label="选择短链归属账号" />
            <NButton :loading="transferring" :disabled="transferOwner === detail.link.ownerId" @click="transfer">
              转交
            </NButton>
          </div>
        </section>
      </template>
      <template #footer>
        <NButton
          v-if="detail && !detail.link.deletedAt"
          quaternary
          type="error"
          class="detail-delete"
          @click="confirmDelete(detail.link)"
        >
          移入回收站
        </NButton>
        <NButton @click="detailOpen = false">关闭</NButton>
        <NButton
          v-if="detail && !detail.link.deletedAt"
          type="primary"
          @click="
            detailOpen = false;
            edit(detail.link);
          "
        >
          编辑短链
        </NButton>
        <NButton
          v-if="detail?.link.deletedAt"
          type="primary"
          @click="
            restore(detail.link);
            detailOpen = false;
          "
        >
          恢复短链
        </NButton>
      </template>
    </NDrawerContent>
  </NDrawer>

  <NModal
    v-model:show="deleteOpen"
    preset="card"
    title="移入回收站"
    class="password-modal"
    :mask-closable="!deleting"
    :close-on-esc="!deleting"
    @after-leave="clearDelete"
  >
    <p class="muted">短链将停止跳转，可在回收站恢复。短码会继续保留，不会被其他链接占用。</p>
    <div class="delete-target">
      <strong>{{ deleteTarget?.code }}</strong>
      <span>{{ deleteTarget?.title || '未命名短链' }}</span>
    </div>
    <NAlert v-if="deleteError" type="error" :show-icon="false" class="form-alert">{{ deleteError }}</NAlert>
    <NFormItem label="重新输入当前账号密码">
      <NInput
        v-model:value="deletePassword"
        type="password"
        placeholder="本次操作需要密码确认"
        autocomplete="current-password"
        :disabled="deleting"
        @keydown.enter.prevent="deleteLink"
      />
    </NFormItem>
    <template #footer>
      <div class="modal-footer">
        <NButton :disabled="deleting" @click="deleteOpen = false">取消</NButton>
        <NButton type="error" :loading="deleting" @click="deleteLink">确认移入回收站</NButton>
      </div>
    </template>
  </NModal>
</template>
