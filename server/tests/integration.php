<?php

declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
use Shortlink\{Database, Auth, App, HttpError};

function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
}
function rejects(callable $callback, string $code): void
{
    try {
        $callback();
    } catch (HttpError $error) {
        check($error->businessCode === $code, 'expected ' . $code . ', got ' . $error->businessCode);
        return;
    }
    throw new RuntimeException('FAIL: expected ' . $code);
}
$directory = dirname(__DIR__, 2) . '/work/backend-test-' . bin2hex(random_bytes(6));
mkdir($directory, 0700, true);
$config = [
    'app' => [
        'base_url' => 'http://127.0.0.1:18860',
        'env' => 'local',
        'storage_dir' => $directory,
        'cookie_name' => 'sl_test',
        'secure_cookie' => false,
    ],
    'db' => ['dsn' => 'sqlite:' . $directory . '/app.sqlite'],
];
if (getenv('SHORTLINK_TEST_CONFIG')) {
    $config = require getenv('SHORTLINK_TEST_CONFIG');
    $config['app']['storage_dir'] = $directory;
}
$db = new Database($config);
$db->migrate();
if ($db->one('SELECT id FROM sl_users LIMIT 1')) {
    throw new RuntimeException('测试库必须为空。');
}
$clock = 1763700000;
$auth = new Auth($db, $config, function () use (&$clock) {
    return $clock;
});
$app = new App($db, $auth, $config);
$password = bin2hex(random_bytes(12)) . 'Aa1';
$now = $app->now();
$db->run(
    'INSERT INTO sl_users(username,display_name,password_hash,role,enabled,created_at,updated_at) VALUES(?,?,?,\'admin\',1,?,?)',
    ['admin', '总管理员', password_hash($password, PASSWORD_DEFAULT), $now, $now],
);
$adminToken = $auth->login('admin', $password, false)['token'];
$admin = $auth->current($adminToken);
check($admin !== null, 'login');
$long = str_repeat('A', 72) . '1234567890';
if (in_array('argon2id', password_algos(), true)) {
    $longHash = $auth->hashPassword($long);
    check(
        password_verify($long, $longHash) && !password_verify(str_repeat('A', 72) . '9999999999', $longHash),
        'long password suffix not truncated',
    );
} else {
    rejects(fn () => $auth->hashPassword($long), 'PASSWORD_TOO_LONG');
}
$a = $app->dispatch(
    'users/create',
    [
        'username' => 'member-a',
        'displayName' => '成员甲',
        'password' => $password,
    ],
    $admin,
);
$b = $app->dispatch(
    'users/create',
    [
        'username' => 'member-b',
        'displayName' => '成员乙',
        'password' => $password,
    ],
    $admin,
);
$aToken = $auth->login('member-a', $password, false)['token'];
$bToken = $auth->login('member-b', $password, false)['token'];
$ca = $auth->current($aToken);
$cb = $auth->current($bToken);
$confirmationBucket = 'confirm:' . $ca['user']['id'] . ':' . ($_SERVER['REMOTE_ADDR'] ?? 'cli');
for ($i = 0; $i < 12; $i++) {
    $auth->verifyPassword($ca, $password);
}
check(
    !$db->one('SELECT bucket FROM sl_rate_limits WHERE bucket=?', [$confirmationBucket]),
    'successful confirmations do not consume failure quota',
);
for ($i = 0; $i < 9; $i++) {
    rejects(fn () => $auth->verifyPassword($ca, 'wrong'), 'PASSWORD_INCORRECT');
}
$auth->verifyPassword($ca, $password);
check(
    !$db->one('SELECT bucket FROM sl_rate_limits WHERE bucket=?', [$confirmationBucket]),
    'successful confirmation clears prior failures',
);
for ($i = 0; $i < 10; $i++) {
    rejects(fn () => $auth->verifyPassword($ca, 'wrong'), 'PASSWORD_INCORRECT');
}
rejects(fn () => $auth->verifyPassword($ca, 'wrong'), 'RATE_LIMITED');
rejects(fn () => $auth->verifyPassword($ca, $password), 'RATE_LIMITED');
$clock += 301;
$auth->verifyPassword($ca, $password);
$clock -= 301;
rejects(fn () => $app->dispatch('links/title', ['targetUrl' => 'https://example.com'], null), 'UNAUTHENTICATED');
rejects(fn () => $app->dispatch('links/title', ['targetUrl' => 'http://127.0.0.1/'], $ca), 'TITLE_URL_BLOCKED');
rejects(fn () => $app->dispatch('links/title', ['targetUrl' => ''], $ca), 'INVALID_URL');
$pending = $app->dispatch('links/create', ['title' => '开发中项目', 'targetUrl' => '', 'mode' => 'random'], $admin);
check((bool) preg_match('/^[a-z]{5}$/D', $pending['code']), 'random code five lowercase letters');
check($pending['targetUrl'] === '', 'target may be empty');
check($pending['todayClicks'] === 0 && $pending['clicks'] === 0, 'pending starts with no traffic');
check($app->redirect($pending['code'], 'GET') === null, 'pending does not redirect');
check($app->dispatch('links/detail', ['id' => $pending['id']], $admin)['link']['clicks'] === 0, 'pending not counted');
$pending = $app->dispatch(
    'links/update',
    [
        'id' => $pending['id'],
        'title' => '待上线',
        'targetUrl' => 'https://example.com/live',
        'enabled' => true,
    ],
    $admin,
);
check($app->redirect($pending['code'], 'HEAD') === 'https://example.com/live', 'pending may be published');
$pending = $app->dispatch(
    'links/update',
    [
        'id' => $pending['id'],
        'title' => '待上线',
        'targetUrl' => '',
        'enabled' => true,
    ],
    $admin,
);
check($pending['targetUrl'] === '', 'editing may clear target');
$pending = $app->dispatch(
    'links/update',
    [
        'id' => $pending['id'],
        'title' => '另一个页面的新标题',
        'targetUrl' => 'https://example.com/latest',
        'enabled' => true,
    ],
    $admin,
);
$statusOnly = $app->dispatch(
    'links/status',
    ['id' => $pending['id'], 'enabled' => false, 'title' => '过时标题', 'targetUrl' => 'https://example.com/stale'],
    $admin,
);
check(
    !$statusOnly['enabled'] &&
        $statusOnly['title'] === '另一个页面的新标题' &&
        $statusOnly['targetUrl'] === 'https://example.com/latest',
    'status changes do not overwrite concurrent edits',
);
$pending = $app->dispatch('links/update', ['id' => $pending['id'], 'title' => '保持禁用', 'targetUrl' => ''], $admin);
check(!$pending['enabled'], 'omitted enabled preserves disabled status');
rejects(fn () => $app->dispatch('links/status', ['id' => $pending['id']], $admin), 'INVALID_INPUT');
rejects(fn () => $app->dispatch('links/status', ['id' => $pending['id'], 'enabled' => 1], $admin), 'INVALID_INPUT');
rejects(fn () => $app->dispatch('links/update', ['id' => $pending['id'], 'enabled' => 'true'], $admin), 'INVALID_INPUT');
$link = $app->dispatch(
    'links/create',
    [
        'title' => '中文🚀 =SUM(A1)',
        'targetUrl' => 'https://example.com/path?a=1',
        'mode' => 'custom',
        'code' => 'AbC123',
    ],
    $ca,
);
check($link['ownerId'] === $a['id'], 'owner server-bound');
rejects(fn () => $app->dispatch('links/detail', ['id' => $link['id']], $cb), 'LINK_NOT_FOUND');
check($app->dispatch('links/detail', ['code' => 'AbC123'], $ca)['link']['id'] === $link['id'], 'exact code detail');
rejects(fn () => $app->dispatch('links/detail', ['code' => 'AbC123'], $cb), 'LINK_NOT_FOUND');
rejects(fn () => $app->dispatch('links/detail', ['code' => 'AbC'], $ca), 'LINK_NOT_FOUND');
rejects(
    fn () => $app->dispatch(
        'links/update',
        [
            'id' => $link['id'],
            'title' => 'hack',
            'targetUrl' => 'https://example.com',
            'enabled' => true,
        ],
        $cb,
    ),
    'LINK_NOT_FOUND',
);
rejects(fn () => $app->dispatch('links/delete', ['id' => $link['id'], 'password' => $password], $cb), 'LINK_NOT_FOUND');
rejects(fn () => $app->dispatch('links/status', ['id' => $link['id'], 'enabled' => false], $cb), 'LINK_NOT_FOUND');
rejects(fn () => $app->dispatch('users/list', [], $ca), 'FORBIDDEN');
check(count($app->dispatch('links/list', [], $cb)['items']) === 0, 'list owner isolation');
rejects(
    fn () => $app->dispatch(
        'links/create',
        [
            'title' => '冲突',
            'targetUrl' => 'https://example.com',
            'mode' => 'custom',
            'code' => 'AbC123',
        ],
        $cb,
    ),
    'CODE_TAKEN',
);
$case = $app->dispatch(
    'links/create',
    [
        'title' => '大小写',
        'targetUrl' => 'https://example.com',
        'mode' => 'custom',
        'code' => 'abc123',
    ],
    $cb,
);
check($case['id'] !== $link['id'], 'case-sensitive code');
check($app->redirect('AbC123', 'HEAD') === 'https://example.com/path?a=1', 'HEAD redirect');
check($app->dispatch('links/detail', ['id' => $link['id']], $ca)['link']['clicks'] === 0, 'HEAD not counted');
for ($i = 0; $i < 7; $i++) {
    $app->redirect('AbC123', 'GET');
}
$detail = $app->dispatch('links/detail', ['id' => $link['id']], $ca);
check($detail['link']['clicks'] === 7 && $detail['dailyClicks'][0]['clicks'] === 7, 'GET counted atomically and daily');
check($detail['link']['todayClicks'] === 7, 'detail exposes today count');
$todayList = $app->dispatch('links/list', [], $ca);
check(
    $todayList['items'][0]['todayClicks'] === 7 && $todayList['summary']['todayClicks'] === 7,
    'list daily count matches summary',
);
$db->run('UPDATE sl_links SET clicks=100 WHERE id=?', [$case['id']]);
$app->redirect($case['code'], 'GET');
$app->redirect($case['code'], 'GET');
$todayRanking = $app->dispatch('links/list', ['sort' => 'today_clicks', 'order' => 'desc'], $admin);
$lifetimeRanking = $app->dispatch('links/list', ['sort' => 'clicks', 'order' => 'desc'], $admin);
check(
    $todayRanking['items'][0]['id'] === $link['id'] && $todayRanking['items'][0]['todayClicks'] === 7,
    'today ranking uses daily counts',
);
check($lifetimeRanking['items'][0]['id'] === $case['id'], 'today ranking differs from lifetime ranking');
$clock += 86400;
$tomorrowList = $app->dispatch('links/list', [], $ca);
check(
    $tomorrowList['items'][0]['todayClicks'] === 0 && $tomorrowList['summary']['todayClicks'] === 0,
    'today count resets at next day',
);
check($tomorrowList['items'][0]['clicks'] === 7, 'daily reset preserves lifetime count');
$clock -= 86400;
rejects(
    fn () => $app->dispatch('links/delete', ['id' => $link['id'], 'password' => 'wrong'], $ca),
    'PASSWORD_INCORRECT',
);
check($app->redirect('AbC123', 'HEAD') !== null, 'wrong password no mutation');
$deleted = $app->dispatch('links/delete', ['id' => $link['id'], 'password' => $password], $ca);
check(is_file($directory . '/backups/' . $deleted['backupRef']), 'persisted backup');
check($app->redirect('AbC123', 'GET') === null, 'deleted no redirect');
check($app->dispatch('links/detail', ['id' => $link['id']], $ca)['link']['clicks'] === 7, 'deleted not counted');
rejects(
    fn () => $app->dispatch(
        'links/create',
        [
            'title' => '复用',
            'targetUrl' => 'https://example.com',
            'mode' => 'custom',
            'code' => 'AbC123',
        ],
        $ca,
    ),
    'CODE_TAKEN',
);
$app->dispatch('links/restore', ['id' => $link['id']], $ca);
check($app->redirect('AbC123', 'HEAD') !== null, 'restored');
$export = $app->dispatch('links/export', [], $ca);
$file = $app->consumeDownload($ca, $export['downloadToken']);
check(is_file($file), 'xlsx export');
$zip = new ZipArchive();
check($zip->open($file) === true, 'real ZIP XLSX');
$sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
check(str_contains($sheet, '中文🚀') && !str_contains($sheet, '<f>'), 'unicode text safe');
$zip->close();
rejects(fn () => $app->consumeDownload($ca, $export['downloadToken']), 'FILE_NOT_FOUND');
$beforeTransferExport = $app->dispatch('links/export', [], $ca);
$app->dispatch('links/transfer', ['id' => $link['id'], 'ownerId' => $b['id']], $admin);
$transferLog = $app->dispatch('logs/list', ['action' => 'links/transfer'], $admin)['items'][0];
check(
    str_contains($transferLog['detail'], '成员甲 (#' . $a['id'] . ')') &&
        str_contains($transferLog['detail'], '成员乙 (#' . $b['id'] . ')'),
    'transfer audit records old and new owner names and ids',
);
rejects(fn () => $app->dispatch('links/detail', ['id' => $link['id']], $ca), 'LINK_NOT_FOUND');
check($app->dispatch('links/detail', ['id' => $link['id']], $cb)['link']['ownerId'] === $b['id'], 'admin transfer');
rejects(fn () => $app->consumeDownload($ca, $beforeTransferExport['downloadToken']), 'EXPORT_SCOPE_CHANGED');
rejects(fn () => $app->dispatch('links/restore', ['id' => $link['id']], $ca), 'LINK_NOT_FOUND');
$app->dispatch('users/update', ['id' => $a['id'], 'displayName' => '甲', 'enabled' => false], $admin);
check($auth->current($aToken) === null, 'disable revokes');
rejects(fn () => $auth->login('member-a', $password, false, false), 'LOGIN_FAILED');
$app->dispatch('users/reset-password', ['id' => $b['id'], 'password' => $password . 'new'], $admin);
check($auth->current($bToken) === null, 'reset revokes');
$adminBefore = $auth->current($adminToken);
$clock += 2592001;
check($auth->current($adminToken) === null, 'absolute 30 days expiry');
$clock -= 2592001;
$literalUser = $app->dispatch(
    'users/create',
    ['username' => 'literal-search', 'displayName' => '折扣 50%_!', 'password' => $password],
    $admin,
);
$literalUsers = $app->dispatch('users/list', ['search' => '%_!'], $admin);
check(
    $literalUsers['total'] === 1 && $literalUsers['items'][0]['id'] === $literalUser['id'],
    'user search treats wildcards literally',
);
check(
    $app->dispatch('users/list', ['search' => 'missing%_!'], $admin)['total'] === 0,
    'user literal wildcard search does not match unrelated rows',
);
$app->audit($admin, 'test/literal', 'link', null, 'success', '审计检索 50%_!');
$literalLogs = $app->dispatch('logs/list', ['search' => '%_!'], $admin);
check(
    $literalLogs['total'] === 1 && $literalLogs['items'][0]['action'] === 'test/literal',
    'log search treats wildcards literally',
);
$audit = $app->dispatch('logs/list', [], $admin);
check($audit['total'] >= 12, 'persistent audit');
foreach ($audit['items'] as $row) {
    check(!str_contains(json_encode($row), $password), 'logs redact secrets');
}
$date = substr($app->now(), 0, 10);
check(
    $app->dispatch('logs/list', ['dateFrom' => $date, 'dateTo' => $date], $admin)['total'] === $audit['total'],
    'inclusive day log filter',
);
check($app->dispatch('logs/list', ['dateFrom' => '2099-01-01'], $admin)['total'] === 0, 'future excludes logs');
rejects(fn () => $app->dispatch('logs/list', ['dateFrom' => '2026-02-30'], $admin), 'INVALID_DATE');
rejects(
    fn () => $app->dispatch('logs/list', ['dateFrom' => '2026-11-22', 'dateTo' => '2026-11-21'], $admin),
    'INVALID_DATE_RANGE',
);
$badConfig = $config;
$badConfig['app']['storage_dir'] = $directory . '/not-a-directory';
file_put_contents($badConfig['app']['storage_dir'], 'blocked');
$badApp = new App($db, $auth, $badConfig);
$owner = $auth->current($auth->login('member-b', $password . 'new', false)['token']);
rejects(
    fn () => $badApp->dispatch('links/delete', ['id' => $link['id'], 'password' => $password . 'new'], $owner),
    'STORAGE_UNAVAILABLE',
);
check(
    $app->dispatch('links/detail', ['id' => $link['id']], $owner)['link']['deletedAt'] === null,
    'backup failure rejects delete',
);
for ($i = 0; $i < 10; $i++) {
    rejects(
        fn () => $app->dispatch('auth/login', ['username' => 'nonexistent-user', 'password' => 'wrong-password'], null),
        'LOGIN_FAILED',
    );
}
rejects(
    fn () => $app->dispatch('auth/login', ['username' => 'nonexistent-user', 'password' => 'wrong-password'], null),
    'RATE_LIMITED',
);
$originalAddress = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '192.0.2.31';
for ($i = 0; $i < 100; $i++) {
    $auth->rateLogin('rate-user-' . $i);
}
rejects(fn () => $auth->rateLogin('rate-user-overflow'), 'RATE_LIMITED');
check(
    !$db->one('SELECT bucket FROM sl_rate_limits WHERE bucket=?', [
        'login:' . hash('sha256', 'rate-user-overflow:192.0.2.31'),
    ]),
    'IP limit rejects rotating usernames before allocating another bucket',
);
if ($originalAddress === null) {
    unset($_SERVER['REMOTE_ADDR']);
} else {
    $_SERVER['REMOTE_ADDR'] = $originalAddress;
}
echo json_encode(
    [
        'driver' => $db->driver,
        'ownerIsolation' => true,
        'caseSensitiveCodes' => true,
        'clicksAndHead' => true,
        'fiveLowercaseCodeAndPendingTarget' => true,
        'todayCountsPerLink' => true,
        'todayRanking' => true,
        'statusOnlyUpdate' => true,
        'confirmationFailuresOnly' => true,
        'loginSourceLimit' => true,
        'literalSearches' => true,
        'backupDeleteRestore' => true,
        'xlsxAndOneTimeDownload' => true,
        'transfer' => true,
        'disableAndResetRevoke' => true,
        'absolute30Days' => true,
        'logs' => true,
        'storageDirectory' => $directory,
    ],
    JSON_UNESCAPED_UNICODE,
),
"\n";
