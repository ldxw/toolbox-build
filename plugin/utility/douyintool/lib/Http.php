<?php

namespace plugin\utility\douyintool\lib;

use RuntimeException;

/**
 * HTTP 请求公共封装。
 *
 * 不自动跟随重定向（FOLLOWLOCATION=false），以便调用方读取 Location 头
 * 手动处理视频直链 / 短链跳转。body 原样返回（支持 protobuf 二进制）。
 * 任何 curl 传输错误抛 RuntimeException。
 */
class Http
{
    /**
     * GET 请求。
     *
     * @param string $url     完整 URL
     * @param array  $headers 请求头，形如 ['referer: https://...', 'x-token: ...']（每行一个字符串）
     * @param string $cookie  Cookie 请求头内容（不含 "Cookie: "）
     * @param int    $timeout 超时秒数
     * @return array ['status'=>int, 'body'=>string, 'headers'=>[小写名=>值]]
     * @throws RuntimeException
     */
    public static function get(string $url, array $headers = [], string $cookie = '', int $timeout = 15): array
    {
        return self::request('GET', $url, $headers, null, $cookie, $timeout);
    }

    /**
     * POST 请求。
     *
     * @param string $url     完整 URL
     * @param array  $headers 请求头（每行一个字符串）
     * @param mixed  $body    array → json_encode 并自动补 Content-Type: application/json；
     *                        string → 原样发送
     * @param string $cookie  Cookie 请求头内容
     * @param int    $timeout 超时秒数
     * @return array ['status'=>int, 'body'=>string, 'headers'=>[小写名=>值]]
     * @throws RuntimeException
     */
    public static function post(string $url, array $headers = [], $body = null, string $cookie = '', int $timeout = 15): array
    {
        return self::request('POST', $url, $headers, $body, $cookie, $timeout);
    }

    /**
     * 统一请求实现。
     */
    private static function request(string $method, string $url, array $headers, $body, string $cookie, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP curl 扩展未安装');
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_ENCODING, 'gzip');

        if ($method === 'POST') {
            if (is_array($body)) {
                $hasJsonType = false;
                foreach ($headers as $h) {
                    if (stripos($h, 'content-type:') === 0) { $hasJsonType = true; break; }
                }
                if (!$hasJsonType) $headers[] = 'Content-Type: application/json';
                $body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if ($cookie !== '') curl_setopt($ch, CURLOPT_COOKIE, $cookie);

        $responseHeaders = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($curl, $header) use (&$responseHeaders) {
            $len = strlen($header);
            $pos = strpos($header, ':');
            if ($pos !== false) {
                $name = strtolower(trim(substr($header, 0, $pos)));
                $responseHeaders[$name] = trim(substr($header, $pos + 1));
            }
            return $len;
        });

        $bodyOut = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = $errno ? curl_error($ch) : '';
        $status = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        curl_close($ch);

        if ($errno) {
            throw new RuntimeException('HTTP 请求失败: ' . $error . ' (errno ' . $errno . ')');
        }

        return [
            'status' => $status,
            'body' => $bodyOut === false ? '' : $bodyOut,
            'headers' => $responseHeaders,
        ];
    }
}
