<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Shortlink\Database;

function verify(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
}

$root = dirname(__DIR__, 2);
$directory = $root . '/work/public-page-test-' . bin2hex(random_bytes(6));
mkdir($directory, 0700, true);
$config = [
    'app' => [
        'base_url' => 'http://127.0.0.1:18860',
        'env' => 'local',
        'storage_dir' => $directory . '/storage',
        'secure_cookie' => false,
    ],
    'db' => ['dsn' => 'sqlite:' . $directory . '/test.sqlite'],
];
$db = new Database($config);
$db->migrate();
$hostileTitle = '<img src=x onerror=alert(1)> & "新项目"';
foreach (
    [
        ['developing', '', 1, null],
        ['disabled', 'https://example.com/', 0, null],
        ['deleted', 'https://example.com/', 1, '2026-11-21 12:00:00'],
    ] as [$code, $target, $enabled, $deleted]
) {
    $db->run(
        'INSERT INTO sl_links(code,title,target_url,owner_id,clicks,enabled,deleted_at,created_at,updated_at) VALUES(?,?,?,1,7,?,?,?,?)',
        [$code, $hostileTitle, $target, $enabled, $deleted, '2026-11-21 12:00:00', '2026-11-21 12:00:00'],
    );
}
$configPath = $directory . '/config.php';
file_put_contents($configPath, '<?php return ' . var_export($config, true) . ';');
$runner = $directory . '/entry.php';
file_put_contents(
    $runner,
    '<?php $_SERVER["REQUEST_URI"]=getenv("PUBLIC_TEST_PATH"); $_SERVER["REQUEST_METHOD"]=getenv("PUBLIC_TEST_METHOD"); register_shutdown_function(static function(){fwrite(STDERR,"STATUS:".http_response_code());}); require ' .
        var_export($root . '/server/public/index.php', true) .
        ';',
);
$baseEnvironment = getenv();
$baseEnvironment['SHORTLINK_CONFIG'] = $configPath;
$request = static function (string $path, string $method = 'GET') use ($runner, $baseEnvironment): array {
    $environment = $baseEnvironment + [
        'PUBLIC_TEST_PATH' => $path,
        'PUBLIC_TEST_METHOD' => $method,
    ];
    $process = proc_open(
        [PHP_BINARY, $runner],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $environment,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('无法启动公开入口测试。');
    }
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    verify($exit === 0 && preg_match('/STATUS:(\d{3})$/D', $errors, $match) === 1, 'public entry completed');
    return [(int) $match[1], $body];
};

[$status, $html] = $request('/developing');
verify($status === 200 && str_contains($html, '项目正在开发中'), 'empty target development page');
verify(
    str_contains($html, htmlspecialchars($hostileTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
    'project title escaped',
);
verify(!str_contains($html, '<img src=x') && !str_contains($html, '/admin/'), 'no injected markup or management entry');
verify(
    !str_contains($html, '<header') && !str_contains($html, 'brand-icon') && !str_contains($html, 'LINKS CONSOLE'),
    'development page has no brand header',
);
foreach (
    [
        ['/disabled', 410, '这个链接已暂停开放'],
        ['/missing-link', 404, '没有找到这个链接'],
        ['/deleted', 404, '没有找到这个链接'],
    ] as [$path, $expected, $message]
) {
    [$status, $html] = $request($path);
    verify($status === $expected && str_contains($html, $message), 'public state ' . $path);
    verify(!str_contains($html, 'https://example.com/'), 'target not exposed ' . $path);
    verify(
        !str_contains($html, '<header') && !str_contains($html, 'brand-name'),
        'status page has no brand header ' . $path,
    );
}
foreach ([['/developing', 200], ['/disabled', 410], ['/missing-link', 404]] as [$path, $expected]) {
    [$status, $body] = $request($path, 'HEAD');
    verify($status === $expected && $body === '', 'HEAD has no body ' . $path);
}
verify(
    (int) $db->one('SELECT SUM(clicks) AS clicks FROM sl_links')['clicks'] === 21,
    'status pages do not count redirects',
);
verify(
    (int) $db->one('SELECT COUNT(*) AS total FROM sl_daily_clicks')['total'] === 0,
    'status pages do not create daily counts',
);
echo "公开入口状态、HEAD、标题转义与不计数验证通过。\n";
