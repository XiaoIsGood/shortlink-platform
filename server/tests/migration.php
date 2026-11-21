<?php

declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
use Shortlink\{Database, Auth, App};

function ensure(bool $ok, string $name): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $name);
    }
}
$dir = dirname(__DIR__, 2) . '/work/migration-test-' . bin2hex(random_bytes(6));
mkdir($dir, 0700, true);
$config = [
    'db' => ['dsn' => 'sqlite:' . $dir . '/target.sqlite'],
    'app' => [
        'base_url' => 'http://127.0.0.1:18860',
        'env' => 'local',
        'storage_dir' => $dir . '/storage',
        'secure_cookie' => false,
    ],
];
$target = new Database($config);
$target->migrate();
$password = bin2hex(random_bytes(12));
$target->run(
    "INSERT INTO sl_users(username,display_name,password_hash,role,enabled,created_at,updated_at) VALUES('admin','总管理员',?,'admin',1,'2026-11-21 00:00:00','2026-11-21 00:00:00')",
    [password_hash($password, PASSWORD_DEFAULT)],
);
$old = new PDO('sqlite:' . $dir . '/old.sqlite');
$old->exec('CREATE TABLE yourls_url(keyword TEXT PRIMARY KEY,url TEXT,title TEXT,timestamp TEXT,clicks INTEGER)');
$stmt = $old->prepare('INSERT INTO yourls_url VALUES(?,?,?,?,?)');
$stmt->execute(['A', 'https://example.com/old', '旧短链中文🚀', '2026-11-20 10:00:00', 123]);
$stmt->execute(['a', 'https://example.com/case', '大小写', '2026-11-20 11:00:00', 456]);
$source = [
    'dsn' => 'sqlite:' . $dir . '/old.sqlite',
    'table' => 'yourls_url',
    'source_id' => 'synthetic-legacy',
    'owner_id' => 1,
    'timezone' => 'Asia/Shanghai',
];
file_put_contents($dir . '/target.php', '<?php return ' . var_export($config, true) . ';');
file_put_contents($dir . '/source.php', '<?php return ' . var_export($source, true) . ';');
putenv('SHORTLINK_CONFIG=' . $dir . '/target.php');
putenv('YOURLS_SOURCE_CONFIG=' . $dir . '/source.php');
$command = [PHP_BINARY];
$ini = php_ini_loaded_file();
if ($ini) {
    $command[] = '-c';
    $command[] = $ini;
}
$command[] = dirname(__DIR__) . '/bin/import-yourls.php';
$run = function (array $arguments = []) use ($command) {
    $pipes = [];
    $process = proc_open([...$command, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    return [$code, $out, $error];
};
[$status, $out] = $run();
ensure($status === 0 && json_decode($out, true)['newRows'] === 2, 'dry run');
ensure((int) $target->one('SELECT COUNT(*) AS n FROM sl_links')['n'] === 0, 'dry run no writes');
[$status, $out] = $run(['--apply']);
ensure($status === 0 && json_decode($out, true)['imported'] === 2, 'apply');
$link = $target->one('SELECT * FROM sl_links WHERE code=?', ['A']);
ensure(
    $link['title'] === '旧短链中文🚀' && (int) $link['clicks'] === 123 && $link['created_at'] === '2026-11-20 10:00:00',
    'preserved fields',
);
ensure((int) $target->one('SELECT COUNT(*) AS n FROM sl_daily_clicks')['n'] === 0, 'no invented daily');
[$status, $out] = $run(['--apply']);
ensure($status === 0 && json_decode($out, true)['alreadyImported'] === 2, 'idempotent');
$stmt->execute(['conflict', 'https://example.com/old', '冲突', '2026-11-20 11:00:00', 0]);
$target->run(
    'INSERT INTO sl_links(code,title,target_url,owner_id,clicks,enabled,deleted_at,created_at,updated_at) VALUES(?,?,?,1,0,1,NULL,?,?)',
    ['conflict', '新平台已有', 'https://example.com/new', '2026-11-21 00:00:00', '2026-11-21 00:00:00'],
);
[$status] = $run(['--apply']);
ensure($status !== 0, 'conflict rejects all');
ensure((int) $old->query('SELECT COUNT(*) FROM yourls_url')->fetchColumn() === 3, 'source unchanged');
echo json_encode([
    'syntheticOnly' => true,
    'dryRunNoWrites' => true,
    'caseAndSingleCharacterPreserved' => true,
    'unicodeAndCountPreserved' => true,
    'idempotent' => true,
    'conflictRejected' => true,
    'sourceUnchanged' => true,
]),
"\n";
