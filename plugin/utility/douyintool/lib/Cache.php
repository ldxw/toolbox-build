<?php

namespace plugin\utility\douyintool\lib;

/**
 * PHP 文件缓存，替代 Cloudflare 的 caches.default。
 *
 * 缓存根目录：<root>/runtime/douyintool_cache（与 Install::UnInstall 清理路径一致）。
 * 键名一律 md5，杜绝目录穿越；值为 serialize 后的任意 PHP 数据。
 */
class Cache
{
    /** @var string|null 缓存根目录（惰性解析，避免无框架环境启动时报错） */
    private static $dir = null;

    private static function dir(): string
    {
        if (self::$dir === null) {
            $root = function_exists('app') ? call_user_func('app')->getRootPath() : (defined('ROOT_PATH') ? ROOT_PATH : sys_get_temp_dir() . DIRECTORY_SEPARATOR);
            self::$dir = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'douyintool_cache';
        }
        if (!is_dir(self::$dir)) {
            @mkdir(self::$dir, 0755, true);
        }
        return self::$dir;
    }

    private static function file(string $key): string
    {
        return self::dir() . DIRECTORY_SEPARATOR . md5($key) . '.cache';
    }

    /**
     * 命中缓存直接返回；未命中执行 $fn，写入缓存后返回。
     *
     * @param string   $key 缓存键
     * @param int      $ttl 有效期秒数，<=0 表示不缓存
     * @param callable $fn  未命中时生成值的回调
     * @return mixed
     */
    public static function remember(string $key, int $ttl, callable $fn): mixed
    {
        $file = self::file($key);
        $stale = null;

        if (is_file($file)) {
            $raw = @file_get_contents($file);
            if ($raw !== false) {
                $entry = @unserialize($raw);
                if (is_array($entry) && array_key_exists('data', $entry)) {
                    if (isset($entry['expire']) && $entry['expire'] > time()) {
                        if ($ttl > 0) return $entry['data'];
                    } else {
                        // 已过期：留作 stale-on-error（LKG）兜底
                        $stale = $entry['data'];
                    }
                }
            }
        }

        try {
            $value = $fn();
        } catch (\Throwable $e) {
            if ($stale !== null) return $stale; // 抓取失败 → 返回上一份缓存
            throw $e;
        }

        if ($ttl > 0) self::put($key, $ttl, $value);
        return $value;
    }

    /** 强制写入/刷新一个缓存键 */
    public static function put(string $key, int $ttl, mixed $value): void
    {
        if ($ttl <= 0) return;
        $file = self::file($key);
        $entry = ['expire' => time() + $ttl, 'data' => $value];
        $tmp = $file . '.' . getmypid() . '.tmp';
        @file_put_contents($tmp, serialize($entry), LOCK_EX);
        @rename($tmp, $file);
    }

    /** 读取过期兜底值（忽略 TTL，仅取现存数据；无则 null） */
    public static function stale(string $key): mixed
    {
        $file = self::file($key);
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        if ($raw === false) return null;
        $entry = @unserialize($raw);
        return (is_array($entry) && array_key_exists('data', $entry)) ? $entry['data'] : null;
    }

    /** 主动删除一个缓存键 */
    public static function forget(string $key): void
    {
        $file = self::file($key);
        if (is_file($file)) @unlink($file);
    }

    /** 清空整个缓存目录 */
    public static function flush(): void
    {
        $dir = self::dir();
        if (!is_dir($dir)) return;
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.cache') as $file) {
            @unlink($file);
        }
    }
}
