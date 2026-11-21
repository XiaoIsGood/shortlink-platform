<?php

// 本地 PHP 内置服务器与部署前 smoke 验证入口；只公开 dist 静态文件与应用路由。
declare(strict_types=1);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/admin') {
    header('Location: /admin/', true, 302);
    exit();
}
if (str_starts_with($path, '/admin/')) {
    $dist = realpath(dirname(__DIR__, 2) . '/dist');
    $relative = rawurldecode(substr($path, 7));
    $file = $dist ? realpath($dist . '/' . $relative) : false;
    if ($file && is_file($file) && str_starts_with($file, $dist . DIRECTORY_SEPARATOR)) {
        $types = [
            'css' => 'text/css',
            'js' => 'application/javascript',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'woff2' => 'font/woff2',
            'ico' => 'image/x-icon',
            'webp' => 'image/webp',
        ];
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!isset($types[$extension])) {
            http_response_code(404);
            exit();
        }
        header('Content-Type: ' . $types[$extension]);
        header('X-Content-Type-Options: nosniff');
        readfile($file);
        exit();
    }
    if ($dist && is_file($dist . '/index.html') && !preg_match('/\.[a-z0-9]+$/i', $relative)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($dist . '/index.html');
        exit();
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo '管理界面尚未构建，请运行前端构建。';
    exit();
}
require __DIR__ . '/index.php';
