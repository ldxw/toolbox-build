<?php

namespace plugin\utility\douyintool\lib;

use Exception;

/**
 * 快手数据层（游客态 SSR）。
 *
 * 从原版 kuaishou.js 1:1 移植，输出结构与抖音侧共用同一套 UI：
 *   - 分享页 c.kuaishou.com/fw/... 的 HTML 内嵌完整 window.INIT_STATE，无需签名与登录；
 *   - 短链只读取 302 Location，不跟随落地页（www / gifshow 从 CF 出口不可达）；
 *   - 评论接口必须 POST + JSON body，GET 同参数只返回 {"result":1}，故内部自建 httpPost。
 *
 * 输出全部为归一化关联数组，字段逐一对齐原版 normalize*。
 */
class Kuaishou
{
    const PAGE_HOST = 'https://c.kuaishou.com';
    const MOBILE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    /** 快手系域名白名单：画传/视频/图片/直播页都在这里。 */
    const KS_HOST_RE = '/(^|\.)(kuaishou\.com|gifshow\.com|chenzhongtech\.com|kwaicdn\.com|yximgs\.com)$/i';

    /* ================================================================== */
    /* 基础工具                                                            */
    /* ================================================================== */

    /** DouyinError 等价物：统一抛 \Exception，code 用业务码、status 用 HTTP 码。 */
    private static function err(string $message, string $code, int $status): void
    {
        throw new Exception($message, $status);
    }

    private static function cleanUrl(string $s): string
    {
        return preg_replace('/[，。,.!?！？)）\]】]+$/u', '', $s) ?? $s;
    }

    private static function safeId($value): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_.-]/', '', trim((string)($value ?? ''))) ?? '', 0, 64);
    }

    private static function num($v): int
    {
        return is_int($v) ? $v : (int)(is_numeric($v) ? $v : 0);
    }

    /** JS Number(v)||0 语义：非数字/NaN → 0，浮点截断由调用处决定。 */
    private static function number($v): float
    {
        if (is_int($v) || is_float($v)) {
            return (float)$v;
        }
        return is_numeric($v) ? (float)$v : 0.0;
    }

    private static function toHttps($u): string
    {
        return preg_replace('#^http://#i', 'https://', (string)($u ?? '')) ?? (string)($u ?? '');
    }

    private static function firstUrl($list): string
    {
        if (!is_array($list) || !array_key_exists(0, $list)) {
            return '';
        }
        $first = $list[0];
        if (is_string($first)) {
            return $first;
        }
        if (is_array($first) && isset($first['url'])) {
            return (string)$first['url'];
        }
        return '';
    }

    public static function isKuaishouHost($host): bool
    {
        return (bool)preg_match(self::KS_HOST_RE, strtolower((string)($host ?? '')));
    }

    /** 从一段文本里抽出第一个快手链接（末尾标点会被去掉）。 */
    public static function extractKuaishouUrl($text): string
    {
        $s = (string)($text ?? '');
        if (!preg_match_all('#https?://[^\s<>"\']+#i', $s, $matches)) {
            return '';
        }
        foreach ($matches[0] as $raw) {
            $url = self::cleanUrl($raw);
            $host = parse_url($url, PHP_URL_HOST);
            if ($host && self::isKuaishouHost($host)) {
                return $url;
            }
        }
        return '';
    }

    private static function isShortShare($value): bool
    {
        $s = (string)($value ?? '');
        return stripos($s, 'v.kuaishou.com') !== false || (bool)preg_match('#kuaishou\.com/f/#i', $s);
    }

    /** 解析链接为 {platform,type,id,url}。type ∈ video|live|user。 */
    public static function parseKuaishouUrl($raw): ?array
    {
        $raw = (string)($raw ?? '');
        $parts = parse_url($raw);
        if (!$parts || !isset($parts['host']) || !self::isKuaishouHost($parts['host'])) {
            return null;
        }
        $path = rawurldecode((string)($parts['path'] ?? ''));

        if (preg_match('#/(?:fw/)?photo/([A-Za-z0-9_-]{5,})#', $path, $m)
            || preg_match('#/short-video/([A-Za-z0-9_-]{5,})#', $path, $m)) {
            return ['platform' => 'kuaishou', 'type' => 'video', 'id' => $m[1], 'url' => $raw];
        }
        if (preg_match('#/(?:fw/)?live/([A-Za-z0-9_.\-]{2,})#', $path, $m)) {
            return ['platform' => 'kuaishou', 'type' => 'live', 'id' => $m[1], 'url' => $raw];
        }
        if (preg_match('#/(?:fw/)?user/([A-Za-z0-9_.\-]{3,})#', $path, $m)
            || preg_match('#/profile/([A-Za-z0-9_.\-]{3,})#', $path, $m)) {
            return ['platform' => 'kuaishou', 'type' => 'user', 'id' => $m[1], 'url' => $raw];
        }
        return null;
    }

    /** 把不可达的 www/gifshow 主机改写为 c.kuaishou.com，用于短链 302 探测。 */
    private static function shortHostRewrite($raw): string
    {
        $raw = (string)($raw ?? '');
        $parts = parse_url($raw);
        if (!$parts || !isset($parts['host'])) {
            return $raw;
        }
        $host = strtolower($parts['host']);
        $rewrite = ['www.kuaishou.com', 'm.gifshow.com', 'www.gifshow.com', 'm.chenzhongtech.com'];
        if (!in_array($host, $rewrite, true)) {
            return $raw;
        }
        $scheme = 'https';
        $hostPort = 'c.kuaishou.com';
        $path = $parts['path'] ?? '';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        return $scheme . '://' . $hostPort . $path . $query;
    }

    /** 规范化为可抓取的分享页地址。 */
    public static function toKuaishouPage($raw): string
    {
        $parsed = self::parseKuaishouUrl($raw);
        if (!$parsed) {
            return '';
        }
        if ($parsed['type'] === 'video') {
            return self::PAGE_HOST . '/fw/photo/' . $parsed['id'];
        }
        $parts = parse_url((string)$raw);
        if (!$parts || !isset($parts['host'])) {
            return (string)$raw;
        }
        $host = strtolower($parts['host']);
        if ($host !== 'c.kuaishou.com' && $host !== 'v.m.chenzhongtech.com') {
            $parts['host'] = 'c.kuaishou.com';
            $parts['scheme'] = 'https';
            unset($parts['port']);
        }
        return self::buildUrl($parts);
    }

    /** 由 parse_url 结果拼回 URL。 */
    private static function buildUrl(array $parts): string
    {
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = $parts['path'] ?? '';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
        return $scheme . '://' . $host . $port . $path . $query . $fragment;
    }

    /* ================================================================== */
    /* HTTP 层：GET 走公共库，POST/302 自建 curl                            */
    /* ================================================================== */

    private static function pageHeaders(): array
    {
        return [
            'user-agent' => self::MOBILE_UA,
            'accept' => '*/*',
            'accept-language' => 'zh-CN,zh;q=0.9',
        ];
    }

    private static function guestCookie(): string
    {
        return 'did=web_' . bin2hex(random_bytes(16));
    }

    /**
     * 统一的 GET 封装：优先调用公共库 Http::get，未落地时回退 curl。
     * 返回 ['status'=>int,'body'=>string,'headers'=>array]。
     */
    private static function httpGet(string $url, array $headers = [], string $cookie = '', int $timeout = 12): array
    {
        if (class_exists('plugin\\utility\\douyintool\\lib\\Http')) {
            $res = Http::get($url, $headers, $cookie, $timeout);
            if (is_array($res)) {
                return [
                    'status' => (int)($res['status'] ?? 0),
                    'body' => (string)($res['body'] ?? ''),
                    'headers' => is_array($res['headers'] ?? null) ? $res['headers'] : [],
                ];
            }
        }
        return self::curlRequest($url, $headers, $cookie, true, $timeout);
    }

    /** POST + JSON body（评论/回复专用，公共库 Http::get 不发 POST）。 */
    private static function httpPost(string $url, array $headers, string $body, string $cookie = '', int $timeout = 10): array
    {
        return self::curlRequest($url, $headers, $cookie, false, $timeout, $body);
    }

    /**
     * curl 底层。$follow=true 跟随重定向；POST 时带 $body。
     * headers 形如 ['user-agent'=>'...']，自动展开为 "k: v"。
     */
    private static function curlRequest(string $url, array $headers, string $cookie, bool $follow, int $timeout, ?string $body = null): array
    {
        if (!function_exists('curl_init')) {
            self::err('运行环境缺少 curl 扩展', 'NO_CURL', 500);
        }
        $ch = curl_init();
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => $headers['user-agent'] ?? self::MOBILE_UA,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_COOKIE => $cookie,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => 'gzip',
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_RETURNTRANSFER => 1,
            CURLOPT_HEADER => false,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [
            'status' => $status,
            'body' => $response === false ? '' : (string)$response,
            'headers' => [],
        ];
    }

    /**
     * 手动走 302 链（curl 强制不跟随），落地到可解析的分享页就停。
     * 绝不读取 www/gifshow 落地页响应体。
     */
    public static function followKuaishou($rawUrl): string
    {
        $current = (string)($rawUrl ?? '');
        for ($hop = 0; $hop < 3; $hop++) {
            $parts = parse_url($current);
            if (!$parts || !isset($parts['host']) || !self::isKuaishouHost($parts['host'])) {
                return $current;
            }
            $requestUrl = self::shortHostRewrite($current);
            $location = self::curlRedirectLocation($requestUrl);
            if (!$location) {
                break;
            }
            $current = self::resolveUrl($location, $current);
            $page = self::toKuaishouPage($current);
            if ($page) {
                return $page;
            }
        }
        return $current;
    }

    /** 只取 Location 头，不跟随、不读 body。 */
    private static function curlRedirectLocation(string $url): string
    {
        if (!function_exists('curl_init')) {
            return '';
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => self::MOBILE_UA,
            CURLOPT_HTTPHEADER => ['Accept: */*', 'Accept-Language: zh-CN,zh;q=0.9'],
            CURLOPT_COOKIE => self::guestCookie(),
            CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => 1,
            CURLOPT_HEADER => true,
            CURLOPT_NOBODY => true,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        if (!is_string($raw)) {
            return '';
        }
        if (preg_match('#^Location:\s*(.+?)\r?$#mi', $raw, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    /** 把可能的相对 Location 解析为绝对 URL。 */
    private static function resolveUrl(string $location, string $base): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        if (!$parts || !isset($parts['host'])) {
            return $location;
        }
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'];
        if (strpos($location, '/') === 0) {
            return $scheme . '://' . $host . $location;
        }
        $basePath = $parts['path'] ?? '/';
        $dir = substr($basePath, 0, (int)strrpos($basePath, '/') + 1);
        return $scheme . '://' . $host . $dir . $location;
    }

    /** 文本 → 解析结果（视频/直播/账号）。 */
    public static function resolveKuaishou($text): array
    {
        $input = trim((string)($text ?? ''));
        if ($input === '') {
            self::err('请粘贴快手分享口令或链接', 'BAD_INPUT', 400);
        }
        if (mb_strlen($input, 'UTF-8') > 2000) {
            self::err('内容过长，请只粘贴分享口令或链接', 'BAD_INPUT', 400);
        }

        $direct = self::parseKuaishouUrl($input);
        if ($direct && !self::isShortShare($input)) {
            $direct['url'] = self::toKuaishouPage($input) ?: $direct['url'];
            return $direct;
        }

        $url = self::extractKuaishouUrl($input);
        if (!$url) {
            self::err('没有找到快手链接，请检查是否复制完整', 'BAD_INPUT', 400);
        }

        $final = self::followKuaishou($url);
        $parsed = self::parseKuaishouUrl($final);
        if ($parsed) {
            $parsed['url'] = self::toKuaishouPage($final) ?: $parsed['url'];
            return $parsed;
        }
        self::err('链接已失效或不是快手作品/账号/直播间', 'UNSUPPORTED_URL', 400);
    }

    /** 把页面 HTML 取出；404 与超时分别报错。 */
    private static function fetchTarget(string $target): string
    {
        $lastStatus = 0;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $res = self::httpGet($target, self::pageHeaders(), self::guestCookie(), 12);
            $status = $res['status'];
            $body = $res['body'];
            if ($status >= 200 && $status < 300 && $body !== '') {
                return $body;
            }
            $lastStatus = $status;
            if ($status === 404) {
                break;
            }
        }
        if ($lastStatus === 404) {
            self::err('内容不存在、已删除或暂不公开', 'NOT_FOUND', 404);
        }
        self::err('快手页面打开超时，请稍后重试', 'UPSTREAM_TIMEOUT', 504);
    }

    /* ================================================================== */
    /* INIT_STATE 解析                                                     */
    /* ================================================================== */

    /** 从 $start（一个 `{`）起按括号匹配切出一个 JSON 对象，忽略字符串内括号。 */
    public static function sliceObject(string $html, int $start): ?array
    {
        $depth = 0;
        $inString = false;
        $quote = '';
        $escaped = false;
        $length = strlen($html);
        for ($i = $start; $i < $length; $i++) {
            $ch = $html[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === $quote) {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $inString = true;
                $quote = $ch;
                continue;
            }
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    $parsed = json_decode(substr($html, $start, $i - $start + 1), true);
                    return is_array($parsed) ? $parsed : null;
                }
            }
        }
        return null;
    }

    /** INIT_STATE 可能出现多次（空壳在前），扫到解析出非空对象为止。 */
    public static function readInitState(string $html): ?array
    {
        $marker = 'window.INIT_STATE';
        $from = 0;
        $markerLen = strlen($marker);
        while (($at = strpos($html, $marker, $from)) !== false) {
            $from = $at + $markerLen;
            $brace = strpos($html, '{', $at);
            if ($brace === false) {
                return null;
            }
            $parsed = self::sliceObject($html, $brace);
            if (is_array($parsed) && count($parsed)) {
                return $parsed;
            }
        }
        return null;
    }

    /** 深度优先找第一个满足 $predicate 的节点（含数组元素），最深 7 层。 */
    public static function findDeep($node, callable $predicate, int $depth = 0)
    {
        if ($depth > 7) {
            return null;
        }
        if (is_array($node)) {
            // 纯列表：逐元素下探，不把列表本身交给谓词。
            if (array_is_list($node)) {
                foreach ($node as $item) {
                    $hit = self::findDeep($item, $predicate, $depth + 1);
                    if ($hit !== null) {
                        return $hit;
                    }
                }
                return null;
            }
            if ($predicate($node)) {
                return $node;
            }
            foreach ($node as $value) {
                $hit = self::findDeep($value, $predicate, $depth + 1);
                if ($hit !== null) {
                    return $hit;
                }
            }
        }
        return null;
    }

    /** 图集的全部图片地址。 */
    public static function kuaishouAtlasImages($photo): array
    {
        $atlas = null;
        if (is_array($photo)) {
            if (!empty($photo['atlas']) && is_array($photo['atlas'])) {
                $atlas = $photo['atlas'];
            } elseif (!empty($photo['ext_params']['atlas']) && is_array($photo['ext_params']['atlas'])) {
                $atlas = $photo['ext_params']['atlas'];
            }
        }
        $list = ($atlas && isset($atlas['list']) && is_array($atlas['list'])) ? $atlas['list'] : [];
        if (!$list) {
            return [];
        }

        $rawCdn = '';
        if ($atlas && isset($atlas['cdn'])) {
            if (is_array($atlas['cdn'])) {
                $first = $atlas['cdn'][0] ?? null;
                if (is_array($first) && isset($first['cdn'])) {
                    $rawCdn = $first['cdn'];
                } elseif (is_string($first)) {
                    $rawCdn = $first;
                }
            } elseif (is_string($atlas['cdn'])) {
                $rawCdn = $atlas['cdn'];
            }
        }
        $base = rtrim(preg_replace('#^https?://#i', '', (string)$rawCdn) ?? '', '/');

        $urls = [];
        foreach ($list as $item) {
            $path = is_string($item) ? $item : '';
            if (is_array($item)) {
                $path = isset($item['url']) ? $item['url'] : (isset($item['path']) ? $item['path'] : '');
            }
            if (!$path) {
                continue;
            }
            if (preg_match('#^https?://#i', (string)$path)) {
                $urls[] = self::toHttps($path);
            } elseif ($base) {
                $urls[] = self::toHttps('https://' . $base . (strpos((string)$path, '/') === 0 ? '' : '/') . $path);
            }
        }
        return $urls;
    }

    /* ================================================================== */
    /* Normalizers                                                         */
    /* ================================================================== */

    /** 作品归一化：视频给 qualities，图集给 images。 */
    public static function normalizePhoto(array $photo): array
    {
        $hasVideo = !empty($photo['mainMvUrls']) && is_array($photo['mainMvUrls']);
        $width = self::number($photo['width'] ?? 0);
        $height = self::number($photo['height'] ?? 0);
        $eid = (string)($photo['photoId'] ?? '');
        $sound = (isset($photo['soundTrack']) && is_array($photo['soundTrack'])) ? $photo['soundTrack'] : [];

        $qualities = [];
        if ($hasVideo) {
            foreach ($photo['mainMvUrls'] as $i => $item) {
                $url = is_array($item) ? ($item['url'] ?? '') : '';
                $qualities[] = [
                    'quality' => $i === 0 ? 'origin' : 'backup' . $i,
                    'label' => $i === 0 ? '原画' : '备用线路 ' . $i,
                    'url' => self::toHttps($url),
                    'video_id' => '',
                    'resolution' => $height,
                    'codec' => 'H.264',
                    'bitrate' => 0,
                    'watermark' => false,
                ];
            }
        }

        $atlas = null;
        if (!$hasVideo) {
            if (!empty($photo['atlas']) && is_array($photo['atlas'])) {
                $atlas = $photo['atlas'];
            } elseif (!empty($photo['ext_params']['atlas']) && is_array($photo['ext_params']['atlas'])) {
                $atlas = $photo['ext_params']['atlas'];
            }
        }
        $atlasUrls = $atlas ? self::kuaishouAtlasImages($photo) : [];
        $imageSizes = ($atlas && isset($atlas['size']) && is_array($atlas['size'])) ? $atlas['size'] : [];
        $coverUrl = self::toHttps(self::firstUrl($photo['coverUrls'] ?? []));

        if ($hasVideo) {
            $imageUrls = [];
        } elseif ($atlasUrls) {
            $imageUrls = $atlasUrls;
        } else {
            $imageUrls = $coverUrl ? [$coverUrl] : [];
        }

        $images = [];
        foreach ($imageUrls as $i => $url) {
            $imgSize = $imageSizes[$i] ?? [];
            $w = is_array($imgSize) ? self::number($imgSize['w'] ?? 0) : 0;
            $h = is_array($imgSize) ? self::number($imgSize['h'] ?? 0) : 0;
            $images[] = [
                'url' => $url,
                'download_url' => $url,
                'width' => $w ?: $width,
                'height' => $h ?: $height,
            ];
        }

        $music = !empty($sound['name']) ? [
            'title' => (string)$sound['name'],
            'author' => (string)($sound['artist'] ?? ''),
            'url' => '',
            'cover' => self::toHttps(self::firstUrl($sound['imageUrls'] ?? [])),
        ] : ['title' => '', 'author' => '', 'url' => '', 'cover' => ''];

        $ratio = ($height && $width) ? ($width . ':' . $height) : '';

        return [
            'platform' => 'kuaishou',
            'id' => $eid,
            'type' => $hasVideo ? 'video' : 'images',
            'desc' => (string)($photo['caption'] ?? ''),
            'create_time' => self::num($photo['timestamp'] ?? 0),
            'share_url' => 'https://www.kuaishou.com/short-video/' . $eid,
            'author' => [
                'sec_uid' => '',
                'uid' => (string)($photo['userId'] ?? ''),
                'nickname' => (string)($photo['userName'] ?? ''),
                'unique_id' => '',
                'eid' => (string)($photo['userEid'] ?? ''),
                'avatar' => self::toHttps($photo['headUrl'] ?? ''),
                'signature' => '',
            ],
            'stats' => [
                'digg' => self::num($photo['likeCount'] ?? 0),
                'comment' => self::num($photo['commentCount'] ?? 0),
                'collect' => 0,
                'share' => self::num($photo['forwardCount'] ?? 0) ?: self::num($photo['shareCount'] ?? 0),
                'play' => self::num($photo['viewCount'] ?? 0),
            ],
            'cover' => [
                'url' => $coverUrl ?: ($imageUrls[0] ?? ''),
                'width' => $width,
                'height' => $height,
            ],
            'dynamic_cover' => '',
            'duration' => self::num($photo['duration'] ?? 0),
            'music' => $music,
            'video' => [
                'video_id' => '',
                'width' => $width,
                'height' => $height,
                'ratio' => $ratio,
                'qualities' => $qualities,
                'default_url' => $qualities[0]['url'] ?? '',
            ],
            'images' => $images,
        ];
    }

    /** 主页作品列表项归一化。 */
    public static function normalizeFeedItem(array $item): array
    {
        $living = !empty($item['living']);
        $isVideo = (bool)preg_match('/VIDEO/i', (string)($item['photoType'] ?? ''));
        $coverUrl = !empty($item['coverUrl']) ? $item['coverUrl'] : self::firstUrl($item['coverUrls'] ?? []);
        return [
            'platform' => 'kuaishou',
            'id' => (string)($item['photoId'] ?? ''),
            'type' => $living ? 'live' : ($isVideo ? 'video' : 'images'),
            'desc' => (string)($item['caption'] ?? ''),
            'create_time' => self::num($item['timestamp'] ?? 0),
            'duration' => self::num($item['duration'] ?? 0),
            'cover' => [
                'url' => self::toHttps($coverUrl),
                'width' => self::number($item['width'] ?? 0),
                'height' => self::number($item['height'] ?? 0),
            ],
            'stats' => [
                'digg' => self::num($item['likeCount'] ?? 0),
                'comment' => self::num($item['commentCount'] ?? 0),
                'collect' => 0,
                'share' => self::num($item['forwardCount'] ?? 0),
                'play' => self::num($item['viewCount'] ?? 0),
            ],
            'living' => $living,
        ];
    }

    /** 用户资料归一化。 */
    public static function normalizeUser(array $profile, array $counts = [], array $extras = []): array
    {
        $fan = array_key_exists('fan', $counts) ? $counts['fan'] : ($profile['fan'] ?? 0);
        $photoCount = array_key_exists('photo', $counts) ? $counts['photo'] : ($profile['photo'] ?? 0);
        $avatar = !empty($profile['headurl']) ? $profile['headurl']
            : (self::firstUrl($profile['headurls'] ?? []) ?: self::firstUrl($profile['bigHeadUrls'] ?? []));
        $living = !empty($extras['living']);
        return [
            'platform' => 'kuaishou',
            'sec_uid' => '',
            'uid' => (string)($profile['user_id'] ?? ''),
            'eid' => (string)($profile['eid'] ?? ''),
            'unique_id' => (string)($profile['kwaiId'] ?? ''),
            'short_id' => '',
            'nickname' => (string)($profile['user_name'] ?? ''),
            'avatar' => self::toHttps($avatar),
            'signature' => (string)($profile['user_text'] ?? ''),
            'follower_count' => self::num($fan),
            'following_count' => self::num(array_key_exists('follow', $counts) ? $counts['follow'] : ($profile['follow'] ?? 0)),
            'aweme_count' => self::num($photoCount),
            'total_favorited' => 0,
            'live_status' => $living ? 1 : 0,
            'room_id' => '',
            'web_rid' => $living ? (string)(!empty($profile['kwaiId']) ? $profile['kwaiId'] : ($profile['eid'] ?? '')) : '',
            'room' => null,
            'verified' => !empty($profile['verified']),
        ];
    }

    /** 直播间归一化。 */
    public static function normalizeRoom(array $room, $requestedId = ''): array
    {
        $stream = (isset($room['liveStream']) && is_array($room['liveStream'])) ? $room['liveStream'] : [];
        $owner = (isset($stream['user']) && is_array($stream['user'])) ? $stream['user'] : [];

        $streams = [];
        $multi = (isset($stream['multiResolutionHlsPlayUrls']) && is_array($stream['multiResolutionHlsPlayUrls']))
            ? $stream['multiResolutionHlsPlayUrls'] : [];
        foreach ($multi as $group) {
            if (!is_array($group)) {
                continue;
            }
            $url = self::toHttps(self::firstUrl($group['urls'] ?? []));
            if (!$url) {
                continue;
            }
            $quality = !empty($group['type']) ? $group['type'] : (!empty($group['name']) ? $group['name'] : 'q' . count($streams));
            $label = !empty($group['name']) ? $group['name'] : (!empty($group['shortName']) ? $group['shortName'] : '直播');
            $streams[] = ['quality' => $quality, 'label' => $label, 'hls' => $url, 'flv' => ''];
        }
        if (!$streams && !empty($stream['hlsPlayUrl'])) {
            $streams[] = ['quality' => 'origin', 'label' => '原画', 'hls' => self::toHttps($stream['hlsPlayUrl']), 'flv' => ''];
        }
        $flv = self::toHttps(self::firstUrl($stream['playUrls'] ?? []));
        if ($flv) {
            if ($streams) {
                $streams[count($streams) - 1]['flv'] = $flv;
            } else {
                $streams[] = ['quality' => 'origin', 'label' => '原画', 'hls' => '', 'flv' => $flv];
            }
        }

        $live = !empty($stream['living']) && count($streams) > 0;
        $onlineRaw = (string)($room['currentWatching'] ?? '');
        $onlineDigits = preg_replace('/\D/', '', $onlineRaw) ?? '';
        $counts = (isset($room['counts']) && is_array($room['counts'])) ? $room['counts'] : [];
        $ownerAvatar = !empty($owner['headurl']) ? $owner['headurl'] : self::firstUrl($owner['headurls'] ?? []);

        return [
            'platform' => 'kuaishou',
            'room_id' => (string)($stream['liveStreamId'] ?? ''),
            'web_rid' => (string)(!empty($owner['kwaiId']) ? $owner['kwaiId'] : ($requestedId ?: '')),
            'title' => (string)($stream['caption'] ?? ''),
            'status' => $live ? 2 : 4,
            'status_str' => $live ? 'LIVE' : 'ENDED',
            'is_live' => $live,
            'owner' => [
                'uid' => (string)($owner['user_id'] ?? ''),
                'sec_uid' => '',
                'nickname' => self::visibleName($owner['user_name'] ?? '', '快手主播'),
                'avatar' => self::toHttps($ownerAvatar),
            ],
            'cover' => self::toHttps(!empty($stream['coverUrl']) ? $stream['coverUrl'] : ($stream['originCoverUrl'] ?? '')),
            'online' => (int)$onlineDigits ?: 0,
            'online_str' => $onlineRaw ? ($onlineRaw . ' 人观看') : '',
            'like_count' => self::num($stream['likeUserCount'] ?? 0),
            'total_user_str' => '',
            'default_resolution' => $streams[0]['quality'] ?? '',
            'streams' => $streams,
            'counts' => [
                'fan' => self::num($counts['fanCount'] ?? 0),
                'follow' => self::num($counts['followCount'] ?? 0),
                'photo' => self::num($counts['photoCount'] ?? 0),
            ],
            'danmaku' => false,
        ];
    }

    /** 去掉纯不可见字符的用户名，回退到占位标签。 */
    private static function visibleName($value, string $fallback): string
    {
        $s = (string)($value ?? '');
        return preg_match('/[\x{4e00}-\x{9fa5}A-Za-z0-9]/u', $s) ? $s : $fallback;
    }

    /** 评论用户归一化。 */
    private static function commentUser(array $node): array
    {
        $avatar = !empty($node['headurl']) ? $node['headurl'] : self::firstUrl($node['headurls'] ?? []);
        $name = !empty($node['author_name']) ? $node['author_name'] : ($node['authorName'] ?? '');
        $uid = !empty($node['author_id']) ? $node['author_id'] : ($node['user_id'] ?? '');
        return [
            'uid' => (string)$uid,
            'nickname' => self::visibleName($name, '快手用户'),
            'avatar' => self::toHttps($avatar),
        ];
    }

    /** 评论归一化；二级回复扁平化，不再递归。 */
    public static function normalizeComment(array $node, array $subComments = []): array
    {
        $base = [
            'id' => (string)($node['comment_id'] ?? ''),
            'text' => (string)($node['content'] ?? ''),
            'create_time' => self::num($node['timestamp'] ?? 0),
            'likes' => self::num($node['likedCount'] ?? 0),
            'reply_total' => self::num($node['subCommentCount'] ?? 0),
            'ip_label' => (string)($node['authorArea'] ?? ''),
            'is_author' => false,
            'reply_to' => (string)($node['replyToUserName'] ?? ''),
            'user' => self::commentUser($node),
            'sub_comments' => [],
        ];
        $subs = [];
        foreach ($subComments as $reply) {
            if (!is_array($reply)) {
                continue;
            }
            $one = self::normalizeComment($reply);
            $one['reply_total'] = 0;
            $subs[] = $one;
        }
        $base['sub_comments'] = $subs;
        return $base;
    }

    /* ================================================================== */
    /* Public endpoints                                                   */
    /* ================================================================== */

    /** 取作品（视频 / 图集）。 */
    public static function getKuaishouPhoto($id): array
    {
        $key = self::safeId($id);
        if (!$key) {
            self::err('作品 ID 不正确', 'BAD_INPUT', 400);
        }
        $state = self::readInitState(self::fetchTarget(self::PAGE_HOST . '/fw/photo/' . $key));
        $photo = self::findDeep($state, function ($node) {
            return array_key_exists('photoId', $node)
                && array_key_exists('mainMvUrls', $node)
                && is_array($node['mainMvUrls']);
        });
        if (!$photo) {
            self::err('作品不存在、已删除或暂不公开', 'NOT_FOUND', 404);
        }
        return self::normalizePhoto($photo);
    }

    /** 取用户主页 + 首屏作品。需要 App 分享链接（带 shareToken/shareId）。 */
    public static function getKuaishouUser($query): array
    {
        $target = self::pageTarget($query, 'user');
        $state = self::readInitState(self::fetchTarget($target));

        $profileWrap = self::findDeep($state, function ($node) {
            return !empty($node['profile']) && is_array($node['profile']) && !empty($node['profile']['eid']);
        });
        $profile = $profileWrap ? $profileWrap['profile'] : self::findDeep($state, function ($node) {
            return !empty($node['eid']) && !empty($node['user_name']);
        });
        if (!$profile) {
            self::err('快手主页要粘贴 App 分享链接（分享 → 复制链接）；只输入快手号拿不到主页数据', 'NEED_SHARE_LINK', 400);
        }

        $feedWrap = self::findDeep($state, function ($node) {
            return isset($node['feeds']) && is_array($node['feeds']);
        });
        $feeds = $feedWrap ? $feedWrap['feeds'] : [];
        $posts = [];
        foreach ($feeds as $item) {
            if (is_array($item) && !empty($item['photoId'])) {
                $posts[] = self::normalizeFeedItem($item);
            }
        }
        $living = false;
        foreach ($posts as $post) {
            if ($post['type'] === 'live') {
                $living = true;
                break;
            }
        }
        $counts = self::findDeep($state, function ($node) {
            return array_key_exists('fan', $node) && array_key_exists('photo', $node);
        });
        if (!is_array($counts)) {
            $counts = [];
        }

        return [
            'platform' => 'kuaishou',
            'user' => self::normalizeUser($profile, $counts, ['living' => $living]),
            'posts' => $posts,
            'cursor' => 0,
            'has_more' => false,
            'note' => '快手游客页只给出首屏作品；更多作品请在快手 App 内查看。',
        ];
    }

    /** 直播间：输入需为 App 分享完整链接。 */
    private static function loadLiveRoom($id): array
    {
        $target = self::pageTarget($id, 'live');
        $state = self::readInitState(self::fetchTarget($target));
        $room = self::findDeep($state, function ($node) {
            return isset($node['liveStream']) && is_array($node['liveStream']);
        });
        if (!$room) {
            self::err('直播间信息要粘贴 App 分享的完整链接；只输入快手号或房间号拿不到直播数据', 'NEED_SHARE_LINK', 400);
        }
        return $room;
    }

    public static function getKuaishouLive($id): array
    {
        $room = self::loadLiveRoom($id);
        $parsed = self::parseKuaishouUrl((string)$id);
        $requestedId = $parsed ? $parsed['id'] : self::safeId($id);
        return self::normalizeRoom($room, $requestedId);
    }

    /** 由输入（id 或链接）算出要抓取的页面地址。 */
    private static function pageTarget($input, string $kind): string
    {
        $text = trim((string)($input ?? ''));
        if (!preg_match('#^https?://#i', $text)) {
            $id = self::safeId($text);
            if (!$id) {
                self::err('请输入快手号、用户 ID 或主页链接', 'BAD_INPUT', 400);
            }
            return self::PAGE_HOST . '/fw/' . $kind . '/' . $id;
        }
        $raw = self::extractKuaishouUrl($text);
        if (!$raw) {
            self::err('没有找到快手链接，请检查是否复制完整', 'BAD_INPUT', 400);
        }
        $target = self::isShortShare($raw) ? self::followKuaishou($raw) : $raw;
        $parts = parse_url($target);
        if (!$parts || !isset($parts['host'])) {
            self::err('链接格式不正确', 'BAD_INPUT', 400);
        }
        $host = strtolower($parts['host']);
        if (!self::isKuaishouHost($host)) {
            self::err('只支持快手链接', 'BAD_INPUT', 400);
        }
        $shaped = self::parseKuaishouUrl($target);
        if ($shaped && $shaped['type'] === 'video') {
            return self::PAGE_HOST . '/fw/photo/' . $shaped['id'];
        }
        if ($host === 'c.kuaishou.com' || $host === 'v.m.chenzhongtech.com') {
            return $target;
        }
        $parts['host'] = 'c.kuaishou.com';
        $parts['scheme'] = 'https';
        unset($parts['port']);
        return self::buildUrl($parts);
    }

    /* ================================================================== */
    /* Comments                                                           */
    /* ================================================================== */

    /** 评论列表原始响应（POST + JSON body）。 */
    private static function fetchCommentsRaw($photoId, string $pcursor = '', $rootCommentId = ''): array
    {
        $pid = self::safeId($photoId);
        if (!$pid) {
            self::err('作品 ID 不正确', 'BAD_INPUT', 400);
        }
        $body = [
            'photoId' => $pid,
            'pcursor' => substr((string)($pcursor ?? ''), 0, 64),
        ];
        if ($rootCommentId) {
            $body['rootCommentId'] = self::safeId($rootCommentId);
        }
        $headers = self::pageHeaders();
        $headers['content-type'] = 'application/json';
        $res = self::httpPost(
            self::PAGE_HOST . '/rest/wd/photo/comment/list?kpn=KUAISHOU&kpf=PC_WEB',
            $headers,
            json_encode($body, JSON_UNESCAPED_UNICODE),
            self::guestCookie(),
            10
        );
        if ($res['status'] < 200 || $res['status'] >= 300) {
            self::err('评论加载失败，请稍后重试', 'UPSTREAM', 502);
        }
        $data = json_decode($res['body'], true);
        if (!is_array($data) || (int)($data['result'] ?? 0) !== 1) {
            self::err('评论加载失败，请稍后重试', 'UPSTREAM', 502);
        }
        return $data;
    }

    /** 一级评论（含内联回复）。 */
    public static function getKuaishouComments($photoId, string $pcursor = ''): array
    {
        $data = self::fetchCommentsRaw($photoId, $pcursor);
        $subs = (isset($data['subCommentsMap']) && is_array($data['subCommentsMap'])) ? $data['subCommentsMap'] : [];
        $roots = (isset($data['rootComments']) && is_array($data['rootComments'])) ? $data['rootComments'] : [];

        $comments = [];
        foreach ($roots as $node) {
            if (!is_array($node)) {
                continue;
            }
            $cid = (string)($node['comment_id'] ?? '');
            $bucket = isset($subs[$cid]) && is_array($subs[$cid]) ? $subs[$cid] : [];
            $inline = isset($bucket['subComments']) && is_array($bucket['subComments']) ? $bucket['subComments'] : [];
            $comments[] = self::normalizeComment($node, $inline);
        }

        $cursor = (string)($data['pcursor'] ?? '');
        return [
            'platform' => 'kuaishou',
            'total' => self::num($data['commentCount'] ?? 0),
            'cursor' => $cursor,
            'has_more' => $cursor !== '' && $cursor !== 'no_more',
            'comments' => $comments,
        ];
    }

    /** 某条一级评论下的回复（"查看更多回复"）。 */
    public static function getKuaishouReplies($photoId, $rootCommentId, string $pcursor = ''): array
    {
        $data = self::fetchCommentsRaw($photoId, $pcursor, $rootCommentId);
        $map = (isset($data['subCommentsMap']) && is_array($data['subCommentsMap'])) ? $data['subCommentsMap'] : [];
        $rid = (string)$rootCommentId;
        $bucket = isset($map[$rid]) && is_array($map[$rid]) ? $map[$rid] : [];
        $cursor = (string)($bucket['pcursor'] ?? '');
        $roots = (isset($data['rootComments']) && is_array($data['rootComments'])) ? $data['rootComments'] : [];
        $root = null;
        foreach ($roots as $node) {
            if (is_array($node) && (string)($node['comment_id'] ?? '') === $rid) {
                $root = $node;
                break;
            }
        }
        $comments = [];
        foreach (($bucket['subComments'] ?? []) as $node) {
            if (is_array($node)) {
                $comments[] = self::normalizeComment($node);
            }
        }
        return [
            'platform' => 'kuaishou',
            'total' => self::num($root['subCommentCount'] ?? 0),
            'cursor' => $cursor,
            'has_more' => $cursor !== '' && $cursor !== 'no_more',
            'comments' => $comments,
        ];
    }
}
