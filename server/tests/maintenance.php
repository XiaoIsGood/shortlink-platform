<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Shortlink\{Database, ExportFiles, Maintenance};

function verifyMaintenance(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException('FAILED ' . $label);
    }
}

$directory = dirname(__DIR__, 2) . '/work/maintenance-test-' . bin2hex(random_bytes(5));
mkdir($directory . '/exports', 0700, true);
mkdir($directory . '/backups', 0700, true);
$config = ['db' => ['dsn' => 'sqlite:' . $directory . '/app.sqlite'], 'app' => ['storage_dir' => $directory]];
$db = new Database($config);
$db->migrate();
$db->pdo->exec(
    'CREATE TABLE sl_crypto_operations(operation_key TEXT PRIMARY KEY,digest TEXT,state TEXT,http_status INTEGER,response_body TEXT,created_at INTEGER)',
);
$db->pdo->exec('CREATE TABLE sl_crypto_nonces(nonce_key TEXT PRIMARY KEY,expires_at INTEGER)');
$db->pdo->exec(
    'CREATE TABLE sl_crypto_challenges(cookie_hash TEXT PRIMARY KEY,challenge TEXT,csrf_token TEXT,expires_at INTEGER)',
);
$now = 1900000000;
$paths = [];
foreach (['expired', 'used', 'active', 'orphan', 'fresh'] as $name) {
    $paths[$name] = $directory . '/exports/' . bin2hex(random_bytes(20)) . '.xlsx';
    file_put_contents($paths[$name], 'temporary export');
    touch($paths[$name], $now - ($name === 'fresh' ? 10 : 7200));
}
$outside = $directory . '/backups/' . bin2hex(random_bytes(20)) . '.xlsx';
file_put_contents($outside, 'must preserve backup');
foreach (
    [['expired', $now - 700, null], ['used', $now + 100, $now - 700], ['active', $now + 100, null]] as [$name, $expires, $used]
) {
    $db->run(
        'INSERT INTO sl_downloads(token_hash,user_id,session_id,file_path,expires_at,used_at,created_at) VALUES(?,1,1,?,?,?,?)',
        [hash('sha256', $name), $paths[$name], $expires, $used, '2030-01-01 00:00:00'],
    );
}
$db->run(
    'INSERT INTO sl_downloads(token_hash,user_id,session_id,file_path,expires_at,used_at,created_at) VALUES(?,1,1,?,?,NULL,?)',
    [hash('sha256', 'outside'), $outside, $now - 700, '2030-01-01 00:00:00'],
);
foreach (
    [['valid', $now + 100, null], ['expired', $now - 1, null], ['revoked', $now + 100, $now - 1]] as [$token, $expires, $revoked]
) {
    $db->run(
        'INSERT INTO sl_sessions(token_hash,user_id,csrf_token,created_at,expires_at,revoked_at) VALUES(?,1,?,?,?,?)',
        [$token, 'csrf', $now - 1000, $expires, $revoked],
    );
}
foreach ([['old', $now - 86401], ['current', $now - 10]] as [$key, $created]) {
    $db->run('INSERT INTO sl_rate_limits VALUES(?,1,?)', [$key, $created]);
    $db->run('INSERT INTO sl_crypto_operations VALUES(?,? ,?,200,NULL,?)', [$key, 'digest', 'pending', $created]);
    $db->run('INSERT INTO sl_crypto_nonces VALUES(?,?)', [$key, $created]);
    $db->run('INSERT INTO sl_crypto_challenges VALUES(?,?,?,?)', [$key, 'challenge', 'csrf', $created]);
}
$result = new Maintenance($db, $config, fn () => $now)->run();
verifyMaintenance(
    !file_exists($paths['expired']) && !file_exists($paths['used']) && !file_exists($paths['orphan']),
    'expired used orphan exports removed',
);
verifyMaintenance(
    is_file($paths['active']) && is_file($paths['fresh']) && is_file($outside),
    'active fresh backups preserved',
);
verifyMaintenance(
    $result['downloads'] === 2 && $result['orphanExports'] === 1 && $result['rejectedPaths'] === 1,
    'cleanup counts',
);
verifyMaintenance((int) $db->one('SELECT COUNT(*) AS n FROM sl_sessions')['n'] === 1, 'valid session survives');
foreach (['sl_rate_limits', 'sl_crypto_operations', 'sl_crypto_nonces', 'sl_crypto_challenges'] as $table) {
    verifyMaintenance((int) $db->one('SELECT COUNT(*) AS n FROM ' . $table)['n'] === 1, 'bounded expiry ' . $table);
}
verifyMaintenance(!ExportFiles::remove($config, $outside) && is_file($outside), 'cannot remove outside exports');
verifyMaintenance(!$db->one('SELECT id FROM sl_downloads WHERE file_path=?', [$outside]), 'expired unsafe reference discarded without touching its file');
verifyMaintenance(
    ExportFiles::remove($config, $paths['active']) && !is_file($paths['active']),
    'download completion cleanup',
);
echo json_encode([
    'expiredRuntimeRemoved' => true,
    'activeStatesPreserved' => true,
    'exportScopeEnforced' => true,
    'backupPreserved' => true,
]),
"\n";
