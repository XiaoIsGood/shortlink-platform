# 短链工作台

本项目使用 ChatGPT 6.1sol 生成。

一个可自行部署的 PHP 短链接平台，提供中文管理界面、手机适配、账号隔离、访问统计与高清二维码。仓库提供可维护源码和部署参考；需要自行准备域名、HTTPS、数据库、密钥及管理员账号。

## 功能

- 总管理员管理全部短链、创建子账号、停用账号、重置密码和转交短链归属；子账号完整管理自己的短链，权限由服务端校验。
- 随机生成 5 位小写字母短码，或自定义短码；短码全站唯一、区分大小写，修改目标不改变已分享地址。
- 支持自动获取网页标题；目标网址可留空，显示统一的“项目开发中”页面。禁用和不存在状态页采用相同视觉风格。
- 有效短链使用 **302 跳转并禁止缓存**，记录累计访问和北京时间今日访问；支持今日访问最多排序，HEAD 请求不计数。
- 详情在侧边抽屉展示，支持复制和打开；手机端提供详情与二维码分页。
- 二维码在浏览器本地生成，支持 1024、2048、4096 像素 PNG 和 SVG 下载。
- 真实 Excel `.xlsx` 导出，沿用查询权限与筛选；一次性下载令牌绑定账号和会话，下载后清理临时文件。
- 30 天绝对期限登录会话，退出、改密和停用后撤销；JSON API 使用双向 Compact JWE、CSRF 与防重放机制，仍须使用 HTTPS。
- 删除前重新输入当前密码，并为受影响数据生成可恢复备份；提供回收站、恢复和管理员操作日志。
- 运行状态分批清理、日常数据库备份轮换，以及默认只读预检的 YOURLS 离线迁移工具。

## 技术栈与要求

| 部分     | 技术或要求                                                              |
| -------- | ----------------------------------------------------------------------- |
| 后端     | PHP 8.4、PDO、MySQL / InnoDB、utf8mb4                                   |
| PHP 扩展 | PDO MySQL、OpenSSL、mbstring、Zip；建议 GMP，SQLite 测试另需 PDO SQLite |
| 前端     | Vue 3、TypeScript、Naive UI、UnoCSS、Soybean Admin 基础布局             |
| 构建     | Node.js 20.19+、固定 pnpm 12.10.1                                       |
| 依赖锁   | 根 `pnpm-lock.yaml` 与 `server/composer.lock`                           |

PHP 语法与依赖按 8.4 开发；部署前请在实际 MySQL 版本及独立测试库中验证。前端构建需要 Node.js，生产静态页面不需要常驻 Node.js 服务。

## 安装与构建

从仓库根目录执行，保留完整 pnpm workspace 和 `packages/`：

```sh
pnpm install --frozen-lockfile
composer install --working-dir=server --no-dev --prefer-dist --no-interaction
pnpm typecheck
pnpm build
```

构建产物为 `dist/`。二维码库通过 `public/qr/` 的本地静态文件提供，不使用外部二维码服务。

## 配置、密钥与初始化

先创建独立数据库和最小权限数据库账号。将 `server/config.example.php` 复制到网站公开目录之外，配置以下字段：

- `app.base_url`：正式短链根地址，例如 `https://short.example.com`，不带 `/admin/`。
- `app.allowed_origins`：允许的完整 origin，例如 `https://short.example.com`，不带路径。
- `app.storage_dir`：PHP-FPM 可写的私有存储目录。
- `db`：新平台独立数据库的 DSN、用户和密码。
- `crypto.active_kid` 与 `crypto.keys`：当前密钥标识和对应 RSA 私钥路径。

以下 Linux 示例假定 PHP-FPM 运行用户及组为 `www`；请先按自己的服务配置调整。私钥和实际配置均不放进 Web root：

```sh
sudo install -d -m 0750 -o root -g www /etc/shortlink-platform
sudo install -d -m 0750 -o root -g www /srv/shortlink-private/keys
sudo install -d -m 0700 -o www -g www /srv/shortlink-private/storage
sudo openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 \
  -out /srv/shortlink-private/keys/api.pem
sudo chown root:www /srv/shortlink-private/keys/api.pem
sudo chmod 0640 /srv/shortlink-private/keys/api.pem
sudo install -m 0640 -o root -g www server/config.example.php \
  /etc/shortlink-platform/config.php
```

编辑私有配置后初始化结构及管理员：

```sh
sudo env SHORTLINK_CONFIG=/etc/shortlink-platform/config.php \
  php server/bin/init.php --migrate-only
sudo env SHORTLINK_CONFIG=/etc/shortlink-platform/config.php \
  php server/bin/init.php
```

Linux 交互初始化会询问账号和不回显的密码。Windows 需要通过受控进程环境提供 `SHORTLINK_ADMIN_USER`、`SHORTLINK_ADMIN_PASSWORD`；不要把真实密码写进命令行参数、源码或历史记录。**项目没有默认密码，也没有公开注册。** 初始化遇到已有管理员会保留原账号。

密钥应独立备份。更换 `active_kid` 时至少保留覆盖 24 小时幂等确认窗口的旧密钥，避免影响结果确认。

## Nginx 与宝塔部署

示例项目目录为 `/www/wwwroot/short.example.com`。正式站点必须使用 HTTPS，运行目录仅指向：

```text
/www/wwwroot/short.example.com/server/public
```

将 `/admin/` 映射到项目的 `dist/`，其余业务路径进入 `server/public/index.php`。只执行该前控制器，禁止从 Web 直接访问其他 PHP 文件、源码、`vendor`、实际配置和存储目录。为 PHP-FPM 设置 `SHORTLINK_CONFIG`，并核对 Nginx worker 对项目 socket 的访问权限。

宝塔配置合并参考见 [Nginx 示例](server/deploy/nginx-baota.conf.example)。替换示例域名、目录、PHP 版本与 socket，并保留自己的证书及 ACME 验证设置。合并前备份本站配置，先运行 `nginx -t`，通过后平滑重载。

后台 HTML 使用 `no-store`，带内容哈希的资源可长期缓存，未带哈希的二维码脚本重新验证。短链与辅助跳转保持 302 和 `no-store`。访问日志使用不含查询参数的格式，避免记录一次性下载令牌。`server/deploy/` 中的 systemd、MySQL 和 IP 证书文件均为部署参考，使用前必须按自己的环境核对路径、用户和参数；`203.0.113.10` 是文档保留的示例 IP，不能直接用于部署。普通域名部署无需启用 IP 证书续期脚本。

正式管理入口为 `https://short.example.com/admin/`，短链为 `https://short.example.com/{code}`。本地开发另用 `app.env=local`、loopback 地址及独立数据库，允许的本地 origin 必须显式配置；不能通过关闭正式 HTTPS 或安全 Cookie 来适配本地环境。

## 维护与数据迁移

- 每小时调用 `server/bin/maintenance.php`，分批清理失效运行状态和临时导出，不清理业务数据、审计或删除恢复备份。
- `backup-database.sh --daily` 仅轮换日常 `daily-` 备份，默认保留最近 30 份；新备份通过 gzip 校验后才轮换。无参数或 `--checkpoint` 生成手动恢复点，历史文件及手动恢复点保留。先修改脚本中的数据库客户端及私有配置路径。
- `server/bin/import-yourls.php` 通过外部 `YOURLS_SOURCE_CONFIG` 读取源库，默认 dry-run，`--apply` 才写入新库。保留短码、标题、目标、创建时间和累计点击，源库只读。重复导入跳过已登记记录，**不是增量同步**；正式切换前应冻结源写入并完成最终对账与备份。
- `server/bin/restore-backup.php` 默认检查备份，`--apply` 才恢复符合条件的回收站记录。代码回退不能替代数据库恢复。

更多后端说明见 [server/README.md](server/README.md)，业务规则和 API 见 [docs/project.md](docs/project.md)。

## 验证

使用准备好的独立测试环境，不能将测试配置指向正式业务库：

```sh
pnpm typecheck
pnpm build
php server/tests/integration.php
php server/tests/crypto-test.php
php server/tests/public-pages.php
php server/tests/maintenance.php
php server/tests/migration.php
php server/tests/title-test.php
php server/tests/search-test.php
python3 server/tests/backup-rotation.py
```

集成、加密、维护及合成迁移测试需要 PDO SQLite；集成测试也支持通过 `SHORTLINK_TEST_CONFIG` 指向已准备的独立空 MySQL 测试库。跨语言 HTTP 测试另需隔离服务与本地测试身份，具体要求见后端说明。桌面手机视口检查不能替代真实 iOS/Android 验收；上线前应在自己的运行环境验证权限、备份恢复、证书续期和容量。

`search-test.php` 默认使用 SQLite 内存库，覆盖中文和 emoji 标题、短码大小写、网址、`%_!` 字面匹配、分页汇总及账号归属隔离。MySQL 回归可将 `SHORTLINK_SEARCH_TEST_CONFIG` 指向独立测试库的 PHP 配置；脚本仅使用当前连接的三张临时表，结束时删除，不执行迁移。另支持 `SHORTLINK_SEARCH_TEST_ROOT` 指定项目根目录、`SHORTLINK_SEARCH_TEST_APP` 指定候选 `App.php`，用于对照修复前后的相同测试。MySQL 短码列的 ASCII 字符集与 UTF-8 搜索参数需显式兼容；仅通过 SQLite 不能代替实际 MySQL 验证。

## 来源与许可证

AI 生成说明不替代第三方开源来源及许可证。本项目保留根 [MIT 许可证](LICENSE)；前端基础来自 [Soybean Admin](https://github.com/soybeanjs/soybean-admin)，固定基线为 v2.3.0，版本记录见 `template-origin.json` 与 `docs/reuse/upstream.json`。

二维码依赖 [qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator) 2.0.4，作者 Kazuhiko Arase，MIT 文本和来源声明见 `public/qr/`。ACME 辅助代码保留相邻的 `acme-tiny` 许可证。其他依赖按各自许可证使用。
