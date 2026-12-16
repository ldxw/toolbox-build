<?php
/**
 * 抖音 / 快手工具箱 —— 插件主入口（路由层）
 *
 * 一个 alias(douyintool) → 本 App 类 → 16 个 public API 方法。
 * 路由 api/douyintool/<method> → plugin\utility\douyintool\App::<method>()
 *
 * 职责边界：本层只做「取参 + 入参校验 + 编排数据层 + msg() 包装」。
 * 缓存（Cache::remember）与限流（RateLimit::check）由 lib 数据层负责，本层不重复实现。
 * 热榜的 LKG 降级同样在数据层完成。
 *
 * 返回协议使用 app/common.php 的原生 msg()：{status, message, data}
 *   成功：status = 'ok'   失败：status = 'error'，错误文案在 message
 *   data 即各接口的实际 payload（前端 callApi 取 data 渲染）。
 */

namespace plugin\utility\douyintool;

use app\Plugin;
use plugin\utility\douyintool\lib\Douyin;
use plugin\utility\douyintool\lib\Kuaishou;
use plugin\utility\douyintool\lib\Proto;
use plugin\utility\douyintool\lib\Seeds;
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

    /** 取全部请求参数（GET / POST / JSON body 由框架 param() 合并） */
    private function params()
    {
        return request()->param();
    }

    /** 字符串参数，去首尾空白 */
    private function str($p, $key, $default = '')
    {
        return trim((string)($p[$key] ?? $default));
    }

    /** 非负整数参数；非法值回退到 fallback（对齐原版 intParam） */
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

    /**
     * 刷新密钥：读后台「插件变量」里 douyintool 的 seed_token 项。
     */
    private function seedToken()
    {
        if (function_exists('config_get')) {
            $raw = (string)config_get('plugin_vars_douyintool', '');
            if ($raw !== '') {
                $rows = json_decode($raw, true);
                if (is_array($rows)) {
                    foreach ($rows as $row) {
                        if (is_array($row) && isset($row['name']) && $row['name'] === 'seed_token') {
                            return trim((string)($row['value'] ?? ''));
                        }
                    }
                }
            }
        }
        return '';
    }

    /** 快手链接特征（文本命中后可精确核对 host，避免抖音链接夹带关键字误判） */
    private function isKuaishouText($text)
    {
        if (!preg_match('/kuaishou\.com|gifshow\.com|chenzhongtech\.com/i', $text)) return false;
        $host = parse_url($text, PHP_URL_HOST);
        if (!is_string($host) || $host === '') return true; // 口令/非标准 URL，按文本判定
        return Kuaishou::isKuaishouHost($host);
    }

    /** 作品 ID：抖音为 8 位以上数字 */
    private function validAwemeId($id)
    {
        return (bool)preg_match('/^\d{8,}$/', $id);
    }

    /** 快手作品 ID：6-64 位字母数字与 _.- */
    private function validKsId($id)
    {
        return (bool)preg_match('/^[A-Za-z0-9_.-]{6,64}$/', $id);
    }

    /* ------------------------------------------------------------------ */
    /* 16 个 API 方法                                                      */
    /* ------------------------------------------------------------------ */

    /** GET /api/health —— 探活 */
    public function health()
    {
        try {
            $d = new Douyin();
            $health = [
                'ok'  => true,
                'now' => (int)microtime(true) * 1000,
            ];
            if (method_exists($d, 'seedHealth')) {
                $health['seed_health'] = $d->seedHealth();
            }
            $health['seeds'] = 0;
            $health['ck_updated'] = Seeds::updatedAt();
            return $this->ok($health);
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /**
     * POST /api/seedRefresh —— 原版 CI 铸好 ck 后推送到此处落盘。
     * body: {token, seeds:[{ttwid,uifid,...}], hot_ac:{nonce,signature,created}}
     * token 来自后台「插件变量」douyintool 的 seed_token 项。
     * 未配置则拒绝任何推送。
     */
    public function seedRefresh()
    {
        $expected = $this->seedToken();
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
     * POST /api/parse —— 分享链接/口令解析（等价原版 full=1）
     * body: {text}
     * 返回 {platform,type,id,url,sec_uid,data:<作品对象>}
     */
    public function parse()
    {
        $p = request()->param();
        $text = $this->str($p, 'text');
        if ($text === '') return $this->fail('请求格式错误');
        if (strlen($text) > 16 * 1024) return $this->fail('内容过长，请只粘贴分享口令或链接');

        try {
            $parsed = null;
            if ($this->isKuaishouText($text)) {
                $ks = new Kuaishou();
                $parsed = $ks->resolveKuaishou($text);
            } else {
                $d = new Douyin();
                if (method_exists($d, 'parseDouyinUrl')) {
                    $parsed = $d->parseDouyinUrl($text);
                } elseif (method_exists($d, 'resolveShare')) {
                    $parsed = $d->resolveShare($text);
                }
            }

            $result = is_array($parsed) ? $parsed : [];
            $result['data'] = $this->loadParsed($result);
            return $this->ok($result);
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** 按解析结果补齐作品详情（full=1），失败不影响解析本身 */
    private function loadParsed(array $parsed)
    {
        $platform = (string)($parsed['platform'] ?? '');
        $type = (string)($parsed['type'] ?? '');
        $id = (string)($parsed['id'] ?? '');
        $url = (string)($parsed['url'] ?? '');

        try {
            if ($platform === 'kuaishou') {
                $ks = new Kuaishou();
                if ($type === 'video' && $id !== '') return $ks->getKuaishouPhoto($id);
                if ($type === 'live' && $url !== '') return $ks->getKuaishouLive($url);
                if ($type === 'user' && $url !== '') return $ks->getKuaishouUser($url);
                return null;
            }
            if ($type === 'video' && $id !== '') {
                $d = new Douyin();
                return $d->getAweme($id);
            }
        } catch (Throwable $e) {
            return null;
        }
        return null;
    }

    /** GET /api/aweme?id= —— 抖音作品详情 */
    public function aweme()
    {
        $p = request()->param();
        $id = $this->str($p, 'id');
        if (!$this->validAwemeId($id)) return $this->fail('作品 ID 不正确');
        try {
            $d = new Douyin();
            return $this->ok($d->getAweme($id));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/video-url?vid=&ratio= —— 视频 CDN 直链 */
    public function videoUrl()
    {
        $p = request()->param();
        $vid = $this->str($p, 'vid');
        $ratio = strtolower($this->str($p, 'ratio', '1080p'));
        if ($vid === '') return $this->fail('视频 ID 不正确');
        if ($ratio === '') $ratio = '1080p';
        try {
            $d = new Douyin();
            return $this->ok($d->resolveVideoCdn($vid, $ratio));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/comments?id=&cursor=&count= —— 抖音评论列表 */
    public function comments()
    {
        $p = request()->param();
        $id = $this->str($p, 'id');
        if (!$this->validAwemeId($id)) return $this->fail('作品 ID 不正确');
        $cursor = $this->intParam($p, 'cursor', 0);
        $count = $this->clamp($this->intParam($p, 'count', 20), 1, 50);
        try {
            $d = new Douyin();
            return $this->ok($d->getComments($id, $cursor, $count));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/replies?id=&comment_id=&cursor=&count= —— 抖音评论回复 */
    public function replies()
    {
        $p = request()->param();
        $id = $this->str($p, 'id');
        $cid = $this->str($p, 'comment_id');
        if (!$this->validAwemeId($id) || $cid === '' || strlen($cid) > 64) return $this->fail('参数不正确');
        $cursor = $this->intParam($p, 'cursor', 0);
        $count = $this->clamp($this->intParam($p, 'count', 10), 1, 30);
        try {
            $d = new Douyin();
            return $this->ok($d->getReplies($id, $cid, $cursor, $count));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/user?q= —— 抖音用户信息（resolveUser → getProfile） */
    public function user()
    {
        $p = request()->param();
        $q = $this->str($p, 'q');
        if ($q === '') return $this->fail('请输入抖音号或主页链接');
        if (strlen($q) > 300) return $this->fail('输入内容过长');
        try {
            $d = new Douyin();
            $secUid = $q;
            $source = null;
            if (method_exists($d, 'resolveUser')) {
                $resolved = $d->resolveUser($q);
                if (is_array($resolved)) {
                    $secUid = (string)($resolved['sec_uid'] ?? $q);
                    $source = $resolved['source'] ?? null;
                }
            }
            $profile = $d->getProfile($secUid);
            // 前端 user 视图一次渲染「资料 + 作品网格」，顺带取首屏作品；失败不影响资料
            $posts = [];
            try {
                $postsResult = $d->getUserPosts($secUid, 0, 18);
                if (is_array($postsResult)) {
                    $posts = $postsResult['posts'] ?? (isset($postsResult[0]) ? $postsResult : []);
                }
            } catch (Throwable $e) {
                $posts = [];
            }
            return $this->ok([
                'user'     => $profile,
                'posts'    => $posts,
                'resolved' => ['source' => $source],
            ]);
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/user/posts?sec_uid=&cursor=&count= —— 抖音用户作品列表 */
    public function userPosts()
    {
        $p = request()->param();
        $sec = $this->str($p, 'sec_uid');
        if (!preg_match('/^MS4wLjABAAAA[A-Za-z0-9_-]+$/', $sec)) return $this->fail('用户参数不正确');
        $cursor = $this->intParam($p, 'cursor', 0);
        $count = $this->clamp($this->intParam($p, 'count', 18), 1, 30);
        try {
            $d = new Douyin();
            return $this->ok($d->getUserPosts($sec, $cursor, $count));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /**
     * GET /api/live?rid= —— 直播间信息
     * rid 为纯数字走抖音；若传入快手链接/ID（q 或 rid 非数字）则走快手直播。
     */
    public function live()
    {
        $p = request()->param();
        $rid = $this->str($p, 'rid');
        $q = $this->str($p, 'q');
        $input = $rid !== '' ? $rid : $q;
        if ($input === '') return $this->fail('直播间 ID 不正确');

        $digits = preg_replace('/\D/', '', $rid);
        try {
            if (preg_match('/^\d{5,}$/', $digits)) {
                $d = new Douyin();
                return $this->ok($d->getLiveRoom($digits));
            }
            $ks = new Kuaishou();
            return $this->ok($ks->getKuaishouLive($input));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/live/messages?rid=&room_id=&cursor=&internal_ext= —— 直播弹幕 */
    public function liveMessages()
    {
        $p = request()->param();
        $roomId = $this->str($p, 'room_id');
        $rid = preg_replace('/\D/', '', $this->str($p, 'rid'));
        if (!preg_match('/^\d{8,}$/', $roomId) || !preg_match('/^\d{5,}$/', $rid)) {
            return $this->fail('直播间参数不正确');
        }
        $cursor = mb_substr($this->str($p, 'cursor'), 0, 2048);
        $ext = mb_substr($this->str($p, 'internal_ext'), 0, 4096);
        try {
            $d = new Douyin();
            $buf = $d->fetchLiveMessages(
                ['room_id' => $roomId, 'web_rid' => $rid],
                $cursor,
                $ext
            );
            $proto = new Proto();
            $decoded = $proto->decodeLiveResponse($buf);
            $result = is_array($decoded) ? $decoded : [];
            $result['ts'] = (int)microtime(true) * 1000;
            // 前端约定字段兜底
            if (!isset($result['messages'])) $result['messages'] = [];
            if (!isset($result['cursor'])) $result['cursor'] = $cursor;
            if (!isset($result['internal_ext'])) $result['internal_ext'] = $ext;
            return $this->ok($result);
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/ks/photo?id= —— 快手作品详情 */
    public function ksPhoto()
    {
        $p = request()->param();
        $id = $this->str($p, 'id');
        if (!$this->validKsId($id)) return $this->fail('快手作品 ID 不正确');
        try {
            $ks = new Kuaishou();
            return $this->ok($ks->getKuaishouPhoto($id));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/ks/user?q= —— 快手用户信息 */
    public function ksUser()
    {
        $p = request()->param();
        $q = $this->str($p, 'q');
        if ($q === '') return $this->fail('请输入快手号或主页链接');
        if (strlen($q) > 2000) return $this->fail('输入内容过长');
        try {
            $ks = new Kuaishou();
            return $this->ok($ks->getKuaishouUser($q));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/ks/comments?id=&cursor= —— 快手评论列表 */
    public function ksComments()
    {
        $p = request()->param();
        $id = $this->str($p, 'id');
        if (!$this->validKsId($id)) return $this->fail('快手作品 ID 不正确');
        $cursor = mb_substr($this->str($p, 'cursor'), 0, 64);
        try {
            $ks = new Kuaishou();
            return $this->ok($ks->getKuaishouComments($id, $cursor));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/ks/replies?id=&comment_id=&cursor= —— 快手评论回复 */
    public function ksReplies()
    {
        $p = request()->param();
        $id = $this->str($p, 'id');
        $cid = $this->str($p, 'comment_id');
        if (!$this->validKsId($id) || $cid === '' || strlen($cid) > 64) return $this->fail('评论参数不正确');
        $cursor = mb_substr($this->str($p, 'cursor'), 0, 64);
        try {
            $ks = new Kuaishou();
            return $this->ok($ks->getKuaishouReplies($id, $cid, $cursor));
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/hot?platform=&fresh= —— 抖音热榜（LKG 降级由数据层完成） */
    public function hot()
    {
        $p = request()->param();
        $platform = strtolower($this->str($p, 'platform', 'douyin'));
        if ($platform !== 'douyin') return $this->fail('这个平台的热榜还在接入');
        try {
            $d = new Douyin();
            return $this->ok($d->getHotSearch());
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }

    /** GET /api/hot/topic?sentence_id= —— 热点话题代表作品 */
    public function hotTopic()
    {
        $p = request()->param();
        $sid = $this->str($p, 'sentence_id');
        if (!preg_match('/^\d{6,20}$/', $sid)) return $this->fail('热点参数不正确');
        try {
            $d = new Douyin();
            $mapping = $d->getHotTopicVideo($sid);
            $result = is_array($mapping) ? $mapping : [];
            // 顺带带上作品详情；取不到不影响映射本身
            $awemeId = (string)($result['aweme_id'] ?? '');
            $detail = null;
            if ($awemeId !== '') {
                try {
                    $detail = $d->getAweme($awemeId);
                } catch (Throwable $e) {
                    $detail = null;
                }
            }
            $result['data'] = $detail;
            return $this->ok($result);
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }
}
