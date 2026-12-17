<?php

namespace plugin\utility\svtool\lib;

/**
 * 游客凭证仓库。
 *
 * 运行时凭证直接复用 douyintool 的 runtime/douyintool_seeds.json（同一套游客 ck），
 * 本插件不再单独铸 ck、不再读 svtool_seeds.json。内置 SEEDS 仅作文件缺失时的兜底。
 */
class Seeds
{
    /** @var array 3 组游客凭证 */
    private static $SEEDS = [
        [
            'id' => 'seed0',
            'ttwid' => '1%7CaZkmy0Ex1M9gasrLOQ0bY7SYDnRiac-aytZS8jTnUdQ%7C1797293360%7C6e56c86628684479ead3c00bce188f6ab9a79dd92b3fa36f451242495aa5526c',
            'uifid' => '599531c2d0c6d0ef0aa9c3ee38b4d46f988bdec21e42bd2919803ff63c227dd10d5e35a6035f0f451b566a7cc6f46bf8da9203881c3bf07bed453901ecec7f22b505f23266e9ae18b2cf0e424b26c4dd',
            'svwebid' => 'verify_',
            'webid' => '7719316134878004770',
            'created' => 1797293363,
        ],
        [
            'id' => 'seed1',
            'ttwid' => '1%7CNzCX4HV0YcvFT-akoTd9gj0oXdHt3G407AdpE3X1xcM%7C1797293364%7C29d6c393041388b891a3222331abc3a9043b36a166b2f067716479e3c40fe081',
            'uifid' => '599531c2d0c6d0ef0aa9c3ee38b4d46f988bdec21e42bd2919803ff63c227dd10d5e35a6035f0f451b566a7cc6f46bf812862083c3e498215c9b868d24ee86797a04e4d40374e1f5feb2b23e0f817db0',
            'svwebid' => 'verify_mxny2dkx_FeCOmMZp_9QJO_4Vjb_BqIg_niol5IJzCj1m',
            'webid' => '7719316175750694443',
            'created' => 1797293367,
        ],
        [
            'id' => 'seed2',
            'ttwid' => '1%7CKTCWGh25dRRpmSzDBnKVO9OjQGyjZj-Hy0STT8YhWOA%7C1797293369%7C88135f052d5ded464e3e1a45b281dc0a282b653f5be18c0aef81d603c797eb7e',
            'uifid' => '599531c2d0c6d0ef0aa9c3ee38b4d46f988bdec21e42bd2919803ff63c227dd10d5e35a6035f0f451b566a7cc6f46bf8feaa602e3f52743297fd27b3f6f6d73b96574728e560bd7e80639f95781eddc8',
            'svwebid' => 'verify_mxny2hjv_85XS7F17_AIOb_4cgD_8KwE_BV1KXlppNg4D',
            'webid' => '7719316143345321523',
            'created' => 1797293372,
        ],
    ];

    /** @var array 设备指纹（seeds.js 的 DEVICE） */
    private static $DEVICE = [
        'ua' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Safari/537.36',
        'screen' => [1920, 1080, 1920, 1040],
        'window' => [1920, 1040, 1920, 953],
        'hardware_concurrency' => 16,
        'device_memory' => 16,
        'platform' => 'Win32',
        'browser' => 'Chrome',
        'browser_version' => '150.0.0.0',
    ];

    /** @var array 热榜反爬凭证（seeds.js 的 HOT_AC） */
    private static $HOT_AC = [
        'nonce' => '06b20853900127bee4fce',
        'signature' => '_02B4Z6wo00f01p9Z56gAAIDBwoWv9QjdbaKfacMAAM0D4b',
        'created' => 1797293372,
    ];

    /** runtime 覆盖文件：原版 CI 铸好 ck 后 POST 给 seedRefresh 写入这里 */
    private static $RUNTIME_FILE = null;
    /** null=尚未探测；数组=已加载（可能为空表示用内置） */
    private static $runtime = null;

    /**
     * 取运行时凭证：优先 douyintool 的 runtime/douyintool_seeds.json，缺失或损坏则回退内置 SEEDS。
     * 一次请求内只读一次文件。
     */
    private static function load(): array
    {
        if (self::$runtime !== null) return self::$runtime;
        $seeds = self::$SEEDS;
        try {
            if (self::$RUNTIME_FILE === null) {
                self::$RUNTIME_FILE = app()->getRootPath() . 'runtime/douyintool_seeds.json';
            }
            $file = self::$RUNTIME_FILE;
            if (is_file($file)) {
                $data = json_decode((string)file_get_contents($file), true);
                if (!empty($data['seeds']) && is_array($data['seeds'])) {
                    $valid = [];
                    foreach ($data['seeds'] as $s) {
                        if (!empty($s['ttwid']) && !empty($s['uifid'])) $valid[] = $s;
                    }
                    if ($valid) $seeds = $valid;
                }
            }
        } catch (\Throwable $e) {
            // runtime 不可读时静默回退内置凭证
        }
        self::$runtime = $seeds;
        return $seeds;
    }

    /**
     * 返回 3 组游客凭证，每组含 ttwid/uifid/svwebid/webid（另附 id/created）。
     *
     * @return array
     */
    public static function all(): array
    {
        return self::load();
    }

    /**
     * 按索引取一组凭证；越界回绕到第一组。
     */
    public static function get(int $index): array
    {
        $seeds = self::load();
        $n = count($seeds);
        return $seeds[($index % $n + $n) % $n];
    }

    /**
     * 热榜反爬凭证对（nonce/signature）。
     */
    public static function hotAc(): array
    {
        try {
            if (self::$RUNTIME_FILE === null) {
                self::$RUNTIME_FILE = app()->getRootPath() . 'runtime/douyintool_seeds.json';
            }
            if (is_file(self::$RUNTIME_FILE)) {
                $data = json_decode((string)file_get_contents(self::$RUNTIME_FILE), true);
                if (!empty($data['hot_ac']['nonce']) && !empty($data['hot_ac']['signature'])) {
                    return $data['hot_ac'];
                }
            }
        } catch (\Throwable $e) {
            // 回退内置
        }
        return self::$HOT_AC;
    }

    /**
     * ck 最后更新时间（Unix 秒）。
     * 取 douyintool runtime 文件里的 updated；没推送过时回退到内置凭证最晚的 created。
     */
    public static function updatedAt(): int
    {
        try {
            if (self::$RUNTIME_FILE === null) {
                self::$RUNTIME_FILE = app()->getRootPath() . 'runtime/douyintool_seeds.json';
            }
            if (is_file(self::$RUNTIME_FILE)) {
                $data = json_decode((string)file_get_contents(self::$RUNTIME_FILE), true);
                if (!empty($data['updated'])) return (int)$data['updated'];
            }
        } catch (\Throwable $e) {
            // 回退到内置凭证时间
        }
        $latest = 0;
        foreach (self::$SEEDS as $s) {
            if (!empty($s['created']) && (int)$s['created'] > $latest) $latest = (int)$s['created'];
        }
        return $latest;
    }

    /**
     * 设备指纹。
     */
    public static function device(): array
    {
        return self::$DEVICE;
    }
}
