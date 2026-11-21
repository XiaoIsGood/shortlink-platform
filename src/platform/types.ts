export interface PlatformUser {
  id: number;
  username: string;
  displayName: string;
  role: 'admin' | 'member';
  enabled: boolean;
  createdAt: string;
}
export interface ShortLink {
  id: number;
  code: string;
  title: string;
  targetUrl: string;
  shortUrl: string;
  clicks: number;
  todayClicks: number;
  enabled: boolean;
  deletedAt: string | null;
  ownerId: number;
  ownerName: string;
  createdAt: string;
  updatedAt: string;
}
export interface LinkList {
  items: ShortLink[];
  total: number;
  page: number;
  pageSize: number;
  summary: { links: number; clicks: number; todayClicks: number };
}
export interface LinkDetail {
  link: ShortLink;
  dailyClicks: { date: string; clicks: number }[];
}
export interface OperationLog {
  id: number;
  actorName: string;
  action: string;
  resource: string;
  targetId: number | string;
  result: string;
  detail: string | Record<string, unknown>;
  backupRef: string | null;
  createdAt: string;
}
export function formatDate(value?: string | null) {
  if (!value) return '—';
  const date = new Date(value.includes('T') ? value : `${value.replace(' ', 'T')}+08:00`);
  return Number.isNaN(date.valueOf())
    ? value
    : date.toLocaleString('zh-CN', {
        timeZone: 'Asia/Shanghai',
        hour12: false,
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit'
      });
}
export const numberText = (value: number) => new Intl.NumberFormat('zh-CN').format(value || 0);
export const errorText = (error: unknown) => (error instanceof Error ? error.message : '操作未完成，请稍后重试。');
