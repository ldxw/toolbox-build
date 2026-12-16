<?php

namespace plugin\utility\douyintool\lib;

/**
 * 直播弹幕 protobuf 线格式解码器（等价移植自 proto.js）。
 *
 * 只声明 UI 需要的字段，未知字段按 wire type 安全跳过；纯 PHP 实现，
 * 不依赖任何外部扩展或 protobuf 运行时。
 */
class Proto
{
    /** @var array<string, array<int, array{0:string,1:string,2:?string,3:bool}>> */
    private static array $SCHEMAS = [
        'Response' => [
            1 => ['messages', 'message', 'Message', true],
            2 => ['cursor', 'string', null, false],
            4 => ['now', 'int', null, false],
            5 => ['internal_ext', 'string', null, false],
            8 => ['heartbeat_duration', 'int', null, false],
            9 => ['need_ack', 'bool', null, false],
        ],
        'Message' => [
            1 => ['method', 'string', null, false],
            2 => ['payload', 'bytes', null, false],
            3 => ['msg_id', 'int', null, false],
        ],
        'Common' => [
            1 => ['method', 'string', null, false],
            2 => ['msg_id', 'int', null, false],
            3 => ['room_id', 'int', null, false],
            4 => ['create_time', 'int', null, false],
            27 => ['room_id_str', 'string', null, false],
        ],
        'Image' => [
            1 => ['url_list', 'string', null, true],
        ],
        'User' => [
            1 => ['id', 'int', null, false],
            3 => ['nickname', 'string', null, false],
            9 => ['avatar_thumb', 'message', 'Image', false],
        ],
        'Text' => [
            1 => ['key', 'string', null, false],
            2 => ['default_pattern', 'string', null, false],
        ],
        'ChatMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['user', 'message', 'User', false],
            3 => ['content', 'string', null, false],
        ],
        'EmojiChatMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['user', 'message', 'User', false],
            4 => ['emoji_content', 'message', 'Text', false],
            5 => ['default_content', 'string', null, false],
        ],
        'GiftStruct' => [
            1 => ['image', 'message', 'Image', false],
            12 => ['diamond_count', 'int', null, false],
            16 => ['name', 'string', null, false],
        ],
        'GiftMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['gift_id', 'int', null, false],
            5 => ['repeat_count', 'int', null, false],
            7 => ['user', 'message', 'User', false],
            15 => ['gift', 'message', 'GiftStruct', false],
            29 => ['total_count', 'int', null, false],
        ],
        'MemberMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['user', 'message', 'User', false],
            3 => ['member_count', 'int', null, false],
            10 => ['action', 'int', null, false],
            12 => ['user_id', 'int', null, false],
        ],
        'LikeMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['count', 'int', null, false],
            3 => ['total', 'int', null, false],
            5 => ['user', 'message', 'User', false],
        ],
        'Contributor' => [
            1 => ['score', 'int', null, false],
            2 => ['user', 'message', 'User', false],
            3 => ['rank', 'int', null, false],
        ],
        'RoomUserSeqMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['ranks', 'message', 'Contributor', true],
            3 => ['total', 'int', null, false],
            7 => ['total_user', 'int', null, false],
            8 => ['total_user_str', 'string', null, false],
        ],
        'RoomStatsMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['display_short', 'string', null, false],
            3 => ['display_middle', 'string', null, false],
            5 => ['display_value', 'int', null, false],
        ],
        'ControlMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['action', 'int', null, false],
            3 => ['tips', 'string', null, false],
        ],
        'RoomMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['content', 'string', null, false],
        ],
        'SocialMessage' => [
            1 => ['common', 'message', 'Common', false],
            2 => ['user', 'message', 'User', false],
            3 => ['share_type', 'int', null, false],
            4 => ['action', 'int', null, false],
            5 => ['share_target', 'string', null, false],
        ],
    ];

    /** @var array<string, string> */
    private static array $METHOD_MAP = [
        'ChatMessage' => 'ChatMessage',
        'EmojiChatMessage' => 'EmojiChatMessage',
        'GiftMessage' => 'GiftMessage',
        'MemberMessage' => 'MemberMessage',
        'LikeMessage' => 'LikeMessage',
        'RoomUserSeqMessage' => 'RoomUserSeqMessage',
        'RoomStatsMessage' => 'RoomStatsMessage',
        'ControlMessage' => 'ControlMessage',
        'RoomMessage' => 'RoomMessage',
        'SocialMessage' => 'SocialMessage',
    ];

    /**
     * 从一个位置读取 varint，返回 [值, 新位置]。与 JS 版一致：最多消费 8 字节（shift < 53）。
     *
     * @return array{0:int, 1:int}
     */
    private static function readVarint(string $buf, int $pos): array
    {
        $len = strlen($buf);
        $value = 0;
        $shift = 0;
        while ($pos < $len && $shift < 53) {
            $b = ord($buf[$pos]);
            $pos++;
            $value += ($b & 0x7f) << $shift;
            if (!($b & 0x80)) {
                return [$value, $pos];
            }
            $shift += 7;
        }
        return [$value, $pos];
    }

    /** 按 wire type 跳过一个字段，返回新位置。 */
    private static function skip(string $buf, int $pos, int $wire): int
    {
        $len = strlen($buf);
        if ($wire === 0) {
            [, $pos] = self::readVarint($buf, $pos);
            return $pos;
        }
        if ($wire === 1) {
            return $pos + 8;
        }
        if ($wire === 2) {
            [$lenV, $p] = self::readVarint($buf, $pos);
            return $p + $lenV;
        }
        if ($wire === 5) {
            return $pos + 4;
        }
        return $len;
    }

    /**
     * 按 schema 解码一条消息。未知 schema 或畸形数据返回 null（不抛异常）。
     *
     * @return array<string,mixed>|null
     */
    public static function decode(string $buf, string $schemaName): ?array
    {
        $schema = self::$SCHEMAS[$schemaName] ?? null;
        if ($schema === null) {
            return null;
        }

        $out = [];
        $pos = 0;
        $len = strlen($buf);

        while ($pos < $len) {
            [$tag, $pos] = self::readVarint($buf, $pos);
            $field = intdiv($tag, 8);
            $wire = $tag & 7;
            $def = $schema[$field] ?? null;
            if ($def === null) {
                $pos = self::skip($buf, $pos, $wire);
                continue;
            }

            [$name, $type, $sub, $repeated] = $def;
            if ($type === 'int' || $type === 'bool') {
                if ($wire !== 0) {
                    $pos = self::skip($buf, $pos, $wire);
                    continue;
                }
                [$v, $pos] = self::readVarint($buf, $pos);
                $value = $type === 'bool' ? (bool) $v : $v;
            } elseif ($type === 'string' || $type === 'bytes' || $type === 'message') {
                if ($wire !== 2) {
                    $pos = self::skip($buf, $pos, $wire);
                    continue;
                }
                [$lenV, $pos] = self::readVarint($buf, $pos);
                $end = min($pos + $lenV, $len);
                $slice = substr($buf, $pos, $end - $pos);
                $pos = $end;
                if ($type === 'message') {
                    $value = self::decode($slice, (string) $sub);
                } else {
                    // string 与 bytes 在 PHP 里都是原始字节串（UTF-8 原样保留）
                    $value = $slice;
                }
            } else {
                $pos = self::skip($buf, $pos, $wire);
                continue;
            }

            if ($repeated) {
                if (!isset($out[$name]) || !is_array($out[$name])) {
                    $out[$name] = [];
                }
                $out[$name][] = $value;
            } else {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /** 模拟 JS 的 `value || fallback`（JS 假值：null/false/0/0.0/''/'0'/空数组）。 */
    private static function orDefault($value, $fallback)
    {
        if ($value === null || $value === false || $value === 0 || $value === 0.0
            || $value === '' || $value === '0' || $value === []) {
            return $fallback;
        }
        return $value;
    }

    /** 取头像首张 url_list。 */
    private static function avatar($user): string
    {
        return (string) self::orDefault($user['avatar_thumb']['url_list'][0] ?? null, '');
    }

    /**
     * 把解码后的对象转成 UI 事件数组；未知 method 返回 null。
     *
     * @param array<string,mixed> $obj
     * @return array<string,mixed>|null
     */
    private static function toEvent(string $method, array $obj): ?array
    {
        $time = $obj['common']['create_time'] ?? 0;
        $nickname = self::orDefault($obj['user']['nickname'] ?? null, '观众');
        $avatar = self::avatar($obj['user'] ?? null);

        switch ($method) {
            case 'ChatMessage':
                return [
                    'type' => 'chat',
                    'user' => $nickname,
                    'avatar' => $avatar,
                    'text' => self::orDefault($obj['content'] ?? null, ''),
                    'time' => $time,
                ];
            case 'EmojiChatMessage':
                return [
                    'type' => 'chat',
                    'user' => $nickname,
                    'avatar' => $avatar,
                    'text' => self::orDefault(
                        $obj['default_content'] ?? null,
                        self::orDefault($obj['emoji_content']['default_pattern'] ?? null, '[表情]')
                    ),
                    'time' => $time,
                    'emoji' => true,
                ];
            case 'GiftMessage':
                return [
                    'type' => 'gift',
                    'user' => $nickname,
                    'avatar' => $avatar,
                    'gift' => self::orDefault($obj['gift']['name'] ?? null, '礼物'),
                    'count' => self::orDefault(
                        $obj['repeat_count'] ?? null,
                        self::orDefault($obj['total_count'] ?? null, 1)
                    ),
                    'diamond' => self::orDefault($obj['gift']['diamond_count'] ?? null, 0),
                    'time' => $time,
                ];
            case 'MemberMessage':
                return [
                    'type' => 'enter',
                    'user' => $nickname,
                    'avatar' => $avatar,
                    'action' => $obj['action'] ?? null,
                    'count' => self::orDefault($obj['member_count'] ?? null, 0),
                    'time' => $time,
                ];
            case 'LikeMessage':
                return [
                    'type' => 'like',
                    'user' => $nickname,
                    'avatar' => $avatar,
                    'count' => self::orDefault($obj['count'] ?? null, 1),
                    'total' => self::orDefault($obj['total'] ?? null, 0),
                    'time' => $time,
                ];
            case 'RoomUserSeqMessage':
                $ranks = [];
                foreach (array_slice($obj['ranks'] ?? [], 0, 3) as $r) {
                    $ranks[] = [
                        'user' => self::orDefault($r['user']['nickname'] ?? null, ''),
                        'score' => self::orDefault($r['score'] ?? null, 0),
                    ];
                }
                return [
                    'type' => 'viewers',
                    'total' => self::orDefault(
                        $obj['total_user'] ?? null,
                        self::orDefault($obj['total'] ?? null, 0)
                    ),
                    'total_str' => self::orDefault($obj['total_user_str'] ?? null, ''),
                    'ranks' => $ranks,
                    'time' => $time,
                ];
            case 'RoomStatsMessage':
                return [
                    'type' => 'stats',
                    'online' => self::orDefault(
                        $obj['display_middle'] ?? null,
                        self::orDefault($obj['display_short'] ?? null, '')
                    ),
                    'total' => self::orDefault($obj['display_value'] ?? null, 0),
                    'time' => $time,
                ];
            case 'ControlMessage':
                return [
                    'type' => 'control',
                    'action' => $obj['action'] ?? null,
                    'text' => self::orDefault($obj['tips'] ?? null, ''),
                    'time' => $time,
                ];
            case 'RoomMessage':
                return [
                    'type' => 'notice',
                    'text' => self::orDefault($obj['content'] ?? null, ''),
                    'time' => $time,
                ];
            case 'SocialMessage':
                return [
                    'type' => 'social',
                    'user' => $nickname,
                    'avatar' => $avatar,
                    'action' => $obj['action'] ?? null,
                    'target' => self::orDefault($obj['share_target'] ?? null, ''),
                    'time' => $time,
                ];
            default:
                return null;
        }
    }

    /**
     * 解码直播响应字节流为事件数组（供数据层 fetchLiveMessages 调用）。
     *
     * @return array{messages:array<int,array<string,mixed>>,cursor:string,internal_ext:string,need_ack:bool,heartbeat:int}
     */
    public static function decodeLiveResponse(string $bytes): array
    {
        $res = self::decode($bytes, 'Response');
        if ($res === null) {
            return ['messages' => [], 'cursor' => '', 'internal_ext' => ''];
        }

        $messages = [];
        foreach ($res['messages'] ?? [] as $m) {
            $method = preg_replace('/^Webcast/', '', (string) ($m['method'] ?? ''));
            $schema = self::$METHOD_MAP[$method] ?? null;
            if ($schema === null || !isset($m['payload'])) {
                continue;
            }
            $obj = self::decode((string) $m['payload'], $schema);
            if ($obj !== null) {
                $event = self::toEvent($method, $obj);
                if ($event !== null) {
                    $messages[] = $event;
                }
            }
        }

        return [
            'messages' => $messages,
            'cursor' => self::orDefault($res['cursor'] ?? null, ''),
            'internal_ext' => self::orDefault($res['internal_ext'] ?? null, ''),
            'need_ack' => (bool) ($res['need_ack'] ?? false),
            'heartbeat' => self::orDefault($res['heartbeat_duration'] ?? null, 0),
        ];
    }
}
