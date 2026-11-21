# 产品与接口约定

本文件描述公开源码中的通用业务规则和接口，不包含任何实际部署或业务数据。

## 角色与资源

总管理员管理项目全部短链和子账号，支持新增子账号、重置密码、启停和转交归属。成员完整管理自己创建的短链：新增、查询、编辑、启停、软删除、恢复、统计、导出和二维码。

服务端按真实会话与 `owner_id` 校验数据范围，不接受客户端自报角色或归属；导出和下载仍重新检查权限。账号停用不会自动停用其短链，密码重置、账号停用和本人改密会撤销相应会话。

## 短码、统计与界面

随机码为安全随机的5位小写英文字母；自定义码允许3–32位字母、数字、下划线和短横线，全站唯一且区分大小写。系统保留管理、API、健康检查等路径，回收站继续占码；创建后不改码，编辑目标不改变已分享地址及二维码。旧码迁移按原文保留，并允许合法的旧系统短码长度。

有效目标的 GET 返回302，事务内增加累计和北京时间日统计；HEAD不计数。目标可留空并显示开发中页面200；禁用页面410，不存在或已删除页面404。短链与状态页禁止缓存。访问次数不是独立访客人数。

后台采用中文青绿主题，PC表格和手机卡片布局。列表支持搜索、状态及归属筛选、分页，以及最新创建、累计访问、今日访问排序。操作显示文字，详情抽屉支持蒙层、关闭和Esc，背景宽度保持稳定。手机详情与二维码分页；二维码由浏览器本地生成，可下载1024/2048/4096像素PNG和SVG。

非空目标可以自动获取标题，用户手填不被较晚响应覆盖。服务端逐跳验证公网HTTP(S)地址并固定DNS解析结果，禁止内网、保留地址和非标准端口，限制响应体、超时与跳转次数；失败不阻断手填或保存。

## 会话、删除与导出

会话固定从成功登录计算30天绝对截止，普通访问不延长。Cookie为HttpOnly，正式环境使用Secure与HTTPS。JSON API采用双向Compact JWE、会话绑定、CSRF与防重放，bootstrap、health和授权文件下载除外。

每次删除重新输入当前密码，先生成实际受影响数据的可恢复备份，再软删除并关联审计。正确密码不消耗失败额度，错误确认限流。短链禁用仅需一次确认弹窗，启用可直接执行。业务审计不记录密码、哈希、令牌或完整敏感请求。

导出为真实XLSX，权限和筛选与列表一致并防止公式注入。下载令牌绑定会话与账号、固定5分钟且单次使用；发送结束清理文件，定时维护清理过期凭证和孤儿导出。

## API 契约

管理入口为 `/admin/`，短链为 `/{code}`，`/{code}+` 跳转到已登录详情。业务JSON API使用 **POST** `/api/<action>`，`Content-Type: application/jose`；解密后的成功信封为 `{code:'0000',message:'',data:...}`，错误为 `{code:字符串,message:中文,data:null}`，同时返回相应HTTP状态。

公开 GET `/api/bootstrap` 提供公钥发现、登录挑战和公开配置。协议实现位于 `server/src/Crypto.php` 与 `src/service/shortlink-crypto.ts`；前端 `api<T>(action:string,data?:object):Promise<T>` 封装加解密、Cookie、CSRF及错误处理。

| action | 请求与主要结果 |
| --- | --- |
| `auth/login` | `{username,password}` → `{user,csrfToken}` |
| `auth/me` | `{}` → `{user,csrfToken}` |
| `auth/logout` | 撤销当前会话 |
| `auth/password` | `{currentPassword,newPassword}` |
| `links/list` | `{page,pageSize,search,status,ownerId?,sort,order}` → `{items,total,page,pageSize,summary}` |
| `links/create` | `{title,targetUrl,mode:'random'|'custom',code?}` → Link |
| `links/title` | `{targetUrl}` → `{title}`，要求登录 |
| `links/update` | `{id,title,targetUrl,enabled?}` → Link，省略enabled保持现态 |
| `links/status` | `{id,enabled:boolean}` → Link，仅改状态 |
| `links/detail` | `{id}`或`{code}` → `{link,dailyClicks:[{date,clicks}]}` |
| `links/delete` | `{id,password}` → `{id,backupRef}` |
| `links/restore` | `{id}` → Link |
| `links/transfer` | `{id,ownerId}` → Link，仅管理员 |
| `users/list` | `{page?,pageSize?,search?}` → `{items,total}` |
| `users/create` | `{username,displayName,password}` → User |
| `users/update` | `{id,displayName,enabled}` → User |
| `users/reset-password` | `{id,password}` → `{id}` |
| `logs/list` | `{page,pageSize,search?,action?,result?,dateFrom?,dateTo?}` → `{items,total}` |
| `links/export` | 与列表一致的筛选 → `{downloadToken}` |

列表 `status` 可取 `all`、`active`、`disabled`、`trash`；`sort` 可取 `created_at`、`clicks`、`today_clicks`；`order` 可取 `asc`、`desc`。统计为 `{links,clicks,todayClicks}`。日志日期使用北京时间 `YYYY-MM-DD`。

授权文件通过 GET `/api/download?token=...` 下载，不使用业务JWE响应包装；仍要求有效会话、单次令牌与数据权限。访问日志不能记录查询参数。

```ts
type User = {
  id: number;
  username: string;
  displayName: string;
  role: 'admin' | 'member';
  enabled: boolean;
  createdAt: string;
};

type Link = {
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
};
```

Log字段为 `id,actorName,action,resource,targetId,result,detail,backupRef,createdAt`。跨账号或越权访问通过HTTP403/404拒绝，不能依靠前端按钮隐藏实现授权。

## 维护边界

幂等缓存响应AES-GCM封存，请求摘要HMAC，确认窗口24小时；旧kid保留至少覆盖该窗口。定时清理只处理失效运行状态和临时导出，不清业务、审计、日统计、迁移资料或删除恢复备份。

日常 `daily-` 数据库备份默认保留最近30份，成功校验新备份后才轮换；手动checkpoint及历史恢复点保留。YOURLS迁移默认只读预检，重复导入跳过已登记项，不是自动增量同步。部署和迁移均需独立备份、目标环境验证与明确范围。
