<?php

declare(strict_types=1);

namespace Shortlink;

/** 临时导出只允许直接位于本项目 exports 目录的随机 XLSX 文件。 */
final class ExportFiles
{
    public static function isManaged(array $config, string $path): bool
    {
        $directory = rtrim((string) ($config['app']['storage_dir'] ?? ''), '/\\') . DIRECTORY_SEPARATOR . 'exports';
        $root = realpath($directory);
        if ($root === false || is_link($directory) || is_link($path)) {
            return false;
        }
        if (!preg_match('/^[a-f0-9]{40}\.xlsx$/D', basename($path))) {
            return false;
        }
        $parent = realpath(dirname($path));
        return $parent !== false && self::normalize($parent) === self::normalize($root);
    }

    public static function remove(array $config, string $path): bool
    {
        if (!self::isManaged($config, $path)) {
            return false;
        }
        if (!file_exists($path)) {
            return true;
        }
        return is_file($path) && @unlink($path);
    }

    private static function normalize(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        return PHP_OS_FAMILY === 'Windows' ? strtolower($normalized) : $normalized;
    }
}
