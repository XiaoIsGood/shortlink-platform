<?php

// 复制到网站公开目录之外，以 SHORTLINK_CONFIG 指向；真实配置不得提交仓库或放入源码包。
return [
    'app' => [
        'project' => 'shortlink-platform',
        'env' => 'prod',
        'base_url' => 'https://short.example.com',
        'storage_dir' => '/srv/shortlink-private/storage',
        'cookie_name' => 'shortlink_session',
        'secure_cookie' => true,
        'allowed_origins' => ['https://short.example.com'],
    ],
    'db' => [
        'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=shortlink;charset=utf8mb4',
        'user' => 'shortlink',
        'password' => '',
    ],
    'crypto' => [
        'active_kid' => 'shortlink-prod-1',
        'keys' => ['shortlink-prod-1' => ['private_key_file' => '/srv/shortlink-private/keys/api.pem']],
    ],
];
