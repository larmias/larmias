<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Support;

use function implode;
use function mb_strcut;
use function strlen;
use function trim;

/**
 * 文本处理工具。
 */
final class Text
{
    /**
     * 按字节上限截断文本，保证不会切断多字节字符。
     */
    public static function limitBytes(string $text, int $limit): string
    {
        if ($limit <= 0 || strlen($text) <= $limit) {
            return $text;
        }

        return mb_strcut($text, 0, $limit, 'UTF-8');
    }

    /**
     * 拼接文本片段时避免出现首尾空白。
     */
    public static function join(string ...$parts): string
    {
        return trim(implode('', $parts));
    }
}
