<?php

namespace plugin\utility\douyintool\lib;

/**
 * 抖音数据层（游客态，本地签名）。
 *
 * 从 xhynice/douyin-tool-cloudflare 的 src/lib/douyin.js + hot.js 1:1 移植。
 * 输出全部为归一化关联数组，字段逐一对齐原版 normalize*：
 *   normalizeAweme / normalizeComment / normalizeUser / normalizeRoom /
 *   normalizeStreams / buildQualities / normalizeHotList。
 *
 * 公共库调用全部集中在私有 helper（signedGet / baseHeaders / cookieHeader），
 * 签名细节变化只需改这几处：
 *   Sign::aBogus(pairs, ua, host) / Sign::webSignature(pairs, uifid)
 *   Http::get(url, headers[], cookie, timeout) / Http::post(...)
 *   Seeds::all() / get() / device() / hotAc()
 *   LiveGuard::publicKey() / cookieString()
 *   Base::webParams() / buildQuery() / randomToken()
 *   Cache::remember()（含 stale-on-error LKG）
 *   Proto::decodeLiveResponse(bytes)
 *
 * 硬约束：
 *   - 作品详情必须走签名接口 /aweme/v1/web/aweme/detail/（分享页 SSR 对海外 IP 返回空）；
 *   - 图文作品只返回 images，视频字段留空，避免把配乐 mp3 当视频（videoparse 踩过的坑）。
 */
class Douyin
{
    const WWW = 'https://www.douyin.com';
    const LIVE = 'https://live.douyin.com';
    const MOBILE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    /** 抖音系域名白名单（防 SSRF / 开放代理）。 */
    const HOST_RE = '/(^|\.)(douyin\.com|iesdouyin\.com|amemv\.com)$/i';
    /** CDN 域名白名单（比分享页更宽）。 */
    const CDN_HOST_RE = '/(^|\.)(douyinvod\.com|douyinpic\.com|douyinstatic\.com|douyincdn\.com|zjcdn\.com|douyin\.com|iesdouyin\.com|amemv\.com)$/i';

    const PLAY_RATIOS = ['1080p', '720p', '540p', '480p', '360p'];

    /** HOT_FIELDS: 热榜主源查询参数。 */
    const HOT_FIELDS = [
        ['device_platform', 'webapp'],
        ['aid', '6383'],
        ['channel', 'channel_pc_web'],
        ['detail_list', '1'],
    ];

    /** 热点页空壳阈值：小于它视为 __ac 凭证过期。 */
    const HOT_PAGE_SHELL_BYTES = 100000;

    /** @var array|null 每个游客凭证的失败次数 / 最近成功时间（ Least-failed 优先） */
    private static $seedState = null;

    /* ================================================================== */
    /* 基础工具                                                            */
    /* ================================================================== */

    /** 业务异常：message=getMessage()，getCode()=HTTP status，业务码在 bizCode。 */
    private static function err(string $message, string $bizCode = 'DOUYIN_ERROR', int $status = 502): void
    {
        throw new DouyinException($message, $bizCode, $status);
    }

    private static function num($v)
    {
        if (is_int($v) || is_float($v)) return $v;
        if (is_string($v) && is_numeric($v)) return $v + 0;
        return 0;
    }

    private static function str($v): string
    {
        return is_string($v) ? $v : '';
    }

    /** pickUrl(obj) = obj?.url_list?.[0] || '' */
    private static function pickUrl($obj): string
    {
        if (!is_array($obj)) return '';
        $list = $obj['url_list'] ?? null;
        if (is_array($list) && isset($list[0]) && is_string($list[0])) return $list[0];
        return '';
    }

    private static function cleanUrl(string $s): string
    {
        return preg_replace('/[，。,.!?！？)）\]】]+$/u', '', $s) ?? $s;
    }

    private static function resolveUrl($location, $base): string
    {
        $loc = (string)$location;
        if (preg_match('~^https?://~i', $loc)) return $loc;
        $bp = parse_url((string)$base);
        $scheme = $bp['scheme'] ?? 'https';
        $host = $bp['host'] ?? '';
        if ($loc !== '' && $loc[0] === '/') return $scheme . '://' . $host . $loc;
        $path = $bp['path'] ?? '/';
        $dir = substr($path, 0, (int)strrpos($path, '/') + 1);
        return $scheme . '://' . $host . $dir . $loc;
    }

    /* ------------------------------------------------------------------ */
    /* 游客凭证健康管理                                                     */
    /* ------------------------------------------------------------------ */

    private static function seedState(): array
    {
        if (self::$seedState === null) {
            $state = [];
            foreach (Seeds::all() as $i => $s) {
                $state[$i] = ['id' => $s['id'] ?? ('seed' . $i), 'fails' => 0, 'lastOk' => 0];
            }
            self::$seedState = $state;
        }
        return self::$seedState;
    }

    /** 失败次数最少、最近最久没成功的凭证排最前。 */
    private static function orderedSeedIndices(): array
    {
        $state = self::seedState();
        $idx = array_keys($state);
        usort($idx, static function ($a, $b) use ($state) {
            return ($state[$a]['fails'] <=> $state[$b]['fails'])
                ?: ($state[$a]['lastOk'] <=> $state[$b]['lastOk']);
        });
        return $idx;
    }

    private static function nextSeedIndex(): int
    {
        return (int)self::orderedSeedIndices()[0];
    }

    private static function markSeed(int $idx, bool $ok): void
    {
        if (!isset(self::$seedState[$idx])) return;
        if ($ok) {
            self::$seedState[$idx]['fails'] = 0;
            self::$seedState[$idx]['lastOk'] = microtime(true);
        } else {
            self::$seedState[$idx]['fails'] = min(self::$seedState[$idx]['fails'] + 1, 20);
        }
    }

    /** 凭证健康快照（路由可选暴露）。 */
    public static function seedHealth(): array
    {
        $out = [];
        foreach (self::seedState() as $s) {
            $out[] = ['id' => $s['id'], 'fails' => $s['fails'], 'last_ok' => $s['lastOk']];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* 签名请求核心                                                        */
    /* ------------------------------------------------------------------ */

    private static function cookieHeader(array $seed, bool $live = false): string
    {
        $value = 'ttwid=' . ($seed['ttwid'] ?? '') . '; UIFID_TEMP=' . ($seed['uifid'] ?? '');
        if ($live) $value .= '; ' . LiveGuard::cookieString();
        return $value;
    }

    /** 返回 Http::get 所需的 headers（每行一个字符串，referer 也在其中）。 */
    private static function baseHeaders(array $seed, string $referer, bool $live = false): array
    {
        $ua = Seeds::device()['ua'];
        $h = [
            'accept: application/json, text/plain, */*',
            'accept-language: zh-CN,zh;q=0.9',
            'user-agent: ' . $ua,
            'referer: ' . $referer,
            'uifid: ' . ($seed['uifid'] ?? ''),
            'sec-ch-ua: "Chromium";v="150", "Google Chrome";v="150", "Not_A Brand";v="99"',
            'sec-ch-ua-mobile: ?0',
            'sec-ch-ua-platform: "Windows"',
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: same-site',
        ];
        if ($live) {
            $h[] = 'origin: ' . self::LIVE;
            $h[] = 'x-secsdk-csrf-token: DOWNGRADE';
            $h[] = 'bd-ticket-guard-ree-public-key: ' . LiveGuard::publicKey();
            $h[] = 'bd-ticket-guard-version: 2';
            $h[] = 'bd-ticket-guard-web-version: 2';
            $h[] = 'bd-ticket-guard-web-sign-type: 0';
        }
        return $h;
    }

    /**
     * 签名并请求抖音 JSON 接口。
     *
     * www 端点：浏览器公共参数 + a_bogus + secsdk web signature；
     * live 端点：live 参数 + a_bogus + ticket-guard headers（无 web signature）。
     * 失败自动轮换游客凭证重试，上游非 0 status_code 视为失败并记录。
     */
    private static function signedGet(string $path, array $opts = []): array
    {
        $base = $opts['base'] ?? self::WWW;
        $fields = $opts['fields'] ?? [];
        $referer = $opts['referer'] ?? (self::WWW . '/');
        $live = (bool)($opts['live'] ?? false);
        $sign = (bool)($opts['sign'] ?? true);
        $timeout = (int)($opts['timeout'] ?? 20);
        $retries = (int)($opts['retries'] ?? 2);

        $device = Seeds::device();
        $ua = $device['ua'];
        $attempts = max(1, min($retries + 1, count(Seeds::all()) + 1));
        $lastError = null;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $idx = self::nextSeedIndex();
            $seed = Seeds::get($idx);
            try {
                if ($live) {
                    $pairs = $fields;
                } else {
                    $web = Base::webParams($device);
                    $pairs = array_merge(array_slice($web, 0, 3), $fields, array_slice($web, 3));
                    $pairs[] = ['webid', (string)($seed['webid'] ?? '')];
                    $pairs[] = ['uifid', (string)($seed['uifid'] ?? '')];
                    $verify = (string)($seed['svwebid'] ?? '') !== '' ? (string)$seed['svwebid'] : 'verify_';
                    $pairs[] = ['verifyFp', $verify];
                    $pairs[] = ['fp', $verify];
                    $pairs[] = ['msToken', Base::randomToken(128)];
                }

                $host = $live ? 'live.douyin.com' : 'www.douyin.com';
                $abogus = Sign::aBogus($pairs, $ua, $host);
                $pairs[] = ['a_bogus', $abogus];

                if ($sign && !$live) {
                    $query = Sign::webSignature($pairs, (string)($seed['uifid'] ?? ''));
                } else {
                    $query = Base::buildQuery($pairs, true); // live / 不签名时用严格编码
                }
                $url = $base . $path . '?' . $query;

                $res = Http::get($url, self::baseHeaders($seed, $referer, $live), self::cookieHeader($seed, $live), $timeout);
                $text = $res['body'];
                if ($res['status'] < 200 || $res['status'] >= 300) {
                    throw new DouyinException('抖音接口 HTTP ' . $res['status'], 'UPSTREAM_HTTP', 502, $res['status']);
                }
                if ($text === '' || $text === false) {
                    throw new DouyinException('抖音返回空响应（访客凭证可能已失效）', 'EMPTY_RESPONSE', 502);
                }
                $json = json_decode((string)$text, true);
                if (!is_array($json)) {
                    throw new DouyinException('抖音返回非 JSON 数据', 'BAD_JSON', 502);
                }
                if (isset($json['status_code']) && $json['status_code'] !== 0 && $json['status_code'] !== '0') {
                    $sc = (int)$json['status_code'];
                    $msg = $json['status_msg'] ?? ('status_code ' . $json['status_code']);
                    if ($sc === 2483) {
                        throw new DouyinException('该接口需要登录，暂不可用', 'LOGIN_REQUIRED', 502, $sc);
                    }
                    throw new DouyinException('抖音接口错误：' . $msg, 'UPSTREAM_STATUS', 502, $sc);
                }
                self::markSeed($idx, true);
                return $json;
            } catch (\Throwable $e) {
                self::markSeed($idx, false);
                $lastError = $e;
            }
        }
        if ($lastError instanceof DouyinException) throw $lastError;
        $msg = $lastError instanceof \Throwable ? $lastError->getMessage() : '未知错误';
        self::err('抖音接口请求失败：' . $msg, 'UPSTREAM_FAIL', 502);
    }

    /* ================================================================== */
    /* URL 解析                                                            */
    /* ================================================================== */

    public static function isDouyinHost($host): bool
    {
        return (bool)preg_match(self::HOST_RE, strtolower((string)$host));
    }

    public static function isDouyinCdnHost($host): bool
    {
        return (bool)preg_match(self::CDN_HOST_RE, strtolower((string)$host));
    }

    public static function extractUrl($text): string
    {
        preg_match_all('~https?://[^\s<>"\']+~i', (string)$text, $m);
        $cleaned = [];
        foreach ($m[0] ?? [] as $u) $cleaned[] = self::cleanUrl($u);
        foreach ($cleaned as $u) {
            $host = parse_url($u, PHP_URL_HOST);
            if ($host && self::isDouyinHost($host)) return $u;
        }
        return $cleaned[0] ?? '';
    }

    /** 解析抖音链接 → ['type'=>video|user|live, ...]；非抖音/未知结构返回 null。 */
    public static function parseDouyinUrl($raw): ?array
    {
        $parts = parse_url((string)$raw);
        if (!$parts || empty($parts['host'])) return null;
        $host = strtolower($parts['host']);
        if (!self::isDouyinHost($host)) return null;
        $path = rawurldecode($parts['path'] ?? '');

        if ($host === 'live.douyin.com' || $host === 'webcast.douyin.com') {
            $segs = array_values(array_filter(explode('/', $path), static fn($x) => $x !== ''));
            $rid = $segs[0] ?? '';
            if (preg_match('/^\d{5,}$/', $rid)) {
                return ['type' => 'live', 'web_rid' => $rid, 'url' => $raw];
            }
        }
        if (preg_match('~/(?:share/)?(?:video|note)/(\d{8,})~', $path, $m)) {
            return ['type' => 'video', 'id' => $m[1], 'url' => $raw];
        }
        $qs = [];
        parse_str($parts['query'] ?? '', $qs);
        $modal = (string)($qs['modal_id'] ?? '');
        if ($modal !== '' && preg_match('/^\d{8,}$/', $modal)) {
            return ['type' => 'video', 'id' => $modal, 'url' => $raw];
        }
        if (preg_match('~/(?:share/)?user/([A-Za-z0-9_-]{20,})~', $path, $m)) {
            return ['type' => 'user', 'sec_uid' => $m[1], 'url' => $raw];
        }
        return null;
    }

    /** 手动跟随短链 302（每跳都在抖音域名内），最多 4 跳 / 15 秒。 */
    public static function followShare($rawUrl): string
    {
        $current = (string)$rawUrl;
        $deadline = microtime(true) + 15;
        $ua = Seeds::device()['ua'];
        $headers = [
            'user-agent: ' . $ua,
            'accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'accept-language: zh-CN,zh;q=0.9',
        ];
        for ($i = 0; $i < 4; $i++) {
            $parts = parse_url($current);
            if (!$parts || empty($parts['host']) || !self::isDouyinHost(strtolower($parts['host']))) return $current;
            $left = $deadline - microtime(true);
            if ($left < 0.5) break;
            try {
                $res = Http::get($current, $headers, '', max(1, (int)min(8, $left)));
            } catch (\Throwable $e) {
                return $current;
            }
            $loc = (string)($res['headers']['location'] ?? '');
            if ($res['status'] >= 300 && $res['status'] < 400 && $loc !== '') {
                $next = self::resolveUrl($loc, $current);
                if ($next === '') return $current;
                $current = $next;
                continue;
            }
            $body = (string)$res['body'];
            if (preg_match('~https?://(?:www\.)?(?:douyin|iesdouyin)\.com/[^\s"\'<>]+~i', $body, $m)) {
                if ($m[0] !== $current) {
                    $current = $m[0];
                    continue;
                }
            }
            break;
        }
        return $current;
    }

    /** 直播间 reflow 页 → web_rid（优先页面内嵌 webRid，否则查主播主页）。 */
    private static function resolveLiveReflow($rawUrl): ?array
    {
        $parts = parse_url((string)$rawUrl);
        if (!$parts || empty($parts['host'])) return null;
        $host = strtolower($parts['host']);
        $path = rawurldecode($parts['path'] ?? '');
        if (!preg_match('~/webcast/reflow/(\d{8,})~', $path, $m)) return null;
        $reflow = $m[1];
        if (!preg_match('/(^|\.)(amemv\.com|douyin\.com)$/i', $host)) return null;

        try {
            $res = Http::get((string)$rawUrl, [
                'user-agent: ' . self::MOBILE_UA,
                'accept: text/html,application/xhtml+xml',
            ], '', 10);
            if ($res['status'] >= 200 && $res['status'] < 300) {
                $html = (string)$res['body'];
                if ((preg_match('/"webRid"\s*:\s*"(\d{5,})"/', $html, $h) || preg_match('/webRid[^0-9]{0,16}(\d{5,})/', $html, $h))) {
                    return ['type' => 'live', 'web_rid' => $h[1], 'room_id' => $reflow, 'url' => $rawUrl];
                }
            }
        } catch (\Throwable $e) { /* 回退到主播主页 */ }

        $qs = [];
        parse_str($parts['query'] ?? '', $qs);
        $sec = (string)($qs['sec_user_id'] ?? $qs['sec_uid'] ?? '');
        if (!preg_match('/^MS4wLjABAAAA[A-Za-z0-9_-]+$/', $sec)) return null;
        try {
            $resolved = self::resolveUser($sec);
            $profile = self::getProfile($resolved['sec_uid'], ['timeout' => 12, 'retries' => 0]);
            if (!empty($profile['web_rid']) && preg_match('/^\d{5,}$/', (string)$profile['web_rid'])) {
                return ['type' => 'live', 'web_rid' => (string)$profile['web_rid'], 'room_id' => $reflow, 'url' => $rawUrl];
            }
        } catch (\Throwable $e) { /* 不支持的链接 */ }
        return null;
    }

    /** 分享口令 / 链接 / 纯 ID → 归一化引用（video|user|live）。 */
    public static function resolveShare($text): array
    {
        $input = trim((string)$text);
        if ($input === '') self::err('请粘贴抖音分享口令或作品链接', 'BAD_INPUT', 400);
        if (mb_strlen($input) > 2000) self::err('内容过长，请只粘贴分享口令或链接', 'BAD_INPUT', 400);
        // 接受从地址栏复制的裸 host/path。
        if (preg_match('~^((?:www\.|v\.|live\.)?(?:douyin|iesdouyin)\.com/\S+)$~i', $input, $m)) {
            $input = 'https://' . $m[1];
        }

        $direct = self::parseDouyinUrl($input);
        if ($direct) return $direct;

        $url = self::extractUrl($input);
        if ($url === '') {
            if (preg_match('/^\d{8,}$/', $input)) {
                return ['type' => 'video', 'id' => $input, 'url' => self::WWW . '/video/' . $input];
            }
            self::err('没有找到抖音链接，请检查是否复制完整', 'BAD_INPUT', 400);
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!$host || !self::isDouyinHost(strtolower((string)$host))) {
            self::err('只支持抖音链接（douyin.com / v.douyin.com），其他站点不会访问', 'BAD_INPUT', 400);
        }

        $initial = self::parseDouyinUrl($url);
        if ($initial && !preg_match('/v\.douyin\.com/i', $url)) return $initial;

        try {
            $final = self::followShare($url);
        } catch (\Throwable $e) {
            self::err('短链打开超时或网络异常，请稍后重试', 'UPSTREAM_TIMEOUT', 504);
        }
        $live = self::resolveLiveReflow($final);
        if ($live) return $live;
        $parsed = self::parseDouyinUrl($final);
        if ($parsed) return $parsed;
        self::err('链接已失效或不是抖音作品/用户/直播间', 'UNSUPPORTED_URL', 400);
    }

    /* ================================================================== */
    /* Normalizers                                                         */
    /* ================================================================== */

    private static function resolutionFromGear($gear = '', $addr = []): int
    {
        if (preg_match('/(?:normal_|low_)?(\d{3,4})(?:_|$)/', (string)$gear, $m)) return (int)$m[1];
        $w = self::num(is_array($addr) ? ($addr['width'] ?? 0) : 0);
        $h = self::num(is_array($addr) ? ($addr['height'] ?? 0) : 0);
        return ($w && $h) ? (int)min($w, $h) : 0;
    }

    /** 画质列表： play_addr + bit_rate[] + h264/h265 + download_addr，按分辨率/码率降序。 */
    public static function buildQualities($video = []): array
    {
        if (!is_array($video)) $video = [];
        $out = [];
        $seen = [];
        $add = function ($item) use (&$out, &$seen) {
            if (empty($item['url'])) return;
            $key = $item['url'] . '|' . $item['label'];
            if (isset($seen[$key])) return;
            $seen[$key] = true;
            $out[] = $item;
        };

        $baseAddr = is_array($video['play_addr'] ?? null) ? $video['play_addr'] : [];
        $baseRes = self::resolutionFromGear('', $baseAddr)
            ?: (int)min(self::num($baseAddr['width'] ?? 0), self::num($baseAddr['height'] ?? 0))
            ?: (int)min(self::num($video['width'] ?? 0), self::num($video['height'] ?? 0));
        $add([
            'url' => self::pickUrl($baseAddr),
            'label' => ($baseRes ? $baseRes . 'P' : '') . ' 默认',
            'bitrate' => 0,
            'codec' => 'H.264',
            'resolution' => $baseRes,
            'watermark' => false,
            'video_id' => (string)($baseAddr['uri'] ?? ''),
        ]);

        foreach ((is_array($video['bit_rate'] ?? null) ? $video['bit_rate'] : []) as $item) {
            if (!is_array($item)) continue;
            $addr = is_array($item['play_addr'] ?? null) ? $item['play_addr'] : [];
            $resolution = self::resolutionFromGear($item['gear_name'] ?? '', $addr);
            $codec = !empty($item['is_h265']) ? 'H.265' : 'H.264';
            $bitrate = (int)round(self::num($item['bit_rate'] ?? 0) / 1000);
            $add([
                'url' => self::pickUrl($addr),
                'label' => ($resolution ? $resolution . 'P ' : '') . $codec . ($bitrate ? ' · ' . $bitrate . 'kbps' : ''),
                'bitrate' => $bitrate,
                'codec' => $codec,
                'resolution' => $resolution,
                'watermark' => false,
                'video_id' => (string)($addr['uri'] ?? ''),
            ]);
        }

        $h264 = is_array($video['play_addr_h264'] ?? null) ? $video['play_addr_h264'] : [];
        $h265 = is_array($video['play_addr_265'] ?? null) ? $video['play_addr_265'] : [];
        $add(['url' => self::pickUrl($h264), 'label' => 'H.264 兼容', 'bitrate' => 0, 'codec' => 'H.264',
            'resolution' => self::resolutionFromGear('', $h264), 'watermark' => false, 'video_id' => (string)($h264['uri'] ?? '')]);
        $add(['url' => self::pickUrl($h265), 'label' => 'H.265 高清', 'bitrate' => 0, 'codec' => 'H.265',
            'resolution' => self::resolutionFromGear('', $h265), 'watermark' => false, 'video_id' => (string)($h265['uri'] ?? '')]);
        $dl = is_array($video['download_addr'] ?? null) ? $video['download_addr'] : [];
        $add(['url' => self::pickUrl($dl), 'label' => '带水印原片', 'bitrate' => 0, 'codec' => 'H.264',
            'resolution' => self::resolutionFromGear('', $dl), 'watermark' => true, 'video_id' => (string)($dl['uri'] ?? '')]);

        usort($out, static function ($a, $b) {
            return ($b['resolution'] <=> $a['resolution']) ?: ($b['bitrate'] <=> $a['bitrate']);
        });
        return $out;
    }

    /** 作品归一化。图文作品只给 images，不给视频地址。 */
    public static function normalizeAweme($a): ?array
    {
        if (!is_array($a) || !$a) return null;
        $video = is_array($a['video'] ?? null) ? $a['video'] : [];
        $music = is_array($a['music'] ?? null) ? $a['music'] : [];
        $isImages = ((is_array($a['images'] ?? null) && count($a['images']) > 0) || (int)($a['aweme_type'] ?? 0) === 68);
        $author = is_array($a['author'] ?? null) ? $a['author'] : [];
        $stats = is_array($a['statistics'] ?? null) ? $a['statistics'] : [];
        $cover = is_array($a['cover'] ?? null) ? $a['cover'] : (is_array($a['origin_cover'] ?? null) ? $a['origin_cover'] : []);
        $qualities = $isImages ? [] : self::buildQualities($video);
        $playAddr = is_array($video['play_addr'] ?? null) ? $video['play_addr'] : [];

        $images = [];
        foreach ((is_array($a['images'] ?? null) ? $a['images'] : []) as $img) {
            if (!is_array($img)) continue;
            $images[] = [
                'url' => self::pickUrl($img),
                'download_url' => self::pickUrl($img['download_url_list'] ?? null),
                'width' => self::num($img['width'] ?? 0),
                'height' => self::num($img['height'] ?? 0),
            ];
        }

        return [
            'id' => (string)($a['aweme_id'] ?? ''),
            'type' => $isImages ? 'images' : 'video',
            'desc' => $a['desc'] ?? '',
            'create_time' => self::num($a['create_time'] ?? 0),
            'share_url' => $a['share_url'] ?? (self::WWW . '/video/' . ($a['aweme_id'] ?? '')),
            'author' => [
                'sec_uid' => $author['sec_uid'] ?? '',
                'uid' => (string)($author['uid'] ?? ''),
                'nickname' => $author['nickname'] ?? '',
                'unique_id' => $author['unique_id'] ?? '',
                'avatar' => self::pickUrl($author['avatar_larger'] ?? null) ?: self::pickUrl($author['avatar_thumb'] ?? null),
                'signature' => $author['signature'] ?? '',
            ],
            'stats' => [
                'digg' => self::num($stats['digg_count'] ?? 0),
                'comment' => self::num($stats['comment_count'] ?? 0),
                'collect' => self::num($stats['collect_count'] ?? 0),
                'share' => self::num($stats['share_count'] ?? 0),
                'play' => self::num($stats['play_count'] ?? 0),
            ],
            'cover' => [
                'url' => self::pickUrl($cover),
                'width' => self::num($cover['width'] ?? 0),
                'height' => self::num($cover['height'] ?? 0),
            ],
            'dynamic_cover' => self::pickUrl($video['dynamic_cover'] ?? null),
            'duration' => self::num($video['duration'] ?? 0),
            'music' => [
                'title' => $music['title'] ?? $music['music_name'] ?? '',
                'author' => $music['author'] ?? $music['owner_nickname'] ?? '',
                'url' => self::pickUrl($music['play_url'] ?? null),
                'cover' => self::pickUrl($music['cover_large'] ?? null) ?: self::pickUrl($music['cover_medium'] ?? null),
            ],
            'video' => [
                // 图文作品不暴露视频地址：抖音会把配乐 mp3 塞进 play_addr，
                // 原版 videoparse 踩过把 mp3 当视频的坑。字段名保留（前端靠它判 isImages），
                // 只把值清空；music.url 仍保留原始配乐地址供 UI 单独展示。
                'video_id' => $isImages ? '' : (string)($playAddr['uri'] ?? ''),
                'width' => self::num($video['width'] ?? 0),
                'height' => self::num($video['height'] ?? 0),
                'ratio' => $video['ratio'] ?? '',
                'qualities' => $qualities,
                'default_url' => $isImages ? '' : self::pickUrl($playAddr),
            ],
            'images' => $images,
        ];
    }

    public static function normalizeComment($c): array
    {
        if (!is_array($c)) $c = [];
        $user = is_array($c['user'] ?? null) ? $c['user'] : [];
        $sticker = is_array($c['sticker'] ?? null) ? $c['sticker'] : [];
        $stickerUrl = self::pickUrl($sticker['static_url'] ?? null) ?: self::pickUrl($sticker['animate_url'] ?? null);

        $images = [];
        foreach ((is_array($c['image_list'] ?? null) ? $c['image_list'] : []) as $img) {
            if (!is_array($img)) continue;
            $origin = is_array($img['origin_url'] ?? null) ? $img['origin_url']
                : (is_array($img['crop_url'] ?? null) ? $img['crop_url'] : []);
            $item = [
                'url' => self::pickUrl($origin),
                'thumb' => self::pickUrl($img['crop_url'] ?? null) ?: self::pickUrl($origin),
                'width' => self::num($origin['width'] ?? 0),
                'height' => self::num($origin['height'] ?? 0),
            ];
            if ($item['url'] !== '') $images[] = $item;
        }

        return [
            'id' => (string)($c['cid'] ?? ''),
            'text' => $c['text'] ?? '',
            'create_time' => self::num($c['create_time'] ?? 0),
            'likes' => self::num($c['digg_count'] ?? 0),
            'reply_total' => self::num($c['reply_comment_total'] ?? 0),
            'reply_to' => (string)($c['reply_id'] ?? ''),
            'reply_to_reply' => (string)($c['reply_to_reply_id'] ?? ''),
            'is_author' => !empty($c['is_author']),
            'ip_label' => $c['ip_label'] ?? '',
            'sticker' => $stickerUrl !== '' ? [
                'url' => $stickerUrl,
                'width' => self::num($sticker['width'] ?? 0),
                'height' => self::num($sticker['height'] ?? 0),
            ] : null,
            'images' => $images,
            'user' => [
                'uid' => (string)($user['uid'] ?? ''),
                'sec_uid' => $user['sec_uid'] ?? '',
                'nickname' => $user['nickname'] ?? '',
                'avatar' => self::pickUrl($user['avatar_thumb'] ?? null),
            ],
        ];
    }

    public static function normalizeUser($u): ?array
    {
        if (!is_array($u) || !$u) return null;
        $room = $u['room_data'] ?? null;
        if (is_string($room)) {
            $decoded = json_decode($room, true);
            $room = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($room)) $room = null;
        $owner = is_array($room['owner'] ?? null) ? $room['owner'] : [];
        return [
            'sec_uid' => $u['sec_uid'] ?? '',
            'uid' => (string)($u['uid'] ?? ''),
            'nickname' => $u['nickname'] ?? '',
            'unique_id' => $u['unique_id'] ?? '',
            'short_id' => $u['short_id'] ?? '',
            'avatar' => self::pickUrl($u['avatar_larger'] ?? null) ?: self::pickUrl($u['avatar_thumb'] ?? null),
            'signature' => $u['signature'] ?? '',
            'follower_count' => self::num($u['follower_count'] ?? 0),
            'following_count' => self::num($u['following_count'] ?? 0),
            'aweme_count' => self::num($u['aweme_count'] ?? 0),
            'total_favorited' => self::num($u['total_favorited'] ?? 0),
            'live_status' => self::num($u['live_status'] ?? 0),
            'room_id' => (string)($owner['id_str'] ?? $u['room_id'] ?? ''),
            'web_rid' => (string)($owner['web_rid'] ?? ''),
            'room' => $room,
        ];
    }

    private static function normalizeStreams($streamUrl = [], $webStreamUrl = []): array
    {
        if (!is_array($streamUrl)) $streamUrl = [];
        if (!is_array($webStreamUrl)) $webStreamUrl = [];
        $hls = array_merge(
            is_array($streamUrl['hls_pull_url_map'] ?? null) ? $streamUrl['hls_pull_url_map'] : [],
            is_array($webStreamUrl['hls_pull_url_map'] ?? null) ? $webStreamUrl['hls_pull_url_map'] : []
        );
        $flv = array_merge(
            is_array($streamUrl['flv_pull_url'] ?? null) ? $streamUrl['flv_pull_url'] : [],
            is_array($webStreamUrl['flv_pull_url'] ?? null) ? $webStreamUrl['flv_pull_url'] : []
        );
        if (!empty($webStreamUrl['hls_pull_url'])) $hls['default'] = $webStreamUrl['hls_pull_url'];

        $labels = ['FULL_HD1' => '超清', 'HD1' => '高清', 'SD1' => '标清', 'SD2' => '流畅'];
        $https = static fn($u) => preg_replace('/^http:\/\//i', 'https://', (string)$u);
        $list = [];
        $seen = [];
        foreach ($hls as $quality => $url) {
            if ($url === '' || isset($seen[$quality])) continue;
            $seen[$quality] = true;
            $list[] = [
                'quality' => (string)$quality,
                'label' => $labels[$quality] ?? (string)$quality,
                'hls' => $https($url),
                'flv' => $https($flv[$quality] ?? ''),
            ];
        }
        foreach ($flv as $quality => $url) {
            if (isset($seen[$quality])) continue;
            $seen[$quality] = true;
            $list[] = [
                'quality' => (string)$quality,
                'label' => (string)$quality,
                'hls' => '',
                'flv' => $https($url),
            ];
        }
        $order = ['FULL_HD1' => 1, 'HD1' => 2, 'SD1' => 3, 'SD2' => 4];
        usort($list, static function ($a, $b) use ($order) {
            return ($order[$a['quality']] ?? 99) <=> ($order[$b['quality']] ?? 99);
        });
        return $list;
    }

    public static function normalizeRoom($room, $webRid = ''): ?array
    {
        if (!is_array($room) || !$room) return null;
        $owner = is_array($room['owner'] ?? null) ? $room['owner'] : [];
        $cover = is_array($room['cover'] ?? null) ? $room['cover'] : [];
        $view = is_array($room['room_view_stats'] ?? null) ? $room['room_view_stats'] : [];
        $stats = is_array($room['stats'] ?? null) ? $room['stats'] : [];
        $streamUrl = is_array($room['stream_url'] ?? null) ? $room['stream_url'] : [];
        $streams = self::normalizeStreams($streamUrl, $room['web_stream_url'] ?? []);
        return [
            'room_id' => (string)($room['id_str'] ?? $room['id'] ?? ''),
            'web_rid' => (string)$webRid,
            'title' => $room['title'] ?? '',
            'status' => self::num($room['status'] ?? 0),
            'status_str' => $room['status_str'] ?? '',
            'is_live' => self::num($room['status'] ?? 0) === 2 && count($streams) > 0,
            'owner' => [
                'uid' => (string)($owner['id_str'] ?? $owner['id'] ?? ''),
                'sec_uid' => $owner['sec_uid'] ?? '',
                'nickname' => $owner['nickname'] ?? '',
                'avatar' => self::pickUrl($owner['avatar_thumb'] ?? null) ?: self::pickUrl($owner['avatar_larger'] ?? null),
            ],
            'cover' => self::pickUrl($cover),
            'online' => self::num($view['display_value'] ?? 0),
            'online_str' => $view['display_short'] ?? '',
            // Web 端点赞总数在 room.like_count；stats.like_count 常为 0。
            'like_count' => self::num($room['like_count'] ?? 0) ?: self::num($stats['like_count'] ?? 0),
            'total_user_str' => $stats['total_user_str'] ?? '',
            'default_resolution' => $streamUrl['default_resolution'] ?? '',
            'streams' => $streams,
        ];
    }

    /** 热榜归一化（hot.js normalizeHotList 的 douyin 分支）。 */
    public static function normalizeHotList($platform, $rawList, $opts = []): array
    {
        $activeTime = self::num($opts['activeTime'] ?? 0);
        $limit = (int)($opts['limit'] ?? 50);
        $labels = [1 => '新', 2 => '热', 3 => '爆', 5 => '沸'];
        $items = [];
        foreach ((is_array($rawList) ? $rawList : []) as $index => $raw) {
            if (!is_array($raw)) continue;
            $title = trim(self::str($raw['word'] ?? $raw['title'] ?? ''));
            if ($title === '') continue;
            // position 会重复或为 0（置顶）；先按 position 稳定排序，再按下标发名次。
            $hasPos = array_key_exists('position', $raw) && $raw['position'] !== null
                && $raw['position'] !== '' && $raw['position'] !== false;
            $pos = $hasPos ? self::num($raw['position']) : $index + 1 + 1000;
            $sid = self::str($raw['sentence_id'] ?? '');
            $cover = self::str((is_array($raw['word_cover'] ?? null) && is_array($raw['word_cover']['url_list'] ?? null))
                ? ($raw['word_cover']['url_list'][0] ?? '') : '');
            $items[] = [
                'pos' => $pos,
                'title' => $title,
                'hot_value' => self::num($raw['hot_value'] ?? 0),
                'hot_label' => $labels[(int)self::num($raw['label'] ?? 0)] ?? '',
                'cover' => $cover,
                'url' => $platform === 'douyin'
                    ? ($sid !== '' ? self::WWW . '/hot/' . rawurlencode($sid) : self::WWW . '/hot')
                    : '',
                'stats' => [
                    'videos' => self::num($raw['video_count'] ?? 0),
                    'discuss' => self::num($raw['discuss_video_count'] ?? 0),
                ],
                'meta' => [
                    'id' => $sid,
                    'group_id' => self::str($raw['group_id'] ?? ''),
                ],
            ];
        }
        usort($items, static fn($a, $b) => $a['pos'] <=> $b['pos']);

        $out = [];
        foreach (array_slice($items, 0, $limit) as $i => $item) {
            $pos = $item['pos'];
            unset($item['pos']);
            $item['rank'] = $i + 1;
            // meta: {...meta, position: pos} —— 原版字段顺序 rank 在最前、position 在 meta 最后。
            $out[] = [
                'rank' => $item['rank'],
                'title' => $item['title'],
                'hot_value' => $item['hot_value'],
                'hot_label' => $item['hot_label'],
                'cover' => $item['cover'],
                'url' => $item['url'],
                'stats' => $item['stats'],
                'meta' => array_merge($item['meta'], ['position' => $pos]),
            ];
        }
        return [
            'platform' => $platform,
            'board' => 'hot_search',
            'updated_at' => $activeTime,
            'items' => $out,
        ];
    }

    /* ================================================================== */
    /* Endpoints                                                           */
    /* ================================================================== */

    /** 作品详情：强制走签名接口（分享页 SSR 对海外 IP 返回空）。 */
    public static function getAweme($id): array
    {
        try {
            $json = self::signedGet('/aweme/v1/web/aweme/detail/', [
                'fields' => [
                    ['aweme_id', (string)$id],
                    ['request_source', '600'],
                    ['origin_type', 'video_page'],
                ],
                'referer' => self::WWW . '/video/' . $id,
            ]);
        } catch (\Throwable $e) {
            if ($e instanceof DouyinException && $e->upstreamStatus === 5) {
                self::err('作品不存在、已删除或暂不可见', 'NOT_FOUND', 404);
            }
            throw $e;
        }
        if (empty($json['aweme_detail']) || !is_array($json['aweme_detail'])) {
            self::err('作品不存在、已删除或暂不可见', 'NOT_FOUND', 404);
        }
        return self::normalizeAweme($json['aweme_detail']);
    }

    /** 评论列表（cursor 透传）。原版为 GET + a_bogus 签名，与快手 POST+JSON 不同。 */
    public static function getComments($id, $cursor = 0, $count = 20): array
    {
        $json = self::signedGet('/aweme/v1/web/comment/list/', [
            'fields' => [
                ['aweme_id', (string)$id],
                ['cursor', (string)$cursor],
                ['count', (string)$count],
                ['item_type', '0'],
                ['whale_cut_token', ''],
                ['cut_version', '1'],
                ['rcFT', ''],
            ],
            'referer' => self::WWW . '/video/' . $id,
        ]);
        return [
            'comments' => array_map([self::class, 'normalizeComment'], is_array($json['comments'] ?? null) ? $json['comments'] : []),
            'cursor' => self::num($json['cursor'] ?? 0),
            'has_more' => !empty($json['has_more']),
            'total' => self::num($json['total'] ?? 0),
        ];
    }

    /** 评论回复（cursor 透传）。 */
    public static function getReplies($id, $commentId, $cursor = 0, $count = 10): array
    {
        $json = self::signedGet('/aweme/v1/web/comment/list/reply/', [
            'fields' => [
                ['item_id', (string)$id],
                ['comment_id', (string)$commentId],
                ['whale_cut_token', ''],
                ['cut_version', '1'],
                ['cursor', (string)$cursor],
                ['count', (string)$count],
                ['item_type', '0'],
            ],
            'referer' => self::WWW . '/video/' . $id,
        ]);
        return [
            'comments' => array_map([self::class, 'normalizeComment'], is_array($json['comments'] ?? null) ? $json['comments'] : []),
            'cursor' => self::num($json['cursor'] ?? 0),
            'has_more' => !empty($json['has_more']),
            'total' => self::num($json['total'] ?? 0),
        ];
    }

    private static function tryLookup(string $param, string $value): ?array
    {
        $url = 'https://www.iesdouyin.com/web/api/v2/user/info/?' . $param . '=' . Sign::encodeStrict($value);
        try {
            $res = Http::get($url, ['user-agent: ' . self::MOBILE_UA, 'accept: application/json'], '', 15);
        } catch (\Throwable $e) {
            return null;
        }
        if ($res['status'] < 200 || $res['status'] >= 300) return null;
        $json = json_decode((string)$res['body'], true);
        if (!is_array($json)) return null;
        $u = $json['user_info'] ?? null;
        if (($json['status_code'] ?? null) === 0 && is_array($u) && !empty($u['sec_uid'])) {
            return ['sec_uid' => $u['sec_uid'], 'source' => 'lookup', 'user_info' => $u];
        }
        return null;
    }

    /** 抖音号 / 主页链接 / sec_uid → 可解析的 sec_uid。 */
    public static function resolveUser($q): array
    {
        $input = trim((string)$q);
        $input = preg_replace('/^@/', '', $input);
        if ($input === '') self::err('请输入抖音号或主页链接', 'BAD_INPUT', 400);
        if (preg_match('/^MS4wLjABAAAA[A-Za-z0-9_-]+$/', $input)) {
            return ['sec_uid' => $input, 'source' => 'sec_uid'];
        }
        if (preg_match('~^https?://~i', $input)) {
            $parsed = self::resolveShare($input);
            if (($parsed['type'] ?? '') === 'user') {
                return ['sec_uid' => $parsed['sec_uid'], 'source' => 'url'];
            }
        }
        $byUnique = self::tryLookup('unique_id', $input);
        if ($byUnique) return $byUnique;
        if (preg_match('/^\d+$/', $input)) {
            $byShort = self::tryLookup('short_id', $input);
            if ($byShort) return $byShort;
        }
        self::err('没有找到这个抖音号，请检查后重试，或直接粘贴主页链接', 'USER_NOT_FOUND', 404);
    }

    public static function getProfile($secUid, $opts = []): array
    {
        $timeout = (int)($opts['timeout'] ?? 20);
        $retries = (int)($opts['retries'] ?? 2);
        $json = self::signedGet('/aweme/v1/web/user/profile/other/', [
            'timeout' => $timeout,
            'retries' => $retries,
            'fields' => [
                ['source', 'channel_pc_web'],
                ['sec_user_id', (string)$secUid],
                ['personal_center_strategy', '1'],
                ['profile_other_record_enable', '1'],
                ['land_to', '1'],
                ['publish_video_strategy_type', '2'],
            ],
            'referer' => self::WWW . '/user/' . $secUid,
        ]);
        if (empty($json['user']) || !is_array($json['user'])) {
            self::err('用户不存在或暂不可见', 'USER_NOT_FOUND', 404);
        }
        return self::normalizeUser($json['user']);
    }

    /** 用户投稿（max_cursor 透传）。 */
    public static function getUserPosts($secUid, $cursor = 0, $count = 18): array
    {
        $json = self::signedGet('/aweme/v1/web/aweme/post/', [
            'fields' => [
                ['sec_user_id', (string)$secUid],
                ['max_cursor', (string)$cursor],
                ['locate_query', 'false'],
                ['show_live_replay_strategy', '1'],
                ['need_time_list', '1'],
                ['time_list_query', '0'],
                ['whale_cut_token', ''],
                ['cut_version', '1'],
                ['count', (string)$count],
                ['publish_video_strategy_type', '2'],
                ['from_user_page', '1'],
            ],
            'referer' => self::WWW . '/user/' . $secUid,
        ]);
        $posts = [];
        foreach ((is_array($json['aweme_list'] ?? null) ? $json['aweme_list'] : []) as $aweme) {
            $normalized = self::normalizeAweme($aweme);
            if ($normalized) $posts[] = $normalized;
        }
        return [
            'posts' => $posts,
            'cursor' => self::num($json['max_cursor'] ?? 0),
            'has_more' => !empty($json['has_more']),
        ];
    }

    public static function getLiveRoom($webRid): array
    {
        $id = preg_replace('/\D/', '', (string)$webRid);
        if (!preg_match('/^\d{5,}$/', $id)) self::err('直播间 ID 不正确', 'BAD_INPUT', 400);
        try {
            $json = self::signedGet('/webcast/room/web/enter/', [
                'base' => self::LIVE,
                'live' => true,
                'referer' => self::LIVE . '/' . $id,
                'fields' => [
                    ['aid', '6383'], ['app_name', 'douyin_web'], ['live_id', '1'],
                    ['device_platform', 'web'], ['language', 'zh-CN'], ['enter_from', 'page_refresh'],
                    ['cookie_enabled', 'true'], ['screen_width', '1920'], ['screen_height', '1080'],
                    ['browser_language', 'zh-CN'], ['browser_platform', 'Win32'],
                    ['browser_name', 'Chrome'], ['browser_version', '150.0.0.0'],
                    ['os_name', 'Windows'], ['os_version', '10'], ['web_rid', $id],
                    ['room_id_str', ''], ['enter_source', ''], ['is_need_double_stream', 'false'],
                    ['insert_task_id', ''], ['live_reason', ''],
                ],
            ]);
        } catch (\Throwable $e) {
            if ($e instanceof DouyinException && $e->upstreamStatus === 4001038) {
                self::err('直播间不存在或已下播', 'LIVE_NOT_FOUND', 404);
            }
            throw $e;
        }
        $rooms = $json['data']['data'] ?? null;
        if (!is_array($rooms) || !count($rooms)) {
            self::err('直播间不存在或已下播', 'LIVE_NOT_FOUND', 404);
        }
        $room = $rooms[0];
        if (!is_array($room)) $room = [];
        $room['web_stream_url'] = is_array($json['data']['web_stream_url'] ?? null) ? $json['data']['web_stream_url'] : [];
        return self::normalizeRoom($room, $id);
    }

    /**
     * 直播弹幕原始字节流（protobuf）。cursor / internal_ext 原样透传。
     * 解码入口：Proto::decodeLiveResponse($bytes)（本类 decodeLiveMessages 亦可直接调用）。
     *
     * @return string 原始 protobuf 二进制（Http::get body 原样返回）
     */
    public static function fetchLiveMessages($room, $cursor = '', $internalExt = ''): string
    {
        $roomId = (string)(is_array($room) ? ($room['room_id'] ?? '') : '');
        $webRid = (string)(is_array($room) ? ($room['web_rid'] ?? '') : '');
        $device = Seeds::device();
        $ua = $device['ua'];
        $lastError = null;
        $attempts = min(3, count(Seeds::all()));
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $idx = self::nextSeedIndex();
            $seed = Seeds::get($idx);
            try {
                $fields = [
                    ['resp_content_type', 'protobuf'], ['did_rule', '3'], ['device_id', ''],
                    ['app_name', 'douyin_web'], ['endpoint', 'live_pc'], ['support_wrds', '1'],
                    ['user_unique_id', (string)($seed['webid'] ?? '')], ['identity', 'audience'],
                    ['need_persist_msg_count', '15'], ['insert_task_id', ''], ['live_reason', ''],
                    ['room_id', $roomId], ['version_code', '180800'], ['last_rtt', '0'],
                    ['live_id', '1'], ['aid', '6383'], ['fetch_rule', '1'],
                    ['cursor', (string)$cursor], ['internal_ext', (string)$internalExt], ['device_platform', 'web'],
                    ['cookie_enabled', 'true'], ['screen_width', '1920'], ['screen_height', '1080'],
                    ['browser_language', 'zh-CN'], ['browser_platform', 'Win32'],
                    ['browser_name', 'Mozilla'], ['browser_version', preg_replace('/^Mozilla\//', '', $ua)],
                    ['browser_online', 'true'], ['tz_name', 'Asia/Shanghai'], ['msToken', Base::randomToken(128)],
                ];
                $abogus = Sign::aBogus($fields, $ua, 'live.douyin.com');
                $fields[] = ['a_bogus', $abogus];
                $url = self::LIVE . '/webcast/im/fetch/?' . Base::buildQuery($fields, true);
                $referer = $webRid !== '' ? (self::LIVE . '/' . $webRid) : (self::LIVE . '/');
                $res = Http::get($url, self::baseHeaders($seed, $referer, true), self::cookieHeader($seed, true), 20);
                if ($res['status'] >= 200 && $res['status'] < 300 && $res['body'] !== '' && $res['body'] !== false) {
                    self::markSeed($idx, true);
                    return (string)$res['body'];
                }
                self::err('弹幕接口返回空数据', 'EMPTY_RESPONSE', 502);
            } catch (\Throwable $e) {
                self::markSeed($idx, false);
                $lastError = $e;
            }
        }
        if ($lastError instanceof DouyinException) throw $lastError;
        self::err('弹幕连接失败', 'LIVE_IM_FAIL', 502);
    }

    /** 便捷解码：把 fetchLiveMessages 的字节交给 Proto 解码器。 */
    public static function decodeLiveMessages(string $bytes): array
    {
        return Proto::decodeLiveResponse($bytes);
    }

    /** 老版 billboard 兜底源：只有 word + hot_value。 */
    private static function hotSearchFallback(): array
    {
        $res = Http::get('https://www.iesdouyin.com/web/api/v2/hotsearch/billboard/word/', [
            'accept: application/json, text/plain, */*',
            'accept-language: zh-CN,zh;q=0.9',
            'user-agent: ' . Seeds::device()['ua'],
            'referer: ' . self::WWW . '/',
        ], '', 8);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            self::err('热榜兜底接口 HTTP ' . $res['status'], 'UPSTREAM_HTTP', 502);
        }
        $json = json_decode((string)$res['body'], true);
        return (is_array($json) && is_array($json['word_list'] ?? null)) ? $json['word_list'] : [];
    }

    /**
     * 抖音热榜。主源走统一签名通道，失败切 billboard 兜底；整段包在 Cache::remember
     * 里实现 LKG（两路都失败时返回上一份缓存，Cache 内部 stale-on-error）。
     */
    public static function getHotSearch($opts = []): array
    {
        $limit = (int)($opts['limit'] ?? 50);
        $timeout = (int)($opts['timeout'] ?? 9);
        return Cache::remember('douyin:hot_search:' . $limit, 60, function () use ($limit, $timeout) {
            $list = [];
            $activeTime = 0;
            $primaryError = null;
            try {
                $json = self::signedGet('/aweme/v1/web/hot/search/list/', [
                    'fields' => self::HOT_FIELDS,
                    'referer' => self::WWW . '/hot',
                    'timeout' => $timeout,
                    'retries' => 1,
                ]);
                $data = is_array($json['data'] ?? null) ? $json['data'] : $json;
                $list = $data['word_list'] ?? $json['word_list'] ?? [];
                $activeTime = self::num($data['active_time'] ?? $json['active_time'] ?? 0);
            } catch (\Throwable $e) {
                $primaryError = $e;
            }
            if (!is_array($list) || !count($list)) {
                try {
                    $list = self::hotSearchFallback();
                } catch (\Throwable $e) {
                    if ($primaryError instanceof \Throwable) throw $primaryError;
                    throw $e;
                }
            }
            if (!is_array($list) || !count($list)) {
                self::err('热榜暂时取不到，稍后再试', 'HOT_UNAVAILABLE', 502);
            }
            $data = self::normalizeHotList('douyin', $list, ['activeTime' => $activeTime, 'limit' => $limit]);
            $data['fetched_at'] = time();
            if (empty($data['updated_at'])) {
                // 兜底源没有 active_time，用条目里最新的事件时间，避免前端显示 1970。
                $max = 0;
                foreach ($list as $item) {
                    if (is_array($item)) $max = max($max, self::num($item['event_time'] ?? 0));
                }
                $data['updated_at'] = $max;
            }
            return $data;
        });
    }

    /** 从 /hot 页面 HTML 里取第一条作品 id（扫 indexOf 比正则省 CPU）。 */
    public static function pickTopicVideoId($html): string
    {
        $text = (string)$html;
        $at = strpos($text, '/video/');
        while ($at !== false) {
            $tail = substr($text, $at + 7, 20);
            if (preg_match('/^(\d{15,20})/', $tail, $m)) return $m[1];
            $at = strpos($text, '/video/', $at + 7);
        }
        return '';
    }

    /** 热榜话题 → 代表作品（/hot/{sid} 的 SSR，凭证来自 Seeds::hotAc()）。 */
    public static function getHotTopicVideo($sentenceId, $opts = []): array
    {
        $sid = trim((string)$sentenceId);
        if (!preg_match('/^\d{6,20}$/', $sid)) self::err('热点参数不正确', 'BAD_INPUT', 400);
        $timeout = (int)($opts['timeout'] ?? 12);
        $cookie = (string)($opts['cookie'] ?? '');
        if ($cookie === '') {
            $ac = Seeds::hotAc();
            $cookie = '__ac_nonce=' . ($ac['nonce'] ?? '') . '; __ac_signature=' . ($ac['signature'] ?? '');
        }
        $url = self::WWW . '/hot/' . $sid;
        $headers = [
            'user-agent: ' . Seeds::device()['ua'],
            'accept: text/html,application/xhtml+xml',
            'accept-language: zh-CN,zh;q=0.9',
            'referer: ' . self::WWW . '/hot',
        ];
        $res = Http::get($url, $headers, $cookie, $timeout);
        if ($res['status'] >= 300 && $res['status'] < 400 && !empty($res['headers']['location'])) {
            $res = Http::get(self::resolveUrl($res['headers']['location'], $url), $headers, $cookie, $timeout);
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            self::err('抖音热点页 HTTP ' . $res['status'], 'UPSTREAM_HTTP', 502);
        }
        $html = (string)$res['body'];
        $awemeId = self::pickTopicVideoId($html);
        if ($awemeId === '') {
            $expired = strlen($html) < self::HOT_PAGE_SHELL_BYTES;
            self::err(
                $expired ? '热点页凭证已过期，暂时定位不到作品' : '这条热榜还没有关联作品',
                $expired ? 'HOT_AC_EXPIRED' : 'HOT_TOPIC_EMPTY',
                404
            );
        }
        return ['sentence_id' => $sid, 'aweme_id' => $awemeId, 'url' => self::WWW . '/video/' . $awemeId];
    }

    /** 视频直链：iesdouyin play 端点 302 → CDN（校验 CDN 白名单）。 */
    public static function resolveVideoCdn($videoId, $ratio = '1080p'): array
    {
        $vid = trim((string)$videoId);
        if (!preg_match('/^[A-Za-z0-9_-]{8,80}$/', $vid)) self::err('视频参数不正确', 'BAD_INPUT', 400);
        if (!in_array($ratio, self::PLAY_RATIOS, true)) self::err('画质参数不正确', 'BAD_INPUT', 400);
        $target = 'https://www.iesdouyin.com/aweme/v1/play/?video_id=' . Sign::encodeStrict($vid)
            . '&ratio=' . Sign::encodeStrict($ratio) . '&line=0';
        $res = Http::get($target, [
            'user-agent: ' . Seeds::device()['ua'],
            'referer: ' . self::WWW . '/',
        ], '', 10);
        $location = (string)($res['headers']['location'] ?? '');
        if ($location === '') self::err('暂时拿不到视频直链，请稍后重试', 'UPSTREAM', 502);
        $final = self::resolveUrl($location, $target);
        $host = parse_url($final, PHP_URL_HOST);
        if (!$host || !self::isDouyinCdnHost($host)) {
            self::err('视频直链异常(' . (string)$host . ')', 'UPSTREAM', 502);
        }
        return ['url' => $final, 'ratio' => $ratio];
    }
}

/**
 * 数据层业务异常。getCode() 为 HTTP status，业务码在 $bizCode，
 * 上游 status_code 在 $upstreamStatus（用于 NOT_FOUND / LIVE_NOT_FOUND 映射）。
 */
class DouyinException extends \Exception
{
    public string $bizCode;
    public int $upstreamStatus;

    public function __construct(string $message, string $bizCode = 'DOUYIN_ERROR', int $status = 502, int $upstreamStatus = 0)
    {
        parent::__construct($message, $status);
        $this->bizCode = $bizCode;
        $this->upstreamStatus = $upstreamStatus;
    }
}
