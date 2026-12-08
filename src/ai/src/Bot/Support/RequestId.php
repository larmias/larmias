<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Support;

use function bin2hex;
use function microtime;
use function random_bytes;
use function sprintf;

/**
 * 请求标识生成器。
 *
 * 与官方 SDK 保持一致：{cmd}_{毫秒时间戳}_{随机串}，
 * 回调回复直接透传回调帧的 req_id，其余请求自行生成。
 */
final class RequestId
{
    public static function generate(string $prefix): string
    {
        return sprintf('%s_%d_%s', $prefix, (int) (microtime(true) * 1000), bin2hex(random_bytes(4)));
    }
}
