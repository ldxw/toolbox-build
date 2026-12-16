<?php

namespace plugin\utility\douyintool\lib;

/**
 * bd-ticket-guard 客户端凭证。
 *
 * 逐字取自 /tmp/dycf/src/live-guard.js：本地 EC P-256 公钥 + 两个 cookie，
 * 服务端接受 cookie 中携带的匹配公钥，因此无需登录即可过直播 ticket guard。
 */
class LiveGuard
{
    /** @var string 本地生成的 P-256 公钥（base64） */
    const PUBLIC_KEY = 'BA72rvmKaULHTGptkLfSVAtq5heCM6vyl4cFXZ/SRocRDOyIbR6BYYuMG/hUVSMjTQTUGv65MXf264/+XjXPviY=';

    /** @var array guard cookie */
    const COOKIES = [
        'bd_ticket_guard_client_data' => 'eyJiZC10aWNrZXQtZ3VhcmQtdmVyc2lvbiI6MiwiYmQtdGlja2V0LWd1YXJkLWl0ZXJhdGlvbi12ZXJzaW9uIjoxLCJiZC10aWNrZXQtZ3VhcmQtcmVlLXB1YmxpYy1rZXkiOiJCQTcycnZtS2FVTEhUR3B0a0xmU1ZBdHE1aGVDTTZ2eWw0Y0ZYWi9TUm9jUkRPeUliUjZCWVl1TUcvaFVWU01qVFFUVUd2NjVNWGYyNjQvK1hqWFB2aVk9IiwiYmQtdGlja2V0LWd1YXJkLXdlYi12ZXJzaW9uIjoyfQ%3D%3D',
        'bd_ticket_guard_client_web_domain' => '2',
    ];

    public static function publicKey(): string
    {
        return self::PUBLIC_KEY;
    }

    public static function cookies(): array
    {
        return self::COOKIES;
    }

    /** 拼成可直接用于 Cookie 请求头的字符串 */
    public static function cookieString(): string
    {
        $parts = [];
        foreach (self::COOKIES as $name => $value) {
            $parts[] = $name . '=' . $value;
        }
        return implode('; ', $parts);
    }

    /** 完整对象：publicKey + cookies */
    public static function all(): array
    {
        return [
            'publicKey' => self::PUBLIC_KEY,
            'cookies' => self::COOKIES,
        ];
    }
}
