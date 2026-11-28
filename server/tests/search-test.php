<?php

declare(strict_types=1);

$searchTestRoot = getenv('SHORTLINK_SEARCH_TEST_ROOT') ?: dirname(__DIR__, 2);
require rtrim($searchTestRoot, '/\\') . '/server/bootstrap.php';

use Shortlink\{App, Auth, Database};

final class SearchTestFailure extends RuntimeException
{
}

$assertions = 0;
function searchCheck(bool $condition, string $label): void
{
    global $assertions;
    if (!$condition) {
        throw new SearchTestFailure($label);
    }
    $assertions++;
}

function searchIds(array $result): array
{
    $ids = array_column($result['items'], 'id');
    sort($ids);
    return $ids;
}

/**
 * 可通过 SHORTLINK_SEARCH_TEST_CONFIG 指向现有 PHP 配置，仅使用其中的 db 配置。
 * 三张同名临时表仅对本连接可见；不迁移、不查询或修改任何持久业务表。
 */
function runSearchTest(): string
{
    // 可在同一数据库上对照原版与候选 App.php；此时 App 类尚未自动加载。
    $appPath = getenv('SHORTLINK_SEARCH_TEST_APP');
    if ($appPath) {
        if (!is_file($appPath)) {
            throw new SearchTestFailure('指定的 App 候选不存在');
        }
        require_once $appPath;
    }
    $config = [
        'app' => ['base_url' => 'https://search-test.invalid'],
        'db' => ['dsn' => 'sqlite::memory:'],
    ];
    $configPath = getenv('SHORTLINK_SEARCH_TEST_CONFIG');
    if ($configPath) {
        $loaded = require $configPath;
        if (!is_array($loaded) || !isset($loaded['db']['dsn'])) {
            throw new SearchTestFailure('测试配置缺少 db.dsn');
        }
        $config['db'] = $loaded['db'];
        unset($loaded);
    }
    $db = new Database($config);
    $mysql = $db->driver === 'mysql';
    $created = [];
    try {
        if (!$mysql) {
            // SQLite 默认 LIKE 忽略 ASCII 大小写；本测试连接按正式 ascii_bin 短码契约验证。
            $db->pdo->exec('PRAGMA case_sensitive_like=ON');
        }
        $temporary = $mysql ? 'CREATE TEMPORARY TABLE ' : 'CREATE TEMP TABLE ';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $code = $mysql
            ? 'VARCHAR(200) CHARACTER SET ascii COLLATE ascii_bin'
            : 'VARCHAR(200) COLLATE BINARY';
        $tables = [
            'sl_users' => '(id BIGINT PRIMARY KEY, username VARCHAR(64) NOT NULL, display_name VARCHAR(160) NOT NULL, password_hash VARCHAR(255) NOT NULL, role VARCHAR(16) NOT NULL, enabled INTEGER NOT NULL, created_at VARCHAR(30) NOT NULL, updated_at VARCHAR(30) NOT NULL)',
            'sl_links' => "(id BIGINT PRIMARY KEY, code $code NOT NULL, title VARCHAR(500) NOT NULL, target_url TEXT NOT NULL, owner_id BIGINT NOT NULL, clicks BIGINT NOT NULL, enabled INTEGER NOT NULL, deleted_at VARCHAR(30) NULL, created_at VARCHAR(30) NOT NULL, updated_at VARCHAR(30) NOT NULL)",
            'sl_daily_clicks' => '(link_id BIGINT NOT NULL, date VARCHAR(10) NOT NULL, clicks BIGINT NOT NULL, PRIMARY KEY(link_id,date))',
        ];
        foreach ($tables as $name => $definition) {
            $db->pdo->exec($temporary . $name . ' ' . $definition . $suffix);
            $created[] = $name;
        }

        $clock = 1763700000;
        $auth = new Auth($db, $config, static fn () => $clock);
        $app = new App($db, $auth, $config);
        $now = $app->now();
        $today = substr($now, 0, 10);
        foreach ([[1, 'admin', '总管理员', 'admin'], [2, 'member-a', '成员甲', 'member'], [3, 'member-b', '成员乙', 'member']] as $user) {
            $db->run(
                'INSERT INTO sl_users (id,username,display_name,password_hash,role,enabled,created_at,updated_at) VALUES (?,?,?,?,?,1,?,?)',
                [$user[0], $user[1], $user[2], 'unused-synthetic-password-hash', $user[3], $now, $now],
            );
        }
        $fixtures = [
            [1, 'CaseKey', '中文活动🚀 50%_!', 'https://example.invalid/path/a?literal=%25_!', 2, 10, 1, null, 3],
            [2, 'casekey', '中文活动 乙专属', 'https://example.invalid/other', 3, 20, 1, null, 4],
            [3, 'UrlOnly', '普通标题', 'https://example.invalid/unique-path', 2, 30, 1, null, 5],
            [4, 'Punct', '折扣 %_! 独立', 'https://example.invalid/discount', 2, 40, 1, null, 6],
            [5, 'Decoy', '折扣 50ABX 普通', 'https://example.invalid/decoy', 3, 50, 1, null, 7],
            [6, 'TrashKey', '中文活动🚀 已删除', 'https://example.invalid/trash', 2, 60, 1, $now, 8],
            [7, 'Disabled', '中文活动 暂停', 'https://example.invalid/disabled', 2, 70, 0, null, 9],
        ];
        foreach ($fixtures as $row) {
            $db->run(
                'INSERT INTO sl_links (id,code,title,target_url,owner_id,clicks,enabled,deleted_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
                [...array_slice($row, 0, 8), $now, $now],
            );
            $db->run('INSERT INTO sl_daily_clicks (link_id,date,clicks) VALUES (?,?,?)', [$row[0], $today, $row[8]]);
            // 防止今日统计将其他日期的点击也计入。
            $db->run('INSERT INTO sl_daily_clicks (link_id,date,clicks) VALUES (?,?,?)', [$row[0], '2000-01-01', 1000]);
        }
        $admin = ['user' => ['id' => 1, 'role' => 'admin']];
        $memberA = ['user' => ['id' => 2, 'role' => 'member']];
        $memberB = ['user' => ['id' => 3, 'role' => 'member']];
        $query = static fn (array $data = [], ?array $context = null): array => $app->dispatch('links/list', $data, $context ?? $admin);

        $all = $query();
        searchCheck(searchIds($all) === [1, 2, 3, 4, 5, 7], '空关键词默认排除回收站');
        searchCheck($all['summary'] === ['links' => 6, 'clicks' => 220, 'todayClicks' => 34], '未筛选统计只计当日且排除回收站');
        $chinese = $query(['search' => '中文活动']);
        searchCheck(searchIds($chinese) === [1, 2, 7], '中文标题匹配');
        searchCheck($chinese['total'] === 3 && $chinese['summary'] === ['links' => 3, 'clicks' => 100, 'todayClicks' => 16], '中文搜索统计与列表范围一致');
        searchCheck(searchIds($query(['search' => '🚀'])) === [1], 'emoji 标题匹配');
        foreach (['不存在标题', '🧪'] as $missing) {
            $empty = $query(['search' => $missing]);
            searchCheck($empty['items'] === [] && $empty['total'] === 0, '中文或 emoji 未命中返回空列表');
            searchCheck($empty['summary'] === ['links' => 0, 'clicks' => 0, 'todayClicks' => 0], '未命中统计为零');
        }
        searchCheck(searchIds($query(['search' => 'CaseKey'])) === [1], '英文短码大写匹配区分大小写');
        searchCheck(searchIds($query(['search' => 'casekey'])) === [2], '英文短码小写匹配区分大小写');
        searchCheck(searchIds($query(['search' => 'unique-path'])) === [3], '目标 URL 搜索');
        foreach (['%', '_', '!', '%_!'] as $literal) {
            $literalIds = searchIds($query(['search' => $literal]));
            searchCheck(
                $literalIds === [1, 4],
                'LIKE 字面匹配 ' . $literal . '，synthetic IDs=' . implode(',', $literalIds),
            );
        }
        searchCheck(searchIds($query(['search' => '50%_!'])) === [1], '组合特殊字符不匹配相似普通文本');
        $page = $query(['search' => '中文活动', 'page' => 2, 'pageSize' => 1, 'sort' => 'clicks', 'order' => 'asc']);
        searchCheck(searchIds($page) === [2] && $page['page'] === 2 && $page['pageSize'] === 1, '搜索排序分页');
        searchCheck($page['total'] === 3 && $page['summary'] === $chinese['summary'], '分页不截断筛选统计');
        searchCheck(searchIds($query(['search' => '中文活动'], $memberA)) === [1, 7], '成员甲仅见自己匹配记录');
        searchCheck(searchIds($query(['search' => '中文活动'], $memberB)) === [2], '成员乙仅见自己匹配记录');
        searchCheck($query(['search' => '乙专属'], $memberA)['total'] === 0, '关键词不能越权读取他人标题');
        searchCheck(searchIds($query(['search' => '中文活动', 'ownerId' => 3], $memberA)) === [1, 7], '成员自报 ownerId 不扩大权限');
        $owner = $query(['search' => '中文活动', 'ownerId' => 2]);
        searchCheck(searchIds($owner) === [1, 7] && $owner['summary'] === ['links' => 2, 'clicks' => 80, 'todayClicks' => 12], '管理员归属筛选与统计');
        searchCheck(searchIds($query(['search' => '中文活动', 'status' => 'active'])) === [1, 2], '搜索叠加启用筛选');
        searchCheck(searchIds($query(['search' => '中文活动', 'status' => 'disabled'])) === [7], '搜索叠加禁用筛选');
        searchCheck(searchIds($query(['search' => '🚀', 'status' => 'trash'])) === [6], '回收站中文或 emoji 搜索');
        return $db->driver;
    } finally {
        foreach (array_reverse($created) as $name) {
            // 明确限定临时表，禁止持久表回退。
            $drop = $mysql ? 'DROP TEMPORARY TABLE IF EXISTS ' . $name : 'DROP TABLE IF EXISTS temp.' . $name;
            $db->pdo->exec($drop);
        }
    }
}

try {
    $driver = runSearchTest();
    echo "搜索回归通过：{$assertions} 项，驱动 {$driver}。\n";
} catch (Throwable $error) {
    // 不输出 SQL 参数、配置内容、业务记录或不可控异常正文。
    $detail = $error instanceof SearchTestFailure ? $error->getMessage() : get_class($error) . '/' . (string) $error->getCode();
    if ($error instanceof PDOException && isset($error->errorInfo[1])) {
        $detail .= '/' . (string) $error->errorInfo[1];
    }
    fwrite(STDERR, "搜索回归失败：$detail\n");
    exit(1);
}
