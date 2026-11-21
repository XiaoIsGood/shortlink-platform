<?php

declare(strict_types=1);
if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}
spl_autoload_register(function (string $class): void {
    if (!str_starts_with($class, 'Shortlink\\')) {
        return;
    }
    $file = __DIR__ . '/src/' . substr($class, 10) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
date_default_timezone_set('Asia/Shanghai');

function shortlink_config(): array
{
    $path = getenv('SHORTLINK_CONFIG');
    if (!$path || !is_file($path)) {
        throw new RuntimeException('请通过 SHORTLINK_CONFIG 指定公开目录之外的配置文件。');
    }
    $config = require $path;
    if (!is_array($config) || !isset($config['db']['dsn'], $config['app']['base_url'], $config['app']['storage_dir'])) {
        throw new RuntimeException('配置文件不完整。');
    }
    $config['app'] += [
        'project' => 'shortlink-platform',
        'env' => 'prod',
        'cookie_name' => 'shortlink_session',
        'secure_cookie' => true,
    ];
    if (!filter_var($config['app']['base_url'], FILTER_VALIDATE_URL)) {
        throw new RuntimeException('base_url 无效。');
    }
    $public = realpath(__DIR__ . '/public');
    $storage = $config['app']['storage_dir'];
    if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
        throw new RuntimeException('安全存储目录不可用。');
    }
    $real = realpath($storage);
    if ($real === false || ($public && str_starts_with(strtolower($real), strtolower($public)))) {
        throw new RuntimeException('安全存储必须位于公开目录之外。');
    }
    if (
        $config['app']['env'] === 'prod' &&
        (!str_starts_with($config['app']['base_url'], 'https://') || !$config['app']['secure_cookie'])
    ) {
        throw new RuntimeException('正式环境必须使用 HTTPS 与安全 Cookie。');
    }
    return $config;
}
