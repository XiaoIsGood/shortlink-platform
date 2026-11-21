<?php

/** 离线迁移：只读旧库，写入本平台新库；默认 dry-run，显式 --apply 才写。 */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
use Shortlink\{Database, Auth, App};

try {
    $config = shortlink_config();
    $db = new Database($config);
    $auth = new Auth($db, $config);
    $app = new App($db, $auth, $config);
    $sourcePath = getenv('YOURLS_SOURCE_CONFIG');
    if (!$sourcePath || !is_file($sourcePath)) {
        throw new RuntimeException('请以 YOURLS_SOURCE_CONFIG 指定受保护的旧库只读连接配置。');
    }
    $source = require $sourcePath;
    if (!is_array($source) || !isset($source['dsn'], $source['table'], $source['source_id'], $source['owner_id'])) {
        throw new RuntimeException('旧库配置需包含 dsn、table、source_id、owner_id。');
    }
    if ($source['dsn'] === $config['db']['dsn']) {
        throw new RuntimeException('源库与目标库不能相同。');
    }
    if (!is_string($source['source_id']) || trim($source['source_id']) === '') {
        throw new RuntimeException('来源标识不能为空。');
    }
    if (!preg_match('/^[A-Za-z0-9_]+$/D', $source['table'])) {
        throw new RuntimeException('旧表名无效。');
    }
    $owner = (int) $source['owner_id'];
    $ownerRow = $db->one('SELECT id FROM sl_users WHERE id=? AND role=\'admin\'', [$owner]);
    if (!$ownerRow) {
        throw new RuntimeException('旧链接必须导入指定总管理员名下。');
    }
    $old = new PDO($source['dsn'], $source['user'] ?? null, $source['password'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if ($old->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && $db->driver === 'mysql') {
        $from = $old->query('SELECT @@server_uuid AS server_id,DATABASE() AS database_name')->fetch();
        $to = $db->one('SELECT @@server_uuid AS server_id,DATABASE() AS database_name');
        if ($from['server_id'] === $to['server_id'] && $from['database_name'] === $to['database_name']) {
            throw new RuntimeException('源库与目标库实际为同一实例同一数据库，拒绝迁移。');
        }
    }
    if ($old->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $old->exec('SET SESSION TRANSACTION READ ONLY');
        $old->beginTransaction();
    } else {
        $old->exec('PRAGMA query_only=ON');
        $old->beginTransaction();
    }
    $rows = $old
        ->query('SELECT keyword,url,title,timestamp,clicks FROM `' . $source['table'] . '` ORDER BY keyword')
        ->fetchAll();
    $valid = [];
    $existing = 0;
    $conflicts = 0;
    foreach ($rows as $row) {
        $code = (string) $row['keyword'];
        $url = (string) $row['url'];
        if (
            !App::validCode($code, true) ||
            !filter_var($url, FILTER_VALIDATE_URL) ||
            !in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true) ||
            parse_url($url, PHP_URL_USER) !== null ||
            preg_match('/[\x00-\x20\x7f]/', $url)
        ) {
            throw new RuntimeException('旧库包含不兼容短码或网址，需先人工处理；未导入任何数据。');
        }
        $key = hash('sha256', $source['source_id'] . '\0' . $code);
        $seen = $db->one('SELECT * FROM sl_imports WHERE source_key=?', [$key]);
        if ($seen) {
            $existing++;
            continue;
        }
        if ($db->one('SELECT id FROM sl_links WHERE code=?', [$code])) {
            $conflicts++;
            continue;
        }
        $timestamp = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s',
            (string) $row['timestamp'],
            new \DateTimeZone($source['timezone'] ?? 'UTC'),
        );
        if (!$timestamp || $timestamp->format('Y-m-d H:i:s') !== (string) $row['timestamp']) {
            throw new RuntimeException('旧库含无效时间，未导入。');
        }
        $valid[] = [
            'key' => $key,
            'code' => $code,
            'url' => $url,
            'title' => (string) ($row['title'] ?? ''),
            'created_at' => $timestamp->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s'),
            'clicks' => max(0, (int) $row['clicks']),
        ];
    }
    $old->rollBack();
    if ($conflicts) {
        throw new RuntimeException("发现 $conflicts 个占用短码冲突，整批拒绝写入。请先调整目标库或核对迁移来源。");
    }
    if (!in_array('--apply', $argv, true)) {
        echo json_encode(
            [
                'mode' => 'dry-run',
                'sourceRows' => count($rows),
                'newRows' => count($valid),
                'alreadyImported' => $existing,
                'conflicts' => 0,
            ],
            JSON_UNESCAPED_UNICODE,
        ),
        "\n";
        exit();
    }
    $db->transaction(function () use ($db, $valid, $owner, $app) {
        foreach ($valid as $row) {
            $db->run(
                'INSERT INTO sl_links(code,title,target_url,owner_id,clicks,enabled,deleted_at,created_at,updated_at) VALUES(?,?,?,?,?,1,NULL,?,?)',
                [
                    $row['code'],
                    $row['title'],
                    $row['url'],
                    $owner,
                    $row['clicks'],
                    $row['created_at'],
                    $row['created_at'],
                ],
            );
            $id = $db->id();
            $db->run('INSERT INTO sl_imports(source_key,source_code,link_id,imported_at) VALUES(?,?,?,?)', [
                $row['key'],
                $row['code'],
                $id,
                $app->now(),
            ]);
        }
        $app->audit(
            null,
            'migration/yourls',
            'link',
            null,
            'success',
            '迁入旧短链 ' . count($valid) . ' 条；历史日统计未推算',
        );
    });
    echo json_encode(
        [
            'mode' => 'applied',
            'imported' => count($valid),
            'alreadyImported' => $existing,
            'historicalDailyCounts' => 'not-invented',
        ],
        JSON_UNESCAPED_UNICODE,
    ),
    "\n";
} catch (Throwable $error) {
    fwrite(STDERR, '迁移失败：' . $error->getMessage() . "\n");
    exit(1);
}
