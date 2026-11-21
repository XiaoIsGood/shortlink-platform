<?php

declare(strict_types=1);

namespace Shortlink;

use PDO;

final class Database
{
    public PDO $pdo;
    public string $driver;

    public function __construct(array $config)
    {
        $db = $config['db'];
        $this->pdo = new PDO($db['dsn'], $db['user'] ?? null, $db['password'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($this->driver === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys=ON');
            $this->pdo->exec('PRAGMA busy_timeout=5000');
        } elseif ($this->driver === 'mysql') {
            $this->pdo->exec('SET NAMES utf8mb4');
        } else {
            throw new \RuntimeException('仅支持 MySQL 与 SQLite。');
        }
    }

    public function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function one(string $sql, array $params = []): ?array
    {
        return $this->run($sql, $params)->fetch() ?: null;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function id(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    public function lock(): string
    {
        return $this->driver === 'mysql' ? ' FOR UPDATE' : '';
    }

    public function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $callback();
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public function migrate(): void
    {
        $id =
            $this->driver === 'mysql'
                ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY'
                : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $integer = $this->driver === 'mysql' ? 'BIGINT' : 'INTEGER';
        $code =
            $this->driver === 'mysql'
                ? 'VARCHAR(200) CHARACTER SET ascii COLLATE ascii_bin'
                : 'VARCHAR(200) COLLATE BINARY';
        $suffix = $this->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $tables = [
            "sl_users (id $id, username VARCHAR(64) NOT NULL UNIQUE, display_name VARCHAR(160) NOT NULL, password_hash VARCHAR(255) NOT NULL, role VARCHAR(16) NOT NULL, enabled INTEGER NOT NULL DEFAULT 1, created_at VARCHAR(30) NOT NULL, updated_at VARCHAR(30) NOT NULL)",
            "sl_sessions (id $id, token_hash VARCHAR(64) NOT NULL UNIQUE, user_id $integer NOT NULL, csrf_token VARCHAR(64) NOT NULL, created_at $integer NOT NULL, expires_at $integer NOT NULL, revoked_at $integer NULL)",
            "sl_links (id $id, code $code NOT NULL UNIQUE, title VARCHAR(500) NOT NULL, target_url TEXT NOT NULL, owner_id $integer NOT NULL, clicks $integer NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 1, deleted_at VARCHAR(30) NULL, created_at VARCHAR(30) NOT NULL, updated_at VARCHAR(30) NOT NULL)",
            "sl_daily_clicks (link_id $integer NOT NULL, date VARCHAR(10) NOT NULL, clicks $integer NOT NULL DEFAULT 0, PRIMARY KEY(link_id,date))",
            "sl_audit_logs (id $id, actor_id $integer NULL, actor_name VARCHAR(160) NOT NULL, action VARCHAR(80) NOT NULL, resource VARCHAR(40) NOT NULL, target_id VARCHAR(80) NULL, result VARCHAR(16) NOT NULL, detail TEXT NOT NULL, backup_ref VARCHAR(160) NULL, created_at VARCHAR(30) NOT NULL)",
            "sl_downloads (id $id, token_hash VARCHAR(64) NOT NULL UNIQUE, user_id $integer NOT NULL, session_id $integer NOT NULL, file_path TEXT NOT NULL, scope_json TEXT NULL, expires_at $integer NOT NULL, used_at $integer NULL, created_at VARCHAR(30) NOT NULL)",
            "sl_rate_limits (bucket VARCHAR(190) NOT NULL PRIMARY KEY, attempts INTEGER NOT NULL, window_start $integer NOT NULL)",
            "sl_imports (source_key VARCHAR(190) NOT NULL PRIMARY KEY, source_code $code NOT NULL, link_id $integer NOT NULL, imported_at VARCHAR(30) NOT NULL)",
        ];
        foreach ($tables as $table) {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $table . $suffix);
        }
        $hasScope =
            $this->driver === 'mysql'
                ? $this->one(
                    'SELECT COLUMN_NAME FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',
                    ['sl_downloads', 'scope_json'],
                )
                : array_filter($this->all('PRAGMA table_info(sl_downloads)'), fn ($r) => $r['name'] === 'scope_json');
        if (!$hasScope) {
            $this->pdo->exec('ALTER TABLE sl_downloads ADD COLUMN scope_json TEXT NULL');
        }
        foreach (
            ['sl_sessions' => ['user_id'], 'sl_links' => ['owner_id', 'created_at'], 'sl_audit_logs' => ['created_at']] as $table => $columns
        ) {
            foreach ($columns as $column) {
                $name = 'idx_' . $table . '_' . $column;
                if ($this->driver === 'sqlite') {
                    $this->pdo->exec("CREATE INDEX IF NOT EXISTS $name ON $table ($column)");
                } elseif (
                    !$this->one(
                        'SELECT INDEX_NAME FROM information_schema.statistics WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?',
                        [$table, $name],
                    )
                ) {
                    $this->pdo->exec("CREATE INDEX $name ON $table ($column)");
                }
            }
        }
    }
}
