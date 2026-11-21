<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Shortlink\{Database, Crypto, Maintenance};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
try {
    $config = shortlink_config();
    $db = new Database($config);
    $maintenance = new Maintenance($db, $config);
    $crypto = new Crypto($db->pdo, $config);
    $totals = [];
    // 有上限的批处理，避免失效记录积累时单次长期占用数据库。
    for ($batch = 0; $batch < 20; $batch++) {
        $counts = $maintenance->run(500);
        $counts['sealedLegacyOperations'] = $crypto->protectLegacyOperations(500);
        foreach ($counts as $name => $count) {
            $totals[$name] = ($totals[$name] ?? 0) + $count;
        }
        if (array_sum($counts) === 0) {
            break;
        }
    }
    echo json_encode(['maintenance' => $totals], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, '运行状态清理失败：' . get_class($error) . "\n");
    exit(1);
}
