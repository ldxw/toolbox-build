<?php

namespace plugin\utility\douyintool\lib;

/**
 * 公共基础工具 + 归一化数组结构约定。
 *
 * 归一化结果约定（两个数据层与前端统一）：
 *   成功: ['code' => 0,    'data' => mixed, 'message' => '']
 *   失败: ['code' => <int>, 'data' => null, 'message' => <string>]
 * 前端只认这一种形状；code=0 为成功，其余为错误码。
 */
class Base
{
    const CODE_OK = 0;
    const CODE_ERROR = 1;

    /** @var array 可选 UA 池（selected UA 必须贯穿签名与请求头） */
    private static $UAS = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/149.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Safari/537.36',
    ];

    /* ------------------------------------------------------------------ */
    /* 归一化结构                                                           */
    /* ------------------------------------------------------------------ */

    public static function ok(mixed $data): array
    {
        return ['code' => self::CODE_OK, 'data' => $data, 'message' => ''];
    }

    public static function fail(string $message, int $code = self::CODE_ERROR, mixed $data = null): array
    {
        return ['code' => $code, 'data' => $data, 'message' => $message];
    }

    /* ------------------------------------------------------------------ */
    /* URL / 参数工具                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * 把 pairs 按 key 字典序稳定排序（某些接口要求参数排序后再签名）。
     *
     * @param array $pairs [[k,v], ...] 或关联数组
     * @return array [[k,v], ...]
     */
    public static function sortPairs(array $pairs): array
    {
        $normalized = Sign::normalizePairs($pairs);
        usort($normalized, function ($a, $b) {
            $cmp = strcmp($a[0], $b[0]);
            return $cmp !== 0 ? $cmp : strcmp($a[1], $b[1]);
        });
        return $normalized;
    }

    /**
     * 用给定编码方式把 pairs 拼成 query 串（保持顺序）。
     */
    public static function buildQuery(array $pairs, bool $strict = false): string
    {
        $out = [];
        foreach (Sign::normalizePairs($pairs) as $pair) {
            $enc = $strict ? Sign::encodeStrict($pair[1]) : Sign::encodeLoose($pair[1]);
            $out[] = $pair[0] . '=' . $enc;
        }
        return implode('&', $out);
    }

    /** 随机挑选一个 UA（选定后须贯穿签名与请求头，保持一致） */
    public static function randomUa(): string
    {
        return self::$UAS[array_rand(self::$UAS)];
    }

    /** 默认设备指纹的 UA */
    public static function defaultUa(): string
    {
        return Seeds::device()['ua'];
    }

    /* ------------------------------------------------------------------ */
    /* Web 公共参数（逐字取自 device.js 的 webParams）                       */
    /* ------------------------------------------------------------------ */

    /**
     * 生成 Web 端 28 项公共查询参数（有序 pairs，顺序即抖音客户端顺序）。
     *
     * @param array|null $device Seeds::device() 的返回值；null 用默认设备。
     * @return array [[key, value], ...]
     */
    public static function webParams(?array $device = null): array
    {
        $device = $device ?? Seeds::device();
        $screen = $device['screen'] ?? [1920, 1080];
        $sw = (string)($screen[0] ?? 1920);
        $sh = (string)($screen[1] ?? 1080);
        $major = explode('.', (string)($device['browser_version'] ?? '150.0.0.0'))[0];
        $cores = (string)($device['hardware_concurrency'] ?? 16);
        $memory = (string)($device['device_memory'] ?? 16);

        return [
            ['device_platform', 'webapp'],
            ['aid', '6383'],
            ['channel', 'channel_pc_web'],
            ['update_version_code', '170400'],
            ['pc_client_type', '1'],
            ['pc_libra_divert', 'Windows'],
            ['support_h265', '1'],
            ['support_dash', '1'],
            ['cpu_core_num', $cores],
            ['version_code', '170400'],
            ['version_name', '17.4.0'],
            ['cookie_enabled', 'true'],
            ['screen_width', $sw],
            ['screen_height', $sh],
            ['browser_language', 'zh-CN'],
            ['browser_platform', $device['platform'] ?? 'Win32'],
            ['browser_name', $device['browser'] ?? 'Chrome'],
            ['browser_version', $major . '.0.0.0'],
            ['browser_online', 'true'],
            ['engine_name', 'Blink'],
            ['engine_version', $major . '.0.0.0'],
            ['os_name', 'Windows'],
            ['os_version', '10'],
            ['device_memory', $memory],
            ['platform', 'PC'],
            ['downlink', '10'],
            ['effective_type', '4g'],
            ['round_trip_time', '0'],
        ];
    }

    /**
     * 从设备指纹推导 a_bogus 用的 geo 数组（规则取自 abogus.js 的 geoFromDevice）。
     * 注意 Sign 内部对 www 使用已验证的硬编码 $GEO；本方法仅供需要自定义设备的调用方参考。
     */
    public static function geoFromDevice(?array $device = null): array
    {
        $device = $device ?? Seeds::device();
        $s = $device['screen'] ?? [1920, 1080, 1920, 1040];
        $w = $device['window'] ?? [1920, 1040, 1920, 953];
        return [
            $s[0] ?? 1920, $w[3] ?? 953, $s[0] ?? 1920, $w[1] ?? 1040,
            $s[0] ?? 1920, $w[3] ?? 953, $s[0] ?? 1920, $s[1] ?? 1080,
        ];
    }

    /** 随机 msToken（Length 默认 128，字符集与 videoparse 一致） */
    public static function randomToken(int $length = 128): string
    {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $bytes = random_bytes($length);
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[ord($bytes[$i]) & 63];
        }
        return $out;
    }
}
