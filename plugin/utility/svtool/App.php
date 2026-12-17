<?php
/**
 * 短视频解析工具箱 —— 插件主入口（路由层）
 *
 * 一个 alias(svtool) → 本 App 类 → 路由 api/svtool/<method> → App::<method>()
 * 本层只做「取参 + 入参校验 + 编排数据层 + msg() 包装」。
 *
 * 解析统一走国内 EO 聚合 API（lib/EoClient.php）：一个 /api/parse 按分享链接
 * 域名自动分派到 13 个平台。后台可配置多个 API，请求参数 api（索引或接口名）
 * 选中本次使用的接口；EoClient 用静态字段保存，PHP 每请求独立，天然隔离。
 *
 * 返回协议使用 app/common.php 的原生 msg()：{status, message, data}
 *   成功：status = 'ok'   失败：status = 'error'，错误文案在 message
 *   data 即各接口的实际 payload（前端 callApi 取 data 渲染）。
 */

namespace plugin\utility\svtool;

use app\Plugin;
use plugin\utility\svtool\lib\EoClient;
use plugin\utility\svtool\lib\Cache;
use Throwable;

class App extends Plugin
{
    /** 前端页面入口 */
    public function index()
    {
        return $this->view();
    }

    /* ------------------------------------------------------------------ */
    /* 工具方法                                                            */
    /* ------------------------------------------------------------------ */

    /** 字符串参数，去首尾空白 */
    private function str($p, $key, $default = '')
    {
        return trim((string)($p[$key] ?? $default));
    }

    /** 非负整数参数；非法值回退到 fallback */
    private function intParam($p, $name, $fallback = 0)
    {
        if (!isset($p[$name]) || $p[$name] === '') return $fallback;
        if (!is_numeric($p[$name])) return $fallback;
        $n = (int)$p[$name];
        return $n >= 0 ? $n : $fallback;
    }

    /** 区间裁剪 */
    private function clamp($n, $min, $max)
    {
        $n = (int)$n;
        return max($min, min($max, $n));
    }

    /** 成功返回 */
    private function ok($data)
    {
        return msg('ok', 'success', $data);
    }

    /** 失败返回 */
    private function fail($message)
    {
        return msg('error', $message);
    }

    /** 异常统一转错误响应，不回显内部堆栈 */
    private function err(Throwable $e)
    {
        $message = $e->getMessage();
        return $this->fail($message && $message !== '' ? $message : '服务异常，请稍后重试');
    }

    /** 请求入口选中本次使用的 API：参数 api 为索引数字或接口名，选不到回退第一个 */
    private function selectApi()
    {
        $p = request()->param();
        EoClient::select($p['api'] ?? null);
    }

    /** API 未配置时的清晰提示 */
    private function apiUnavailable()
    {
        return $this->fail('API 未配置：请在后台插件变量填 api1_base（国内 EO 解析 API 域名）');
    }

    /**
     * 把 API 返回的媒体字段换成代理地址，原始直链另存 *_origin。
     * url_download 是 download=true 的代理地址，供前端下载按钮使用。
     */
    private function withApiProxy(array $data): array
    {
        $type = strtolower((string)($data['_platform'] ?? 'douyin'));
        if (!empty($data['url'])) {
            $origin = (string)$data['url'];
            $data['url_origin'] = $origin;
            $data['url_download'] = EoClient::proxyUrl($origin, $type, true);
            $data['url'] = EoClient::proxyUrl($origin, $type, false);
        }
        if (!empty($data['cover'])) {
            $data['cover_origin'] = $data['cover'];
            $data['cover'] = EoClient::proxyUrl($data['cover'], $type, false, 'image');
        }
        if (!empty($data['images']) && is_array($data['images'])) {
            $data['images_proxy'] = [];
            foreach ($data['images'] as $img) {
                $u = $this->apiImgUrl($img);
                if ($u !== '') $data['images_proxy'][] = EoClient::proxyUrl($u, $type, false, 'image');
            }
        }
        return $data;
    }

    /** 从 API 的图片字段（字符串或 {url_list:[...]}/{url:...}）取直链 */
    private function apiImgUrl($img)
    {
        if (is_string($img)) return $img;
        if (is_array($img)) {
            if (isset($img['url_list']) && is_array($img['url_list'])) return (string)($img['url_list'][0] ?? '');
            if (isset($img['url'])) return (string)$img['url'];
        }
        return '';
    }

    /* ------------------------------------------------------------------ */
    /* API 方法                                                            */
    /* ------------------------------------------------------------------ */

    /** GET /api/health —— 探活 + 可选 API 列表供前端渲染切换器 */
    public function health()
    {
        $this->selectApi();
        return $this->ok([
            'ok' => true,
            'now' => (int)microtime(true) * 1000,
            'apis' => EoClient::choices(),
            'current' => EoClient::currentIndex(),
            'configured' => EoClient::configured(),
        ]);
    }

    /** 探测结果缓存有效期（秒） */
    private const PROBE_TTL = 600;

    /**
     * 带 TTL 的探测缓存：TTL 内直接返回上次结果，不再打外部接口。
     * force=1（用户手动刷新）时忽略缓存重新探测并覆盖。
     * 缓存键含当前 API 索引，切接口不会命中旧结果。
     */
    private function probeCached(string $key, callable $producer, bool $force): array
    {
        $old = Cache::stale($key);
        $fresh = is_array($old) && isset($old['checked_at']) && $old['checked_at'] > time() - self::PROBE_TTL;
        if (!$force && $fresh) {
            return ['cached' => true, 'checked_at' => $old['checked_at'], 'data' => $old['data']];
        }
        $data = $producer();
        $entry = ['checked_at' => time(), 'data' => $data];
        Cache::put($key, self::PROBE_TTL, $entry);
        return ['cached' => false, 'checked_at' => $entry['checked_at'], 'data' => $data];
    }

    /** 是否强制刷新（手动点「重新检测」按钮带 force=1） */
    private function forceRefresh(): bool
    {
        $p = request()->param();
        $v = strtolower((string)($p['force'] ?? ''));
        return $v === '1' || $v === 'true' || $v === 'yes';
    }

    /**
     * GET /api/checkPlatform?platform=&api= —— 单站点可用性 / 风控探测。
     * EO 聚合入口只有一个 /api/health，故所有平台共用同一整体状态。
     */
    public function checkPlatform()
    {
        $p = request()->param();
        $platform = strtolower($this->str($p, 'platform'));
        if ($platform === '') return $this->fail('请传入 platform');
        $this->selectApi();
        $key = 'probe_api_' . EoClient::currentIndex() . '_' . $platform;
        $out = $this->probeCached($key, function () {
            return EoClient::probe();
        }, $this->forceRefresh());
        return $this->ok($out);
    }

    /**
     * GET /api/checkAll?api=&force= —— 一次性探测全部平台（前端首屏批量点亮状态灯）。
     * 带 10 分钟缓存，避免反复进页面 / 多用户访问导致频繁打外部接口被风控。
     */
    public function checkAll()
    {
        $keys = ['douyin','kuaishou','xhs','bili','weibo','weiboV','toutiao','pipigx','ppxia','zuiyou','jimeng','doubao'];
        $this->selectApi();
        $key = 'probe_api_' . EoClient::currentIndex() . '_all';
        $out = $this->probeCached($key, function () use ($keys) {
            $probe = EoClient::probe();
            $r = [];
            foreach ($keys as $k) $r[$k] = $probe;
            return $r;
        }, $this->forceRefresh());
        return $this->ok([
            'results' => $out['data'],
            'cached' => $out['cached'],
            'checked_at' => $out['checked_at'],
        ]);
    }

    /**
     * POST /api/seedRefresh —— 铸好的游客 ck 推送到此处落盘（保留兼容，解析本身已不走本地 ck）。
     * 复用 douyintool 的 runtime 文件，CI 只需往任一插件推，两边共用同一套 ck。
     * body: {token, seeds:[...], hot_ac:{...}}
     */
    public function seedRefresh()
    {
        $expected = (string)config_get('svtool_seed_token', '');
        if ($expected === '') return $this->fail('未配置 seed token，刷新接口已关闭');

        $p = request()->param();
        $token = (string)($p['token'] ?? '');
        if ($token === '' || !hash_equals($expected, $token)) return $this->fail('token 不正确');

        $seeds = $p['seeds'] ?? null;
        if (!is_array($seeds) || !$seeds) return $this->fail('seeds 不能为空');
        $valid = [];
        foreach ($seeds as $s) {
            if (!is_array($s)) continue;
            if (empty($s['ttwid']) || empty($s['uifid'])) continue;
            $valid[] = [
                'id'       => (string)($s['id'] ?? ('seed' . count($valid))),
                'ttwid'    => (string)$s['ttwid'],
                'uifid'    => (string)$s['uifid'],
                'svwebid'  => (string)($s['svwebid'] ?? 'verify_'),
                'webid'    => (string)($s['webid'] ?? ''),
                'created'  => (int)($s['created'] ?? time()),
            ];
        }
        if (!$valid) return $this->fail('seeds 中没有可用的 ttwid/uifid');

        $hotAc = $p['hot_ac'] ?? null;
        $hot = null;
        if (is_array($hotAc) && !empty($hotAc['nonce']) && !empty($hotAc['signature'])) {
            $hot = [
                'nonce'     => (string)$hotAc['nonce'],
                'signature' => (string)$hotAc['signature'],
                'created'   => (int)($hotAc['created'] ?? time()),
            ];
        }

        $payload = [
            'seeds'   => $valid,
            'hot_ac'  => $hot,
            'updated' => time(),
        ];
        try {
            $dir = app()->getRootPath() . 'runtime';
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $file = $dir . DIRECTORY_SEPARATOR . 'douyintool_seeds.json';
            $tmp = $file . '.tmp';
            file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
            rename($tmp, $file);
            return $this->ok(['count' => count($valid), 'updated' => $payload['updated']]);
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /**
     * POST /api/parse —— 分享链接/口令解析（走 EO 聚合 /api/parse）。
     * body: {text|url, api}
     */
    public function parse()
    {
        $p = request()->param();
        $text = $this->str($p, 'text');
        if ($text === '') $text = $this->str($p, 'url');
        if ($text === '') return $this->fail('请求格式错误');
        if (strlen($text) > 16 * 1024) return $this->fail('内容过长，请只粘贴分享口令或链接');

        $this->selectApi();
        if (!EoClient::configured()) return $this->apiUnavailable();
        try {
            return $this->ok($this->withApiProxy(EoClient::parse($text)));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /**
     * POST /api/user?q=|url=|id= —— 用户主页资料 + 作品列表（EO /api/user）。
     * body: {q|url|id, count, api}
     */
    public function user()
    {
        $p = request()->param();
        $q = $this->str($p, 'q');
        if ($q === '') $q = $this->str($p, 'url');
        if ($q === '') $q = $this->str($p, 'id');
        if ($q === '') return $this->fail('请输入抖音号或主页链接');
        if (strlen($q) > 300) return $this->fail('输入内容过长');

        $this->selectApi();
        if (!EoClient::configured()) return $this->apiUnavailable();
        if (!EoClient::userKeyConfigured()) {
            return $this->fail('用户主页接口未配置鉴权 key：请在后台插件变量填 apiN_user_key（与 API 侧 USER_API_KEY 一致）');
        }
        $count = $this->clamp($this->intParam($p, 'count', 18), 1, 200);
        try {
            $data = EoClient::user($q, $count);
            $list = isset($data['list']) && is_array($data['list']) ? $data['list'] : [];
            foreach ($list as &$item) {
                if (is_array($item)) $item = $this->withApiProxy($item);
            }
            unset($item);
            return $this->ok([
                'user' => ['id' => $data['sec_uid'] ?? '', 'name' => $data['nickname'] ?? ''],
                'posts' => $list,
                'resolved' => ['source' => 'api', 'total' => $data['total'] ?? 0, 'has_more' => $data['has_more'] ?? false],
            ]);
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /**
     * POST /api/sv —— 聚合解析：EO 的 /api/parse 本身按域名分派全部平台。
     * body: {url, api}
     */
    public function sv()
    {
        $p = request()->param();
        $url = $this->str($p, 'url');
        if ($url === '') return $this->fail('请传入 url');

        $this->selectApi();
        if (!EoClient::configured()) return $this->apiUnavailable();
        try {
            return $this->ok($this->withApiProxy(EoClient::parse($url)));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /**
     * POST /api/comments —— 抖音作品评论列表（走 EO /api/comment，游客态无需 key）。
     * body: {id|url, cursor, count, api}。id 可为作品 aweme_id 或分享链接。
     */
    public function comments()
    {
        $p = request()->param();
        $id = $this->str($p, 'id');
        if ($id === '') $id = $this->str($p, 'url');
        if ($id === '') return $this->fail('请传入作品 id 或链接');
        if (strlen($id) > 500) return $this->fail('作品 id 过长');

        $this->selectApi();
        if (!EoClient::configured()) return $this->apiUnavailable();
        $cursor = $this->intParam($p, 'cursor', 0);
        $count = $this->clamp($this->intParam($p, 'count', 20), 1, 50);
        try {
            return $this->ok(EoClient::comment($id, '', $cursor, $count));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /**
     * POST /api/replies —— 某条评论的回复列表。
     * body: {id|url, comment_id, cursor, count, api}。
     */
    public function replies()
    {
        $p = request()->param();
        $id = $this->str($p, 'id');
        if ($id === '') $id = $this->str($p, 'url');
        if ($id === '') return $this->fail('请传入作品 id 或链接');
        if (strlen($id) > 500) return $this->fail('作品 id 过长');
        $cid = $this->str($p, 'comment_id');
        if ($cid === '' || strlen($cid) > 64) return $this->fail('评论 id 不正确');

        $this->selectApi();
        if (!EoClient::configured()) return $this->apiUnavailable();
        $cursor = $this->intParam($p, 'cursor', 0);
        $count = $this->clamp($this->intParam($p, 'count', 10), 1, 30);
        try {
            return $this->ok(EoClient::comment($id, $cid, $cursor, $count));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }
}
