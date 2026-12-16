<?php

namespace plugin\utility\douyintool\lib;

/**
 * 简单按 IP + scope（方法/路由）的滑动窗口限流，对齐原版 index.js：
 *   RATE = { windowMs: 60000, max: 150 }，/api/health 由调用方豁免。
 *
 * 计数落文件（PHP-FPM 每请求进程会重置，故用文件持久化 + flock 保证并发安全）。
 */
class RateLimit
{
    const WINDOW_MS = 60000;
    const MAX = 150;

    /** @var string|null */
    private static $dir = null;

    private static function dir(): string
    {
        if (self::$dir === null) {
            $root = function_exists('app') ? call_user_func('app')->getRootPath() : (defined('ROOT_PATH') ? ROOT_PATH : sys_get_temp_dir() . DIRECTORY_SEPARATOR);
            self::$dir = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'douyintool_cache' . DIRECTORY_SEPARATOR . 'rl';
        }
        if (!is_dir(self::$dir)) @mkdir(self::$dir, 0755, true);
        return self::$dir;
    }

    /**
     * 检查本次请求是否放行。
     *
     * @param string $scope 作用域，通常传方法名或路由（如 'comments' / 'hot'）。
     * @return bool true=放行，false=超出配额（调用方应回 429 + Retry-After: 60）。
     */
    public static function check(string $scope): bool
    {
        $ip = self::clientIp();
        $key = md5($ip . '|' . $scope);
        $file = self::dir() . DIRECTORY_SEPARATOR . $key . '.rl';
        $now = intval(microtime(true) * 1000);

        $fp = @fopen($file, 'c+');
        if ($fp === false) return true; // 无法落盘时放行，避免限流组件本身拖垮服务
        flock($fp, LOCK_EX);

        $data = stream_get_contents($fp);
        $bucket = json_decode((string)$data, true);
        if (!is_array($bucket) || !isset($bucket['start'])) {
            $bucket = ['start' => $now, 'count' => 1];
        } elseif ($now - intval($bucket['start']) >= self::WINDOW_MS) {
            $bucket = ['start' => $now, 'count' => 1];
        } else {
            $bucket['count'] = intval($bucket['count']) + 1;
        }

        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($bucket));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        return intval($bucket['count']) <= self::MAX;
    }

    /** 客户端 IP：优先常见代理头，回退 REMOTE_ADDR */
    public static function clientIp(): string
    {
        $server = $_SERVER ?? [];
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $name) {
            if (!empty($server[$name])) {
                $ip = trim(explode(',', $server[$name])[0]);
                if ($ip !== '') return $ip;
            }
        }
        return 'local';
    }

    /** 重置某 IP+scope 的计数（测试/运维用） */
    public static function reset(string $scope): void
    {
        $file = self::dir() . DIRECTORY_SEPARATOR . md5(self::clientIp() . '|' . $scope) . '.rl';
        if (is_file($file)) @unlink($file);
    }
}
