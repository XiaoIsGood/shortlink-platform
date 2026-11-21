<?php

/** 受控 CLI 灾备恢复；默认只校验，--apply 明确写入。正常回收站恢复优先用后台。 */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
use Shortlink\{Database, Auth, App};

try {
    $config = shortlink_config();
    $db = new Database($config);
    $app = new App($db, new Auth($db, $config), $config);
    $ref = $argv[1] ?? '';
    if (!preg_match('/^link-[0-9]+-[a-f0-9]{24}\.json$/D', $ref)) {
        throw new RuntimeException('备份引用无效。');
    }
    $file = rtrim($config['app']['storage_dir'], '/\\') . '/backups/' . $ref;
    $backup = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (
        ($backup['version'] ?? null) !== 1 ||
        ($backup['project'] ?? '') !== ($config['app']['project'] ?? 'shortlink-platform') ||
        ($backup['environment'] ?? '') !== $config['app']['env'] ||
        ($backup['resource'] ?? '') !== 'link'
    ) {
        throw new RuntimeException('备份类型、项目或环境不匹配。');
    }
    $link = $backup['link'];
    $current = $db->one('SELECT * FROM sl_links WHERE id=?', [$link['id']]);
    if (!$current || $current['code'] !== $link['code'] || $current['deleted_at'] === null) {
        throw new RuntimeException('仅可恢复本平台同编号、同短码且仍在回收站的记录，不覆盖已更新或已恢复数据。');
    }
    if (!in_array('--apply', $argv, true)) {
        echo json_encode([
            'mode' => 'verify',
            'linkId' => (int) $link['id'],
            'dailyRows' => count($backup['dailyClicks']),
        ]),
        "\n";
        exit();
    }
    $db->transaction(function () use ($db, $app, $link, $ref) {
        $locked = $db->one('SELECT * FROM sl_links WHERE id=?' . $db->lock(), [$link['id']]);
        if (!$locked || $locked['code'] !== $link['code'] || $locked['deleted_at'] === null) {
            throw new RuntimeException('目标状态已改变，未恢复。');
        }
        $changed = $db->run('UPDATE sl_links SET deleted_at=NULL,updated_at=? WHERE id=? AND deleted_at IS NOT NULL', [
            $app->now(),
            $link['id'],
        ]);
        if ($changed->rowCount() !== 1) {
            throw new RuntimeException('目标状态已改变，未恢复。');
        }
        $app->audit(
            null,
            'backup/restore',
            'link',
            $link['id'],
            'success',
            '验证备份后恢复回收站记录，保留当前统计与目标信息',
            $ref,
        );
    });
    echo "备份关联记录已恢复。\n";
} catch (Throwable $error) {
    fwrite(STDERR, '恢复失败：' . $error->getMessage() . "\n");
    exit(1);
}
