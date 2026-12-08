<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Support;

use function preg_match;
use function rawurldecode;
use function trim;

/**
 * 解析 Content-Disposition 中的文件名。
 */
final class ContentDisposition
{
    public static function filename(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        // 优先 RFC 5987 的 filename*=UTF-8''xxx，只有这一种才需要 URL 解码
        if (preg_match("/filename\\*=UTF-8''([^;\\s]+)/i", $header, $matches)) {
            return rawurldecode($matches[1]);
        }

        // 带引号的文件名允许包含空格与分号，不能按 [^";\s]+ 截断
        if (preg_match('/filename\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^;\s]+))/i', $header, $matches)) {
            $name = $matches[1];

            if ($name === '') {
                $name = $matches[2] ?? '';
            }

            if ($name === '') {
                $name = $matches[3] ?? '';
            }

            return $name !== '' ? $name : null;
        }

        return null;
    }
}
