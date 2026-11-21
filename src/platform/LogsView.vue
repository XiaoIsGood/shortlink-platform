<script setup lang="ts">
import { h, onMounted, reactive, ref } from 'vue';
import { useMediaQuery } from '@vueuse/core';
import {
  NAlert,
  NButton,
  NDataTable,
  NDatePicker,
  NDrawer,
  NDrawerContent,
  NEmpty,
  NInput,
  NPagination,
  NSelect,
  NTag
} from 'naive-ui';
import type { DataTableColumns } from 'naive-ui';
import { api, ApiError } from './api';
import Icon from './Icon.vue';
import { errorText, formatDate } from './types';
import type { OperationLog } from './types';

const emit = defineEmits<{ unauthorized: [] }>();
const mobile = useMediaQuery('(max-width: 760px)');
const items = ref<OperationLog[]>([]);
const total = ref(0);
const loading = ref(false);
const error = ref('');
const filters = reactive({
  page: 1,
  pageSize: 20,
  search: '',
  action: null as string | null,
  result: null as string | null,
  dateFrom: null as string | null,
  dateTo: null as string | null
});
const selected = ref<OperationLog | null>(null);
const open = ref(false);
const labels: Record<string, string> = {
  'links.create': '创建短链',
  'links.update': '修改短链',
  'links.delete': '删除短链',
  'links.restore': '恢复短链',
  'links.transfer': '转交短链',
  'links.export': '导出短链',
  'users.create': '创建子账号',
  'users.update': '更新账号',
  'users.reset-password': '重置密码',
  'auth.login': '登录',
  'auth.logout': '退出登录',
  'auth.password': '修改密码'
};
function actionLabel(action: string) {
  return labels[action.replace('/', '.')] || action;
}
function resourceLabel(resource: string) {
  return (
    ({ link: '短链', links: '短链', user: '账号', users: '账号', auth: '账号' } as Record<string, string>)[resource] ||
    resource
  );
}
function details(log: OperationLog) {
  selected.value = log;
  open.value = true;
}
async function load() {
  if (filters.dateFrom && filters.dateTo && filters.dateFrom > filters.dateTo) {
    error.value = '开始日期不能晚于结束日期。';
    return;
  }
  loading.value = true;
  error.value = '';
  try {
    const result = await api<{ items: OperationLog[]; total: number }>('logs/list', {
      ...filters,
      action: filters.action || undefined,
      result: filters.result || undefined,
      dateFrom: filters.dateFrom || undefined,
      dateTo: filters.dateTo || undefined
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
function search() {
  filters.page = 1;
  load();
}
const columns: DataTableColumns<OperationLog> = [
  { title: '操作时间', key: 'createdAt', width: 150, render: log => formatDate(log.createdAt) },
  { title: '操作者', key: 'actorName', width: 130 },
  { title: '动作', key: 'action', width: 150, render: log => actionLabel(log.action) },
  {
    title: '操作对象',
    key: 'targetId',
    width: 130,
    render: log => `${resourceLabel(log.resource || '')} #${log.targetId ?? '—'}`
  },
  {
    title: '结果',
    key: 'result',
    width: 90,
    render: log =>
      h(
        NTag,
        { type: ['success', '成功'].includes(log.result) ? 'success' : 'error', size: 'small', bordered: false },
        { default: () => (['success', '成功'].includes(log.result) ? '成功' : '失败') }
      )
  },
  {
    title: '详情',
    key: 'detail',
    minWidth: 180,
    render: log =>
      h(
        NButton,
        { text: true, type: 'primary', onClick: () => details(log) },
        { default: () => (log.backupRef ? '查看详情与备份引用' : '查看详情') }
      )
  }
];
onMounted(load);
</script>

<template>
  <div class="page-heading">
    <div>
      <span class="eyebrow">每一步操作，都清晰可追溯</span>
      <h1>操作日志</h1>
      <p>查看短链变更、账号管理和导出记录。</p>
    </div>
  </div>
  <section class="list-panel">
    <div class="list-panel-title">
      <h2>
        操作记录
        <span>{{ total }}</span>
      </h2>
      <NButton quaternary aria-label="刷新日志" :loading="loading" @click="load">
        <Icon name="refresh" :size="18" />
      </NButton>
    </div>
    <div class="filter-row">
      <NInput
        v-model:value="filters.search"
        clearable
        placeholder="搜索操作者或操作摘要"
        class="search-input"
        @keydown.enter="search"
      >
        <template #prefix><Icon name="search" :size="16" /></template>
      </NInput>
      <NSelect
        v-model:value="filters.action"
        clearable
        placeholder="全部动作"
        :options="Object.entries(labels).map(([value, label]) => ({ value: value.replace('.', '/'), label }))"
        class="filter-select"
        @update:value="search"
      />
      <NSelect
        v-model:value="filters.result"
        clearable
        placeholder="全部结果"
        :options="[
          { label: '成功', value: 'success' },
          { label: '失败', value: 'failed' }
        ]"
        class="filter-select"
        @update:value="search"
      />
      <NDatePicker
        v-model:formatted-value="filters.dateFrom"
        type="date"
        value-format="yyyy-MM-dd"
        clearable
        placeholder="开始日期"
        class="filter-date"
        aria-label="日志开始日期"
      />
      <NDatePicker
        v-model:formatted-value="filters.dateTo"
        type="date"
        value-format="yyyy-MM-dd"
        clearable
        placeholder="结束日期"
        class="filter-date"
        aria-label="日志结束日期"
      />
      <NButton @click="search">搜索</NButton>
    </div>
    <NAlert v-if="error" type="error" class="list-error">{{ error }}</NAlert>
    <NDataTable v-if="!mobile" :columns="columns" :data="items" :loading="loading" :bordered="false" :scroll-x="850" />
    <div v-else class="mobile-links">
      <article v-for="log in items" :key="log.id" class="mobile-link-card">
        <div class="mobile-link-top">
          <strong>{{ actionLabel(log.action) }}</strong>
          <NTag :type="log.result === 'success' ? 'success' : 'error'" size="small" :bordered="false">
            {{ log.result === 'success' ? '成功' : '失败' }}
          </NTag>
        </div>
        <p class="muted">{{ log.actorName }} · {{ formatDate(log.createdAt) }}</p>
        <NButton text type="primary" @click="details(log)">查看操作详情</NButton>
      </article>
      <NEmpty v-if="!items.length && !loading" description="暂无操作记录" />
    </div>
    <div class="pagination-row">
      <span>共 {{ total }} 条记录</span>
      <NPagination
        v-model:page="filters.page"
        :page-size="filters.pageSize"
        :item-count="total"
        :page-slot="mobile ? 3 : 7"
        @update:page="load"
      />
    </div>
  </section>
  <NDrawer v-model:show="open" :width="mobile ? '100%' : 480">
    <NDrawerContent title="操作详情" closable>
      <template v-if="selected">
        <dl class="log-details">
          <div>
            <dt>动作</dt>
            <dd>{{ actionLabel(selected.action) }}</dd>
          </div>
          <div>
            <dt>操作者</dt>
            <dd>{{ selected.actorName }}</dd>
          </div>
          <div>
            <dt>时间</dt>
            <dd>{{ formatDate(selected.createdAt) }}</dd>
          </div>
          <div>
            <dt>操作对象</dt>
            <dd>{{ resourceLabel(selected.resource) }} #{{ selected.targetId }}</dd>
          </div>
          <div>
            <dt>结果</dt>
            <dd>{{ selected.result === 'success' ? '成功' : '失败' }}</dd>
          </div>
          <div v-if="selected.backupRef">
            <dt>备份引用</dt>
            <dd>{{ selected.backupRef }}</dd>
          </div>
          <div>
            <dt>摘要</dt>
            <dd>
              <pre>{{
                typeof selected.detail === 'string' ? selected.detail : JSON.stringify(selected.detail, null, 2)
              }}</pre>
            </dd>
          </div>
        </dl>
      </template>
    </NDrawerContent>
  </NDrawer>
</template>
