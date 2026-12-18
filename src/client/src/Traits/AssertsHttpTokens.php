<?php

declare(strict_types=1);

namespace Larmias\Client\Traits;

use InvalidArgumentException;

use function preg_match;

/**
 * 校验 HTTP 报文里的 token 与头值，阻止 CR/LF 注入.
 */
trait AssertsHttpTokens
{
    protected function assertToken(string $context, string $value): void
    {
        if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid ' . $context . ': ' . $value);
        }
    }

    protected function assertNoCrlf(string $context, string $value): void
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException('Invalid ' . $context . ': CR/LF is not allowed');
        }
    }
}
