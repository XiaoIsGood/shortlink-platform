<?php

declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
use Shortlink\{Database, Auth, Crypto};

try {
    $config = shortlink_config();
    $db = new Database($config);
    $db->migrate();
    if (class_exists(Crypto::class)) {
        $crypto = new Crypto($db->pdo, $config);
        $crypto->initializeSchema();
    }
    if (in_array('--migrate-only', $argv, true)) {
        echo "数据库结构已初始化。\n";
        exit();
    }
    if ($db->one("SELECT id FROM sl_users WHERE role='admin'")) {
        echo "已有总管理员，保留现有账号。\n";
        exit();
    }
    $username = getenv('SHORTLINK_ADMIN_USER') ?: trim(readline('总管理员账号：'));
    $name = getenv('SHORTLINK_ADMIN_NAME') ?: '总管理员';
    $password = getenv('SHORTLINK_ADMIN_PASSWORD');
    if (!$password) {
        if (PHP_OS_FAMILY === 'Windows') {
            fwrite(STDERR, "请通过受控进程环境 SHORTLINK_ADMIN_PASSWORD 提供初始密码，不在命令行参数中传递。\n");
            exit(2);
        }
        system('stty -echo');
        try {
            $password = trim(readline('初始密码（不回显）：'));
        } finally {
            system('stty echo');
            echo "\n";
        }
    }
    if (!preg_match('/^[a-z][a-z0-9_.-]{2,31}$/D', $username)) {
        throw new RuntimeException('管理员账号格式不正确。');
    }
    $auth = new Auth($db, $config);
    $auth->password($password);
    $now = date('Y-m-d H:i:s');
    $db->run(
        'INSERT INTO sl_users(username,display_name,password_hash,role,enabled,created_at,updated_at) VALUES(?,?,?,\'admin\',1,?,?)',
        [$username, $name, $auth->hashPassword($password), $now, $now],
    );
    unset($password);
    if (function_exists('putenv')) {
        putenv('SHORTLINK_ADMIN_PASSWORD');
    }
    echo "总管理员已创建。未输出登录密码。\n";
} catch (Throwable $error) {
    fwrite(STDERR, '初始化失败：' . $error->getMessage() . "\n");
    exit(1);
}
