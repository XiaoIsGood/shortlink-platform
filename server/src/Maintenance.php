<?php

declare(strict_types=1);

namespace Shortlink;

/** 只清理失效的运行状态和临时导出，不触碰业务、审计或可恢复备份。 */
final class Maintenance
{
    public function __construct(private Database $db, private array $config, private ?\Closure $clock = null)
    {
    }

    public function run(int $batch = 500): array
    {
        $batch = max(1, min(1000, $batch));
        $now = $this->clock ? ($this->clock)() : time();
        $result = ['exports' => 0, 'downloads' => 0, 'orphanExports' => 0, 'rejectedPaths' => 0];
        // 已使用的文件可能仍在发送；预留10分钟，不与下载流抢删。
        $rows = $this->db->all(
            'SELECT id,file_path FROM sl_downloads WHERE (used_at IS NOT NULL AND used_at<?) OR (used_at IS NULL AND expires_at<?) ORDER BY id LIMIT ' .
                $batch,
            [$now - 600, $now - 600],
        );
        foreach ($rows as $row) {
            if (!ExportFiles::isManaged($this->config, (string) $row['file_path'])) {
                // 失效凭证可丢弃，异常路径对应的文件始终不触碰，避免堵住后续批次。
                $this->db->run('DELETE FROM sl_downloads WHERE id=?', [$row['id']]);
                $result['rejectedPaths']++;
                continue;
            }
            $existed = is_file($row['file_path']);
            if (ExportFiles::remove($this->config, $row['file_path'])) {
                $this->db->run('DELETE FROM sl_downloads WHERE id=?', [$row['id']]);
                $result['downloads']++;
                $result['exports'] += $existed ? 1 : 0;
            }
        }
        $directory = rtrim((string) $this->config['app']['storage_dir'], '/\\') . DIRECTORY_SEPARATOR . 'exports';
        if (is_dir($directory) && !is_link($directory)) {
            $checked = 0;
            foreach (new \DirectoryIterator($directory) as $file) {
                if ($checked >= $batch) {
                    break;
                }
                if (!$file->isFile() || $file->isLink() || $file->getMTime() >= $now - 3600) {
                    continue;
                }
                $path = $file->getPathname();
                if (!ExportFiles::isManaged($this->config, $path)) {
                    continue;
                }
                $checked++;
                // Windows配置可能包含混合分隔符，随机文件名匹配可避免误判有效导出为孤儿。
                if (
                    !$this->db->one('SELECT id FROM sl_downloads WHERE file_path LIKE ? LIMIT 1', [
                        '%' . $file->getBasename(),
                    ]) &&
                    ExportFiles::remove($this->config, $path)
                ) {
                    $result['orphanExports']++;
                }
            }
        }
        $policies = [
            'sessions' => ['sl_sessions', 'expires_at<? OR revoked_at IS NOT NULL', [$now]],
            // 系统最长限流窗口为10分钟，保留24小时避免清理重置有效窗口。
            'rateLimits' => ['sl_rate_limits', 'window_start<?', [$now - 86400]],
            'operations' => ['sl_crypto_operations', 'created_at<=?', [$now - 86400]],
            'nonces' => ['sl_crypto_nonces', 'expires_at<?', [$now - 60]],
            'challenges' => ['sl_crypto_challenges', 'expires_at<?', [$now - 60]],
        ];
        foreach ($policies as $label => [$table, $where, $params]) {
            $key = match ($table) {
                'sl_sessions' => 'id',
                'sl_rate_limits' => 'bucket',
                'sl_crypto_operations' => 'operation_key',
                'sl_crypto_nonces' => 'nonce_key',
                default => 'cookie_hash',
            };
            $keys = $this->db->all("SELECT $key FROM $table WHERE $where ORDER BY $key LIMIT $batch", $params);
            $removed = 0;
            foreach ($keys as $row) {
                $removed += $this->db
                    ->run("DELETE FROM $table WHERE $key=? AND ($where)", [$row[$key], ...$params])
                    ->rowCount();
            }
            $result[$label] = $removed;
        }
        return $result;
    }
}
