# PHP 业务后端

后端采用 PHP 8.4、PDO 与 MySQL，前端部署方式及完整初始化步骤见 [根 README](../README.md)。本目录不包含实际账号、数据库密码、私钥或运行数据；每个部署环境需要自行准备配置和管理员。

## 环境与配置

必需扩展：PDO、PDO MySQL、OpenSSL、mbstring、Zip；建议启用 GMP 提高 JOSE 性能，SQLite 测试需要 PDO SQLite。按 `composer.lock` 执行 `composer install --no-dev --prefer-dist`，不要为部署重新解析依赖版本。

`SHORTLINK_CONFIG` 指向 Web root 之外的 PHP 配置文件，结构见 `config.example.php`。正式 `app.base_url` 使用 HTTPS，`allowed_origins` 使用不带路径的完整 origin，开启安全 Cookie；配置、RSA 私钥和存储目录均不公开。生产 Nginx root 仅指向 `server/public`，`/admin/` 映射前端 `dist/`。

数据库使用独立库和最小权限账号、InnoDB 与 utf8mb4。短码使用独立大小写敏感列。运行前在实际 MySQL 版本的隔离库验证建表、查询和事务；不从客户端版本推断数据库兼容性。

执行 `php server/bin/init.php --migrate-only` 初始化结构，再执行 `php server/bin/init.php` 创建初始管理员。Linux 交互密码不回显；Windows 使用受控进程环境提供初始化材料。已有管理员不会被初始化程序覆盖，仓库没有默认登录密码。

## 业务与权限

每次查询、详情、修改、统计、删除、恢复、导出和下载都检查真实会话、角色和记录归属。总管理员管理项目全部短链及子账号，成员完整管理自己的短链。禁用账号不自动停用其短链；重置密码、停用账号和本人改密会撤销相应会话。

短码全局唯一且区分大小写；创建后不能改码，回收站继续占码。有效目标的 GET 返回302，在事务内递增累计和北京时间日统计；HEAD 不计数。空目标、禁用、缺失状态页分别使用200、410、404，均不计数并禁止缓存。

登录会话固定30天绝对期限，普通访问不延长。JSON API 采用 Compact JWE 请求与响应、CSRF、会话绑定和防重放；这不替代 HTTPS。bootstrap、health 与授权文件下载是协议例外。幂等响应使用 AES-GCM 封存，请求摘要使用 HMAC，结果确认窗口为24小时。轮换密钥须保留覆盖该窗口的旧 kid，失去密钥时不能为确认结果而重执副作用。

列表启停调用 `links/status`，仅提交 `id`、布尔 `enabled`；普通编辑省略 `enabled` 时保留现态。删除每次验证操作者当前密码，失败限速；先生成实际受影响数据的持久备份并验证摘要，再软删除和写审计。审计不记录密码、令牌或完整敏感请求正文。

Excel 导出为真实 XLSX，权限和筛选与查询一致，防止单元格公式注入。下载令牌固定5分钟、绑定账号与会话且只能使用一次；发送结束后删除临时文件。Nginx 访问日志应只记录方法与路径，避免写入下载查询参数。

## 清理与备份

按部署环境安排每小时执行 `server/bin/maintenance.php`，示例 unit 位于 `deploy/`。程序分批清理失效会话、过期限流、24小时以上的幂等操作、过期 nonce/challenge 及临时导出，保留业务、审计、日统计、迁移资料和删除恢复备份。

临时导出清理仅作用于本项目受保护的 `exports` 目录和受控随机文件名，拒绝符号链接及异常路径。已使用或过期下载预留发送缓冲，孤儿文件按过期规则清理。

`deploy/backup-database.sh --daily` 在新备份 gzip 校验通过后，仅轮换 `daily-` 文件，默认保留最近30份；无参数或 `--checkpoint` 生成手动恢复点。手动恢复点、历史文件及删除恢复备份不自动轮换。脚本和 unit 的路径、账号、客户端程序、私有连接配置须按自己的环境调整，不能直接使用样例执行数据操作。

`renew-ip-certificate.py` 是可选 IP 证书部署参考。`203.0.113.10` 为文档保留的示例 IP，使用前必须修改地址及目标路径；普通域名部署无需启用此脚本，可由自己的证书管理工具维护域名证书。若采用宝塔接入标志分支，先核实重载目标。无论采用哪种方式，都需要自行验证真实临期续期与失败恢复。

## YOURLS 只读迁移与恢复

`server/bin/import-yourls.php` 通过 `YOURLS_SOURCE_CONFIG` 指向的外部配置读取旧库；字段为 `dsn`、`user`、`password`、`table`、`source_id`、`owner_id`、`timezone`。源连接只读事务执行 SELECT，新平台使用独立目标库。

默认 dry-run，显式 `--apply` 才写入；整批检查冲突和不合法数据，保留短码、标题、目标、创建时间和累计次数。源时间时区必须正确设置，历史日统计不能从累计次数推算。源与目标不能是同一实例的同一数据库。

同一来源和短码重复导入会跳过，不覆盖新平台修改或点击，因此不构成增量同步。正式切换应冻结旧平台写入、完成新旧备份、最终导入和逐字段对账，再切域名。若目标已有自己的业务数据，应另行设计受控增量方案，不能用旧库总数覆盖新库。

`server/bin/restore-backup.php <备份引用>` 默认检查环境与目标；`--apply` 仅恢复仍在回收站且身份匹配的记录，保留当前点击。代码回退不能替代业务数据回迁。

## 验证与源码范围

在项目根目录执行 `php server/tests/<测试文件>`。`integration.php`、`crypto-test.php`、`public-pages.php`、`maintenance.php`、`migration.php`、`title-test.php` 和 Python 备份轮换测试覆盖相应功能。测试生成的库、密钥及导出位于忽略目录，不属于业务数据。

`integration.php` 可通过 `SHORTLINK_TEST_CONFIG` 使用已准备的独立空 MySQL 测试库；禁止指向正式库。合成迁移和加密测试需要 PDO SQLite、OpenSSL 配置可用；Windows 必要时按 PHP 安装配置 `OPENSSL_CONF`。测试可能需要允许 CLI 的 `proc_open`。

`tests/crypto-http.mjs` 需要已启动的 loopback 隔离完整服务、根 pnpm 依赖中的 `jose`，以及不提交的 `work/local-test-identity.json`。通过 `SHORTLINK_TEST_URL` 指定服务，仅允许127.0.0.1；不得直接用于正式环境。

源码交付保留 PHP 入口、类、CLI、配置示例、依赖声明与锁文件及必要部署参考；`vendor/`、实际配置、私钥、数据库、备份、导出和日志均不提交。前端与根 workspace 一起保留，生产静态文件可重新构建。
