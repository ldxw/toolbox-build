<?php

namespace plugin\utility\svtool\lib;

use RuntimeException;

/**
 * 国内 EdgeOne 短视频解析 API 客户端（对接 shortv-edge）。
 *
 * 支持配置多个 API 端点：后台「插件变量」里每个接口一组扁平变量：
 * api1_base / api1_name、api2_base / api2_name ...（值都是纯文本，无 JSON 双引号，
 * 不会破坏后台单行输入框的 value 属性）；key/origin 每接口可单独配 apiN_key /
 * apiN_origin，留空则用公共 api_key / origin。请求按 selector（索引或接口名）
 * 选中一个，选中状态存静态字段（PHP 每请求独立，天然隔离），未指定时用第一个。
 * 兼容旧的 apis（JSON 数组）与单套 api_base/api_key/origin 配置。
 *
 * /api/user 额外需要服务端鉴权：API 侧 USER_API_KEY 对应请求头 X-API-Key，
 * 每接口可用 apiN_user_key（或公共 user_key）单独配，留空回退到 apiN_key /
 * api_key。/api/parse 与 /api/proxy 不校验 key，只有 /api/user 用该头。
 *
 * 该 API 是聚合式的：一个 /api/parse 按分享链接域名自动分派到 13 个平台，
 * 另配 /api/proxy 流式代理媒体直链（注入对应平台 Referer，绕开 403 防盗链）、
 * /api/user 抓用户主页作品（需登录 Cookie + X-API-Key）、/api/health 静态探活。
 *
 * API 返回裸业务 JSON：{code:int, msg:string, data:mixed}，code=200 为成功。
 * HTTP 非 2xx 或 code≠200 时抛 EoException，由上层决定如何提示。
 */
class EoClient
{
    /** 完全没配置 api_base 时的占位域名，解析会失败并给出明确提示 */
    private const DEFAULT_BASE = 'https://EO_API_HOST';

    /** @var array<int,array>|null 全部 API 配置 */
    private static ?array $apiList = null;
    /** @var array|null 当前选中的 API */
    private static ?array $current = null;

    /** 读 plugin_vars_svtool 的键值对为 name=>value 映射 */
    private static function vars(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $out = [];
        if (function_exists('config_get')) {
            $raw = (string)config_get('plugin_vars_svtool', '');
            if ($raw !== '') {
                $rows = json_decode($raw, true);
                if (is_array($rows)) {
                    foreach ($rows as $row) {
                        if (is_array($row) && isset($row['name'])) {
                            $out[(string)$row['name']] = trim((string)($row['value'] ?? ''));
                        }
                    }
                }
            }
        }
        return $cache = $out;
    }

    private static function conf(string $name, string $default = ''): string
    {
        $vars = self::vars();
        if (isset($vars[$name]) && $vars[$name] !== '') return $vars[$name];
        if (function_exists('config_get')) {
            $v = trim((string)config_get('svtool_eo_' . $name, ''));
            if ($v !== '') return $v;
        }
        return $default;
    }

    /**
     * 全部 API。优先扁平变量 apiN_base / apiN_name（N 从 1 连续递增，遇到空 base 即止），
     * 每项 key/origin 可用 apiN_key / apiN_origin 单独覆盖，留空回退公共 api_key / origin；
     * user_key 用 apiN_user_key 单独配，留空回退 apiN_key / api_key。
     * 其次兼容旧的 apis（JSON 数组）与单套 api_base/api_key/origin。
     */
    public static function all(): array
    {
        if (self::$apiList !== null) return self::$apiList;
        $list = [];

        // 新格式：api1_base / api1_name / api1_key / api1_origin / api1_user_key，N 递增到空 base 为止
        for ($n = 1; $n <= 50; $n++) {
            $base = self::conf('api' . $n . '_base', '');
            if ($base === '') break;
            $key = self::conf('api' . $n . '_key', '') ?: self::conf('api_key', '');
            $list[] = [
                'name'     => self::conf('api' . $n . '_name', '') ?: ('接口 ' . $n),
                'base'     => rtrim($base, '/'),
                'key'      => $key,
                'user_key' => self::conf('api' . $n . '_user_key', '') ?: self::conf('user_key', '') ?: $key,
                'origin'   => self::conf('api' . $n . '_origin', '') ?: self::conf('origin', ''),
            ];
        }

        // 旧格式：apis（JSON 数组），仅在新格式一个都没配时启用
        if (!$list) {
            $raw = self::conf('apis', '');
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $row) {
                        if (!is_array($row)) continue;
                        $base = trim((string)($row['base'] ?? ''));
                        if ($base === '') continue;
                        $key = trim((string)($row['key'] ?? ''));
                        $list[] = [
                            'name'     => trim((string)($row['name'] ?? '')) ?: ('接口 ' . (count($list) + 1)),
                            'base'     => rtrim($base, '/'),
                            'key'      => $key,
                            'user_key' => trim((string)($row['user_key'] ?? '')) ?: $key,
                            'origin'   => trim((string)($row['origin'] ?? '')),
                        ];
                    }
                }
            }
        }

        // 最旧格式：单套 api_base，视为一个默认接口
        if (!$list) {
            $base = self::conf('api_base', '');
            $key = self::conf('api_key', '');
            $list[] = [
                'name'     => '默认接口',
                'base'     => $base !== '' ? rtrim($base, '/') : self::DEFAULT_BASE,
                'key'      => $key,
                'user_key' => self::conf('user_key', '') ?: $key,
                'origin'   => self::conf('origin', ''),
            ];
        }
        return self::$apiList = $list;
    }

    /** 按 selector（索引数字或接口名）选中当前 API，选不到回退第一项 */
    public static function select($selector): array
    {
        $list = self::all();
        $cur = $list[0];
        if ($selector !== null && $selector !== '') {
            foreach ($list as $i => $item) {
                if ((string)$selector === (string)$i || (string)$selector === $item['name']) {
                    $cur = $item;
                    break;
                }
            }
        }
        self::$current = $cur;
        return $cur;
    }

    public static function current(): array
    {
        if (self::$current === null) self::select(null);
        return self::$current;
    }

    /** 供前端渲染接口切换按钮的精简列表 */
    public static function choices(): array
    {
        $out = [];
        foreach (self::all() as $i => $item) {
            $out[] = [
                'index'      => $i,
                'name'       => $item['name'],
                'configured' => stripos($item['base'], 'EO_API_HOST') === false,
            ];
        }
        return $out;
    }

    /** 当前选中项在列表中的索引 */
    public static function currentIndex(): int
    {
        $cur = self::current();
        foreach (self::all() as $i => $item) {
            if ($item['base'] === $cur['base'] && $item['name'] === $cur['name']) return $i;
        }
        return 0;
    }

    public static function base(): string
    {
        return self::current()['base'];
    }

    /** 当前选中的 API 是否已配成真实域名 */
    public static function configured(): bool
    {
        $base = self::current()['base'];
        return $base !== '' && stripos($base, 'EO_API_HOST') === false;
    }

    /** 当前选中的 API 是否配了 /api/user 鉴权 key */
    public static function userKeyConfigured(): bool
    {
        return self::current()['user_key'] !== '';
    }

    /**
     * 当前站点来源域名。API 侧 ALLOWED_ORIGINS 按 Origin/Referer 的主机名放行，
     * 未显式配 origin 时自动带当前站点域名，避免解析请求因无来源头被 403。
     */
    private static function siteOrigin(): string
    {
        $origin = '';
        if (function_exists('request')) {
            try {
                $domain = (string)request()->domain();
                if ($domain !== '' && stripos($domain, 'http') === 0) $origin = $domain;
            } catch (\Throwable $e) {}
        }
        if ($origin === '' && !empty($_SERVER['HTTP_HOST'])) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $origin = $scheme . '://' . $_SERVER['HTTP_HOST'];
        }
        return rtrim($origin, '/');
    }

    private static function headers(): array
    {
        $cur = self::current();
        $h = ['accept: application/json,text/plain,*/*'];
        if ($cur['key'] !== '') $h[] = 'x-api-key: ' . $cur['key'];
        $origin = $cur['origin'] !== '' ? $cur['origin'] : self::siteOrigin();
        if ($origin !== '') {
            if (strpos($origin, '://') === false) $origin = 'https://' . $origin;
            $parts = parse_url($origin);
            if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                $host = $parts['scheme'] . '://' . $parts['host'];
                $h[] = 'origin: ' . $host;
                $h[] = 'referer: ' . $host . '/';
            }
        }
        return $h;
    }

    /** /api/user 专用头：确保 x-api-key 用 user_key（单独配时覆盖通用 key） */
    private static function userHeaders(): array
    {
        $key = self::current()['user_key'];
        if ($key === '') return self::headers();
        $h = [];
        foreach (self::headers() as $line) {
            if (stripos($line, 'x-api-key:') === 0) continue;
            $h[] = $line;
        }
        $h[] = 'x-api-key: ' . $key;
        return $h;
    }

    /** 校验 HTTP 状态与业务 code，解出 data */
    private static function decode(array $res): array
    {
        $status = (int)($res['status'] ?? 0);
        $text = (string)($res['body'] ?? '');
        $data = json_decode($text, true);
        if ($status < 200 || $status >= 300) {
            throw new EoException('API HTTP ' . $status, $status);
        }
        if (!is_array($data)) {
            throw new EoException('API 返回非 JSON 数据');
        }
        $code = (int)($data['code'] ?? 0);
        if ($code !== 200) {
            throw new EoException((string)($data['msg'] ?? 'API 解析失败'), $code);
        }
        $payload = $data['data'] ?? [];
        return is_array($payload) ? $payload : ['data' => $payload];
    }

    /** GET /api/parse?url=... —— 聚合解析，返回统一媒体 JSON，并补 _platform */
    public static function parse(string $url): array
    {
        $endpoint = self::base() . '/api/parse';
        $query = http_build_query(['url' => $url]);
        try {
            $res = Http::get($endpoint . '?' . $query, self::headers(), '', 30);
        } catch (\Throwable $e) {
            throw new EoException('API 请求失败：' . $e->getMessage());
        }
        $data = self::decode($res);
        if (!isset($data['_platform'])) {
            $data['_platform'] = self::detectPlatform($url);
        }
        return $data;
    }

    /** GET /api/user?url=|id=&count= —— 用户主页作品列表（带 X-API-Key 鉴权） */
    public static function user(string $q, int $count = 18): array
    {
        $key = preg_match('/^MS4wLjABAAAA[A-Za-z0-9_-]+$/', $q) ? 'id' : 'url';
        $endpoint = self::base() . '/api/user?' . http_build_query([$key => $q, 'count' => $count]);
        try {
            $res = Http::get($endpoint, self::userHeaders(), '', 30);
        } catch (\Throwable $e) {
            throw new EoException('API 请求失败：' . $e->getMessage());
        }
        return self::decode($res);
    }

    /**
     * GET /api/comment —— 抖音作品评论/回复（游客态，公开接口无需 key）。
     * $rawId 可为作品 aweme_id 或抖音分享链接；带 $commentId 时抓该条评论的回复。
     */
    public static function comment(string $rawId, string $commentId = '', int $cursor = 0, int $count = 20): array
    {
        $query = ['id' => $rawId, 'cursor' => $cursor, 'count' => $count];
        if ($commentId !== '') $query['comment_id'] = $commentId;
        $endpoint = self::base() . '/api/comment?' . http_build_query($query);
        try {
            $res = Http::get($endpoint, self::headers(), '', 30);
        } catch (\Throwable $e) {
            throw new EoException('评论接口请求失败：' . $e->getMessage());
        }
        return self::decode($res);
    }

    /** GET /api/health —— 静态探活 */
    public static function health(): array
    {
        try {
            $res = Http::get(self::base() . '/api/health', self::headers(), '', 10);
        } catch (\Throwable $e) {
            throw new EoException('API 探活失败：' . $e->getMessage());
        }
        return self::decode($res);
    }

    /**
     * 当前选中 API 的可用性探针。EO 是聚合入口，只暴露 /api/health，
     * 返回结构与旧 Probe::check 一致，前端状态灯渲染无需区分。
     */
    public static function probe(): array
    {
        $t0 = (int)(microtime(true) * 1000);
        $ms = function () use ($t0) { return (int)(microtime(true) * 1000) - $t0; };
        $name = self::current()['name'];
        if (!self::configured()) {
            return ['ok' => false, 'status' => 'down', 'detail' => $name . '：未配置（请在后台填 api1_base）', 'risk' => '', 'ms' => $ms()];
        }
        try {
            $data = self::health();
            if (strtolower((string)($data['status'] ?? '')) === 'ok') {
                return ['ok' => true, 'status' => 'ok', 'detail' => $name . '：EO 聚合 API 正常（国内出口，全平台统一解析）', 'risk' => '', 'ms' => $ms()];
            }
            return ['ok' => false, 'status' => 'down', 'detail' => $name . '：返回异常 ' . json_encode($data, JSON_UNESCAPED_UNICODE), 'risk' => '', 'ms' => $ms()];
        } catch (\Throwable $e) {
            $code = method_exists($e, 'getUpstreamCode') ? $e->getUpstreamCode() : 0;
            $msg = $e->getMessage();
            $risk = '';
            $status = 'down';
            if ($code === 403 || $code === 429) {
                $status = 'risk';
                $risk = 'HTTP_' . $code;
            } elseif (strpos($msg, '白名单') !== false || strpos($msg, '403') !== false) {
                $status = 'risk';
                $risk = 'ALLOWED_ORIGINS';
            }
            return ['ok' => false, 'status' => $status, 'detail' => $name . '：' . $msg, 'risk' => $risk, 'ms' => $ms()];
        }
    }

    /** 生成媒体代理地址（跟随当前选中 API 的 base） */
    public static function proxyUrl(string $mediaUrl, string $type = 'douyin', bool $download = false, string $mediaType = ''): string
    {
        $query = [
            'proxyurl' => $mediaUrl,
            'type' => $type,
            'download' => $download ? 'true' : 'false',
        ];
        if ($mediaType !== '') $query['mediatype'] = $mediaType;
        return self::base() . '/api/proxy?' . http_build_query($query);
    }

    /** 按分享链接域名推断平台 key（对齐 shortv-edge 的 detectPlatformKey） */
    public static function detectPlatform(string $url): string
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '') return 'douyin';
        $map = [
            'douyin' => ['douyin.com', 'iesdouyin.com'],
            'weibo' => ['weibo.com', 'weibo.cn', 't.cn'],
            'bilibili' => ['bilibili.com', 'b23.tv'],
            'kuaishou' => ['kuaishou.com', 'gifshow.com', 'kwai.com'],
            'xiaohongshu' => ['xiaohongshu.com', 'xhslink.com', 'xhs.com'],
            'doubao' => ['doubao.com'],
            'jimeng' => ['jimeng.jianying.com'],
            'toutiao' => ['toutiao.com', 'toutiaovideo.com', 'ixigua.com'],
            'zuiyou' => ['xiaochuankeji.cn', 'zuiyou.com'],
            'pixia' => ['pipix.com'],
            'pigx' => ['pipigx.com', 'ippzone.com'],
            'wangyiyun' => ['music.163.com', '163cn.tv', '163.com'],
        ];
        foreach ($map as $key => $domains) {
            foreach ($domains as $d) {
                if ($host === $d || substr($host, -(strlen($d) + 1)) === '.' . $d) return $key;
            }
        }
        return 'douyin';
    }
}

/** API 调用异常，区别于本地错误，便于上层区分处理 */
class EoException extends RuntimeException
{
    private int $upstreamCode;

    public function __construct(string $message, int $upstreamCode = 0)
    {
        parent::__construct($message);
        $this->upstreamCode = $upstreamCode;
    }

    public function getUpstreamCode(): int
    {
        return $this->upstreamCode;
    }
}
