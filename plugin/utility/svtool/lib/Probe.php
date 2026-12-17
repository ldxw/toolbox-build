<?php

namespace plugin\utility\svtool\lib;

use RuntimeException;
use Throwable;

/**
 * 各平台「可用性 / 风控」探针。
 *
 * 判定只依赖平台自己的核心端点，不依赖具体作品链接（分享链接会失效），
 * 因此能稳定反映「接口当前通不通、有没有被风控」。每个探针返回：
 *   ok     bool   是否可用
 *   status string ok | risk | down
 *   detail string 面向用户的结果说明
 *   risk   string 风控类型（risk 时非空）
 *   ms     int    探测耗时毫秒
 */
class Probe
{
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    /** 探测超时（秒）与最大响应体（避免拉回整页） */
    private const TIMEOUT = 12;
    private const MAX_BYTES = 4096;

    /**
     * 探测单个平台。$platform 为前端 PLATFORMS 的 key。
     *
     * @return array{ok:bool,status:string,detail:string,risk:string,ms:int}
     */
    public static function check(string $platform): array
    {
        $t0 = (int)(microtime(true) * 1000);
        try {
            switch ($platform) {
                case 'douyin':
                    $r = self::douyin();
                    break;
                case 'kuaishou':
                    $r = self::simpleGet('https://c.kuaishou.com/', [], '快手', false);
                    break;
                case 'xhs':
                    $r = self::simpleGet('https://www.xiaohongshu.com/explore/', [], '小红书');
                    break;
                case 'bili':
                    $r = self::simpleGet('https://api.bilibili.com/x/web-interface', ['referer: https://www.bilibili.com/'], '哔哩哔哩');
                    break;
                case 'weibo':
                case 'weiboV':
                    $r = self::simplePost('https://weibo.com/tv/api/component', ['referer: https://weibo.com/tv/'], 'page=/tv/show/', '微博');
                    break;
                case 'toutiao':
                    $r = self::simpleGet('https://www.toutiao.com/', [], '今日头条');
                    break;
                case 'pipigx':
                    $r = self::simplePost('https://h5.pipigx.com/ppapi/share/fetch_content', [], '{}', '皮皮搞笑');
                    break;
                case 'ppxia':
                    $r = self::simpleGet('https://h5.pipix.com/', [], '皮皮虾');
                    break;
                case 'zuiyou':
                    $r = self::simplePost('https://share.xiaochuankeji.cn/planck/share/post/detail_h5', [], '{}', '最右');
                    break;
                case 'jimeng':
                    $r = self::simplePost('https://jimeng.jianying.com/mweb/v1/get_item_info', [], '{}', '即梦AI');
                    break;
                case 'doubao':
                    $r = self::simplePost('https://www.doubao.com/creativity/share/get_video_share_info?version_code=20800', [], '{}', '豆包AI');
                    break;
                default:
                    return self::result(false, 'down', '未知平台：' . $platform, '', $t0);
            }
            $r['ms'] = (int)(microtime(true) * 1000) - $t0;
            return $r;
        } catch (Throwable $e) {
            return self::result(false, 'down', '探测异常：' . $e->getMessage(), '', $t0);
        }
    }

    /** 抖音：走真实签名接口取热搜，能验证游客 ck + 签名是否仍有效 */
    private static function douyin(): array
    {
        $t0 = (int)(microtime(true) * 1000);
        try {
            $data = Douyin::getHotSearch(['timeout' => 12, 'retries' => 1]);
            $n = is_array($data) && isset($data['items']) && is_array($data['items']) ? count($data['items']) : 0;
            if ($n > 0) {
                return self::result(true, 'ok', '接口正常（游客 ck + 签名可用，热搜 ' . $n . ' 条）', '', $t0);
            }
            return self::result(false, 'risk', '抖音接口返回空数据，可能触发风控或 ck 失效', 'EMPTY_OR_BLOCKED', $t0);
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $code = property_exists($e, 'bizCode') ? (string)$e->bizCode : '';
            $risk = '';
            if ($code === 'LOGIN_REQUIRED' || strpos($msg, '登录') !== false) $risk = 'LOGIN_REQUIRED';
            elseif (strpos($msg, '验证码') !== false || strpos($msg, '滑块') !== false || strpos($msg, '风控') !== false) $risk = 'CAPTCHA';
            elseif (strpos($msg, '游客') !== false || strpos($msg, '空响应') !== false) $risk = 'CK_INVALID';
            return self::result(false, 'down', '抖音接口不可用：' . $msg, $risk, $t0);
        }
    }

    /** 通用 GET 探针 */
    private static function simpleGet(string $url, array $headers, string $label, bool $follow = true): array
    {
        $t0 = (int)(microtime(true) * 1000);
        $h = array_merge(['user-agent: ' . self::UA, 'accept: text/html,application/json,*/*'], $headers);
        try {
            $res = self::rawRequest('GET', $url, $h, null, $follow);
            return self::judge($res, $label, $t0);
        } catch (Throwable $e) {
            return self::result(false, 'down', $label . '连接失败：' . $e->getMessage(), '', $t0);
        }
    }

    /** 通用 POST 探针 */
    private static function simplePost(string $url, array $headers, string $body, string $label): array
    {
        $t0 = (int)(microtime(true) * 1000);
        $h = array_merge(['user-agent: ' . self::UA, 'accept: application/json,*/*', 'content-type: application/x-www-form-urlencoded'], $headers);
        try {
            $res = self::rawRequest('POST', $url, $h, $body);
            return self::judge($res, $label, $t0);
        } catch (Throwable $e) {
            return self::result(false, 'down', $label . '连接失败：' . $e->getMessage(), '', $t0);
        }
    }

    /**
     * 裸请求：用 curl 直接拿 status + 响应头 + 截断 body。
     * 跟随重定向（探针要看到落地页的风控），但限制跳数与响应体大小。
     */
    private static function rawRequest(string $method, string $url, array $headers, ?string $body, bool $follow = true): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_NOSIGNAL => 1,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_ENCODING => 'gzip,deflate',
            CURLOPT_HEADER => true,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);
            throw new RuntimeException('网络错误(' . $errno . ')：' . $err);
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $head = substr((string)$raw, 0, $headerSize);
        $text = substr((string)$raw, $headerSize, self::MAX_BYTES);
        return ['status' => $status, 'head' => $head, 'body' => $text];
    }

    /** 按 HTTP 状态与响应体特征判通/风控/不通 */
    private static function judge(array $res, string $label, int $t0): array
    {
        $status = $res['status'];
        $blob = strtolower($res['head'] . ' ' . $res['body']);

        // 风控特征：验证码 / 滑块 / 访问被拒 / 异常校验页
        $riskPatterns = ['captcha', 'verifycode', '滑块', '验证码', '安全验证', '访问被拒绝', 'access denied', 'forbidden', '/sorry/', 'wappass', 'seccheck', 'punish', 'risk control'];
        foreach ($riskPatterns as $p) {
            if (strpos($blob, $p) !== false) {
                return self::result(false, 'risk', $label . '触发风控（' . $p . '），接口暂时不可用', $p, $t0);
            }
        }
        if ($status === 412 || $status === 403 || $status === 429) {
            return self::result(false, 'risk', $label . '返回 ' . $status . '，疑似反爬风控拦截', 'HTTP_' . $status, $t0);
        }
        if ($status >= 500) {
            return self::result(false, 'down', $label . '服务异常（HTTP ' . $status . '）', '', $t0);
        }
        if ($status === 0) {
            return self::result(false, 'down', $label . '无响应，连接被中断', '', $t0);
        }
        // 200/3xx/4xx(404 等) 且无风控特征：端点可达、平台在水，视为通
        // 空参探针返回「参数错误」「invalid parameter」「系统错误」都说明接口本身在响应
        $note = $status >= 400 ? '（HTTP ' . $status . '）' : '';
        return self::result(true, 'ok', $label . '接口可达' . $note . '，可正常解析', '', $t0);
    }

    /** 统一结果构造 */
    private static function result(bool $ok, string $status, string $detail, string $risk, int $t0): array
    {
        return [
            'ok' => $ok,
            'status' => $status,
            'detail' => $detail,
            'risk' => $risk,
            'ms' => (int)(microtime(true) * 1000) - $t0,
        ];
    }
}
