<?php

namespace plugin\utility\douyintool\lib;

/**
 * 抖音请求签名公共类。
 *
 * 逐字抽取自 plugin/utility/videoparse/api/douyin.php 中已验证的实现：
 * SM3(GB/T 32905-2016) / RC4 变体 / 自定义 base64 / a_bogus /
 * x-secsdk-web-signature。本机 PHP hash_algos() 不含 sm3，故 SM3 内嵌实现。
 *
 * 对外只暴露两个静态方法：
 *   aBogus(params, ua, host)     → a_bogus 签名串
 *   webSignature(params, uifid)  → 带 timestamp / x-secsdk-web-signature 的查询串
 */
class Sign
{
    const WEBSIGN_CONST = 'A96D855A08C0A9707F8BEF0D9A527E4E';

    /**
     * 各 host 的 SDK 配置（逐字取自 abogus.js 的 HOSTS）。
     * www 这一组与已验证的 videoparse/api/douyin.php 完全一致。
     */
    private static $HOSTS = [
        'www.douyin.com' => ['sdk_version' => 1, 'sdk_minor' => 8, 'l40' => 132, 'l41' => 1, 'l42' => 1, 'aid' => 6383, 'page_id' => 11881],
        'login.douyin.com' => ['sdk_version' => 1, 'sdk_minor' => 14, 'l40' => 0, 'l41' => 0, 'l42' => 0, 'aid' => 6383, 'page_id' => 6241],
        'live.douyin.com' => ['sdk_version' => 1, 'sdk_minor' => 12, 'l40' => 0, 'l41' => 0, 'l42' => 0, 'aid' => 6383, 'page_id' => 7571],
        'creator.douyin.com' => ['sdk_version' => 1, 'sdk_minor' => 12, 'l40' => 0, 'l41' => 0, 'l42' => 0, 'aid' => 2906, 'page_id' => 33638],
    ];

    /** @var array 屏幕几何（www.douyin.com 已验证值） */
    private static $GEO = [1920, 953, 1920, 1040, 1920, 1040, 1920, 1080];

    private static $ALPHABET_UA = 'ckdp1h4ZKsUB80/Mfvw36XIgR25+WQAlEi7NLboqYTOPuzmFjJnryx9HVGDaStCe';
    private static $ALPHABET_OUT = 'Dkdpgh2ZmsQB80/MfvV36XI1R45-WUAlEixNLwoqYTOPuzKFjJnry79HbGcaStCe';

    private static $CHECK_FIELDS = [
        24, 26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 38, 39, 40, 41, 42, 43,
        44, 45, 46, 47, 48, 49, 51, 52, 53, 55, 56, 57, 59, 60, 61, 62, 63, 64,
        65, 66, 67, 68, 69, 70, 71, 72, 73, 74, 79, 80, 84, 85,
    ];
    private static $OUTPUT_FIELDS = [
        34, 44, 56, 61, 73, 29, 70, 45, 35, 49, 38, 66, 51, 68, 28, 48, 64, 47,
        30, 71, 26, 55, 31, 69, 59, 40, 62, 63, 27, 72, 41, 74, 57, 52, 42, 39,
        33, 67, 53, 43, 65, 46, 36, 24, 60, 32, 79, 80, 84, 85,
    ];

    /** @var int 签名会话计数器，跨调用递增以模拟同一浏览器会话 */
    private static $counter = 2;

    /* ------------------------------------------------------------------ */
    /* 公共接口                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * 生成 a_bogus 签名串。
     *
     * @param array  $params 可变查询参数。关联数组 [k=>v] 或有序 pairs [[k,v], ...]。
     *                       顺序即 query 顺序，务必与发请求的顺序一致。
     * @param string $ua     实际请求使用的 User-Agent（参与签名计算，必须一致）。
     * @param string $host   目标 host，决定 SDK 配置；默认 www.douyin.com（已验证）。
     *                       可选 login/live/creator.douyin.com。
     * @return string a_bogus 值（未 url 编码的 base64-like 串）。
     */
    public static function aBogus(array $params, string $ua = '', string $host = 'www.douyin.com'): string
    {
        if ($ua === '') $ua = self::defaultUa();
        $cfg = self::$HOSTS[$host] ?? self::$HOSTS['www.douyin.com'];
        $pairs = self::normalizePairs($params);
        $parts = [];
        foreach ($pairs as $pair) {
            $parts[] = $pair[0] . '=' . self::encodeStrict($pair[1]);
        }
        return self::abogusSign(implode('&', $parts), '', $ua, $cfg);
    }

    /**
     * 生成带 x-secsdk-web-signature 的查询串。
     *
     * 从 params 中取 uifid（无则留空），对每个参数做 loose 编码并按传入顺序拼接，
     * 追加 timestamp 后计算 md5(uifid_ts_CONST_signedQuery)。
     *
     * @param array  $params 可变查询参数（通常已包含 a_bogus）。
     * @param string $uifid  游客 uifid；pairs 中若含 uifid 键则以 pairs 为准。
     * @return string 形如 "k=v&...&timestamp=...&x-secsdk-web-signature=..." 的查询串（不含 ?）。
     */
    public static function webSignature(array $params, string $uifid = ''): string
    {
        $pairs = self::normalizePairs($params);

        $uifid = (string)$uifid;
        foreach ($pairs as $pair) {
            if ($pair[0] === 'uifid') {
                $uifid = $pair[1];
                break;
            }
        }

        $parts = [];
        foreach ($pairs as $pair) {
            $parts[] = $pair[0] . '=' . self::encodeLoose($pair[1]);
        }
        $canon = implode('&', $parts);

        if ($uifid !== '' && strpos($canon, 'uifid=') === false) {
            $canon = $canon ? $canon . '&uifid=' . self::encodeLoose($uifid) : 'uifid=' . self::encodeLoose($uifid);
        }

        $ts = time();
        $signedQuery = $canon ? $canon . '&timestamp=' . $ts : 'timestamp=' . $ts;

        $uifidValue = '';
        foreach (explode('&', $signedQuery) as $pair) {
            if (strpos($pair, 'uifid=') === 0) {
                $uifidValue = urldecode(substr($pair, 6));
                break;
            }
        }
        if ($uifidValue === '') $uifidValue = $uifid;

        $plain = $uifidValue . '_' . $ts . '_' . self::WEBSIGN_CONST . '_' . $signedQuery;
        return $signedQuery . '&x-secsdk-web-signature=' . md5($plain);
    }

    /** RFC3986 严格编码 */
    public static function encodeStrict($value): string
    {
        return str_replace(
            ['%21', '%2A', '%27', '%28', '%29'],
            ['!', '*', "'", '(', ')'],
            rawurlencode((string)$value)
        );
    }

    /** loose 编码（secsdk 规范化用） */
    public static function encodeLoose($value): string
    {
        return str_replace(['%21', '%2A', '%27', '%28', '%29'], ['!', '*', "'", '(', ')'], rawurlencode((string)$value));
    }

    /**
     * 把关联数组 / pairs 混装的输入归一化为 [[key, value], ...]，保持顺序。
     */
    public static function normalizePairs(array $params): array
    {
        $pairs = [];
        foreach ($params as $key => $value) {
            if (is_int($key) && is_array($value) && count($value) >= 2) {
                $pairs[] = [(string)$value[0], (string)$value[1]];
            } elseif (is_array($value)) {
                $pairs[] = [(string)$key, (string)($value[0] ?? '')];
            } elseif (is_bool($value)) {
                $pairs[] = [(string)$key, $value ? 'true' : 'false'];
            } else {
                $pairs[] = [(string)$key, (string)$value];
            }
        }
        return $pairs;
    }

    private static function defaultUa(): string
    {
        return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
            . '(KHTML, like Gecko) Chrome/150.0.0.0 Safari/537.36';
    }

    /**
     * 兼容调用方传入原始 query 字符串的规范化（供外部按需调用）。
     */
    public static function canonicalQuery($raw): string
    {
        $parts = [];
        foreach (explode('&', (string)$raw) as $pair) {
            if ($pair === '') continue;
            $idx = strpos($pair, '=');
            $key = $idx === false ? $pair : substr($pair, 0, $idx);
            $value = $idx === false ? '' : substr($pair, $idx + 1);
            $parts[] = urldecode($key) . '=' . self::encodeLoose(urldecode($value));
        }
        return implode('&', $parts);
    }

    /* ------------------------------------------------------------------ */
    /* a_bogus 核心（逐字移植已验证实现）                                    */
    /* ------------------------------------------------------------------ */

    private static function abogusSign($query, $body, $ua, array $cfg): string
    {
        self::$counter += 1;
        $t = intval(microtime(true) * 1000);

        $h1 = self::sm3(self::sm3($query . 'dhzx'));
        $h2 = self::sm3(self::sm3($body . 'dhzx'));
        $vMain = intval($cfg['sdk_version']);
        $vMinor = intval($cfg['sdk_minor']);

        $uaChars = [];
        foreach (str_split(trim($ua)) as $ch) $uaChars[] = ord($ch);
        $uaCipher = self::rc4([$vMain >> 8, $vMain & 255, $vMinor & 255], $uaChars);
        $hUa = self::sm3(self::b64($uaCipher, self::$ALPHABET_UA));

        $flags = 1;
        $L = array_fill(0, 88, 0);
        $L[12] = 3;
        $L[23] = [3, 82];
        $L[24] = 41;
        $L[25] = [1, 0, 1, 0, 1];
        $L[26] = intdiv($t - 1721836800000, 1000 * 60 * 60 * 24 * 14);
        $L[27] = self::$counter > 10745 ? 3 : (self::$counter > 1283 ? 4 : (self::$counter > 139 ? 5 : 6));
        $L[28] = 3;
        foreach (self::le($t, 6) as $i => $b) $L[29 + $i] = $b;
        $L[35] = $vMain & 255;
        $L[36] = ($vMain >> 8) & 255;
        $L[37] = [0, 0, 0, 0, $flags];
        $L[38] = $flags & 255;
        $L[39] = 0;
        $L[40] = intval($cfg['l40']);
        $L[41] = intval($cfg['l41']);
        $L[42] = intval($cfg['l42']);
        $L[43] = 0;
        foreach (self::le($vMinor, 4) as $i => $b) $L[44 + $i] = $b;
        $L[48] = ord($h1[9]);
        $L[49] = ord($h1[18]);
        $L[51] = self::escapeByte($h1, 3, 11, 12, !!($flags & 2));
        $L[52] = ord($h2[10]);
        $L[53] = ord($h2[19]);
        $L[55] = self::escapeByte($h2, 4, 8, 9, !!($flags & 4));
        $L[56] = ord($hUa[11]);
        $L[57] = ord($hUa[21]);
        $L[59] = self::escapeByte($hUa, 5, 12, 13, !!($flags & 8));
        foreach (self::le($t - 1, 6) as $i => $b) $L[60 + $i] = $b;
        $L[66] = $L[12];
        foreach (self::le(intval($cfg['page_id']), 4) as $i => $b) $L[67 + $i] = $b;
        foreach (self::le(intval($cfg['aid']), 4) as $i => $b) $L[71 + $i] = $b;

        $geoStr = implode('|', self::$GEO);
        $geoChars = [];
        foreach (str_split($geoStr) as $ch) $geoChars[] = ord($ch);
        $L[77] = $geoChars;
        $L[78] = count($geoChars);
        $L[79] = $L[78] & 255;
        $L[80] = ($L[78] >> 8) & 255;
        $tail = [];
        foreach (str_split((string)(($t + 3) & 255) . ',') as $ch) $tail[] = ord($ch);
        $L[82] = $tail;
        $L[83] = count($tail);
        $L[84] = $L[83] & 255;
        $L[85] = ($L[83] >> 8) & 255;

        $v6 = lcg_value() * 65535;
        $low = intval(floor($v6)) & 255;
        $high = (intval(floor($v6)) >> 8) & 255;
        $a8 = self::blend($L[25][0], $L[25][1], $low, $high);
        lcg_value();
        $check = intval(floor(lcg_value() * 240));
        $randomCheck = $check > 109 ? $check + ($check % 2) + 1 : $check;
        $permissions = (intval(floor(lcg_value() * 255)) & 77) | 2 | 16 | 32 | 128;
        $a8 = array_merge($a8, self::blend($L[25][2], $L[25][3], $randomCheck, $permissions));
        $L[86] = $a8;

        $chk = 0;
        $checkBytes = $a8;
        foreach (self::$CHECK_FIELDS as $index) $checkBytes[] = $L[$index];
        foreach ($checkBytes as $byte) $chk ^= intval($byte);
        $L[87] = self::toInt32($chk);

        $payload = [];
        foreach (self::$OUTPUT_FIELDS as $index) $payload[] = $L[$index];
        $payload = array_merge($payload, $L[77], $L[82], [$L[87]]);

        $head = self::blend(3, 82, intval(floor(lcg_value() * 65535)) & 255, intval(floor(lcg_value() * 40)));
        $plain = array_merge($a8, self::expand($payload));
        $cipher = self::rc4([211], array_map(function ($x) { return intval($x) & 0xffff; }, $plain));
        return self::b64(array_merge($head, array_map(function ($c) { return intval($c) & 255; }, $cipher)), self::$ALPHABET_OUT);
    }

    private static function le($value, $count): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = intdiv(intval($value), 2 ** (8 * $i)) & 255;
        }
        return $out;
    }

    private static function toInt32($value): int
    {
        $value &= 0xffffffff;
        return $value >= 0x80000000 ? $value - 0x100000000 : $value;
    }

    private static function rotl($x, $n): int
    {
        $n &= 31;
        $x &= 0xffffffff;
        return (($x << $n) | ($x >> (32 - $n))) & 0xffffffff;
    }

    private static function p0($x): int
    {
        return ($x ^ self::rotl($x, 9) ^ self::rotl($x, 17)) & 0xffffffff;
    }

    private static function p1($x): int
    {
        return ($x ^ self::rotl($x, 15) ^ self::rotl($x, 23)) & 0xffffffff;
    }

    private static function escapeByte($digest, $index, $reserved, $fallback, $force): int
    {
        $value = $index < strlen($digest) ? ord($digest[$index]) : $fallback;
        while ($value === $reserved) {
            $index++;
            $value = $index < strlen($digest) ? ord($digest[$index]) : $fallback;
        }
        return $force ? $reserved : $value;
    }

    private static function blend($c0, $c1, $r0, $r1): array
    {
        return [
            ($r0 & 170) | ($c0 & 85),
            ($r0 & 85) | ($c0 & 170),
            ($r1 & 170) | ($c1 & 85),
            ($r1 & 85) | ($c1 & 170),
        ];
    }

    private static function expand($arr): array
    {
        $out = [];
        $n = count($arr);
        $i = 0;
        while ($i < $n) {
            if ($i + 2 < $n) {
                $r = intval(floor(lcg_value() * 1000)) & 255;
                $out[] = ($r & 145) | ($arr[$i] & 110);
                $out[] = ($r & 66) | ($arr[$i + 1] & 189);
                $out[] = ($r & 44) | ($arr[$i + 2] & 211);
                $out[] = ($arr[$i] & 145) | ($arr[$i + 1] & 66) | ($arr[$i + 2] & 44);
            } else {
                $out[] = $arr[$i];
                if ($i + 1 < $n && $arr[$i + 1]) $out[] = $arr[$i + 1];
            }
            $i += 3;
        }
        return $out;
    }

    private static function rc4($key, $data): array
    {
        $box = [];
        for ($i = 0; $i < 256; $i++) $box[$i] = 255 - $i;
        $j = 0;
        $keyLength = count($key);
        for ($i = 0; $i < 256; $i++) {
            $j = ($j * $box[$i] + $j + $key[$i % $keyLength]) % 256;
            $t = $box[$i];
            $box[$i] = $box[$j];
            $box[$j] = $t;
        }
        $out = [];
        $i = 0;
        $j = 0;
        foreach ($data as $byte) {
            $i = ($i + 1) % 256;
            $j = ($j + $box[$i]) % 256;
            $t = $box[$i];
            $box[$i] = $box[$j];
            $box[$j] = $t;
            $out[] = $byte ^ $box[($box[$i] + $box[$j]) % 256];
        }
        return $out;
    }

    private static function b64($data, $alphabet): string
    {
        $out = '';
        $length = count($data);
        for ($i = 0; $i < $length; $i += 3) {
            $c0 = $data[$i];
            $c1 = $i + 1 < $length ? $data[$i + 1] : 0;
            $c2 = $i + 2 < $length ? $data[$i + 2] : 0;
            $n = min(3, $length - $i);
            $v = ($c0 << 16) | ($c1 << 8) | $c2;
            $idx = [($v >> 18) & 63, ($v >> 12) & 63, ($v >> 6) & 63, $v & 63];
            if ($n === 1) $out .= $alphabet[$idx[0]] . $alphabet[$idx[1]] . '==';
            elseif ($n === 2) $out .= $alphabet[$idx[0]] . $alphabet[$idx[1]] . $alphabet[$idx[2]] . '=';
            else $out .= $alphabet[$idx[0]] . $alphabet[$idx[1]] . $alphabet[$idx[2]] . $alphabet[$idx[3]];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* SM3 (GB/T 32905-2016)                                               */
    /* ------------------------------------------------------------------ */

    public static function sm3($data): string
    {
        $iv = [
            0x7380166f, 0x4914b2b9, 0x172442d7, 0xda8a0600,
            0xa96f30bc, 0x163138aa, 0xe38dee4d, 0xb0fb0e4e,
        ];
        $length = strlen($data);
        $pad = (56 - (($length + 1) % 64) + 64) % 64;
        $total = $length + 1 + $pad + 8;
        $buf = array_fill(0, $total, 0);
        for ($i = 0; $i < $length; $i++) $buf[$i] = ord($data[$i]);
        $buf[$length] = 0x80;
        $bits = $length * 8;
        for ($i = 0; $i < 8; $i++) {
            $buf[$total - 8 + $i] = ($bits >> (8 * (7 - $i))) & 0xff;
        }

        $v = $iv;
        for ($off = 0; $off < $total; $off += 64) {
            self::sm3Compress($v, $buf, $off);
        }
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $x = $v[$i];
            $out .= chr(($x >> 24) & 255) . chr(($x >> 16) & 255) . chr(($x >> 8) & 255) . chr($x & 255);
        }
        return $out;
    }

    private static function sm3Compress(&$v, $block, $offset): void
    {
        $w = array_fill(0, 68, 0);
        for ($i = 0; $i < 16; $i++) {
            $w[$i] = ($block[$offset + $i * 4] << 24)
                | ($block[$offset + $i * 4 + 1] << 16)
                | ($block[$offset + $i * 4 + 2] << 8)
                | $block[$offset + $i * 4 + 3];
        }
        for ($j = 16; $j < 68; $j++) {
            $w[$j] = (self::p1(($w[$j - 16] ^ $w[$j - 9] ^ self::rotl($w[$j - 3], 15)) & 0xffffffff)
                ^ self::rotl($w[$j - 13], 7) ^ $w[$j - 6]) & 0xffffffff;
        }
        $w1 = [];
        for ($j = 0; $j < 64; $j++) $w1[$j] = ($w[$j] ^ $w[$j + 4]) & 0xffffffff;

        $a = $v[0]; $b = $v[1]; $c = $v[2]; $d = $v[3];
        $e = $v[4]; $f = $v[5]; $g = $v[6]; $h = $v[7];
        for ($j = 0; $j < 64; $j++) {
            $tj = $j < 16 ? 0x79cc4519 : 0x7a879d8a;
            $ss1 = self::rotl((self::rotl($a, 12) + $e + self::rotl($tj, $j)) & 0xffffffff, 7);
            $ss2 = ($ss1 ^ self::rotl($a, 12)) & 0xffffffff;
            if ($j < 16) {
                $ff = ($a ^ $b ^ $c) & 0xffffffff;
                $gg = ($e ^ $f ^ $g) & 0xffffffff;
            } else {
                $ff = (($a & $b) | ($a & $c) | ($b & $c)) & 0xffffffff;
                $gg = (($e & $f) | ((~$e & 0xffffffff) & $g)) & 0xffffffff;
            }
            $tt1 = ($ff + $d + $ss2 + $w1[$j]) & 0xffffffff;
            $tt2 = ($gg + $h + $ss1 + $w[$j]) & 0xffffffff;
            $d = $c;
            $c = self::rotl($b, 9);
            $b = $a;
            $a = $tt1;
            $h = $g;
            $g = self::rotl($f, 19);
            $f = $e;
            $e = self::p0($tt2);
        }
        $v[0] = ($v[0] ^ $a) & 0xffffffff;
        $v[1] = ($v[1] ^ $b) & 0xffffffff;
        $v[2] = ($v[2] ^ $c) & 0xffffffff;
        $v[3] = ($v[3] ^ $d) & 0xffffffff;
        $v[4] = ($v[4] ^ $e) & 0xffffffff;
        $v[5] = ($v[5] ^ $f) & 0xffffffff;
        $v[6] = ($v[6] ^ $g) & 0xffffffff;
        $v[7] = ($v[7] ^ $h) & 0xffffffff;
    }
}
