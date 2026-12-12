<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\Auth;

use function abs;
use function ctype_digit;
use function hash_equals;
use function hash_hmac;
use function str_starts_with;
use function strtolower;
use function substr;
use function time;

/**
 * HMAC-SHA256 请求签名校验。
 *
 * 签名串为：hex(hmac_sha256(timestamp . "\n" . body, secret))
 */
class SignatureVerifier
{
    public function __construct(
        protected string $secret,
        protected int $window = 300,
    ) {
    }

    public function verify(string $body, string $timestamp, string $signature): bool
    {
        if ($this->secret === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        $time = (int) $timestamp;

        if ($this->window > 0 && abs(time() - $time) > $this->window) {
            return false;
        }

        if (str_starts_with($signature, 'sha256=')) {
            $signature = substr($signature, 7);
        }

        $expected = hash_hmac('sha256', $timestamp . "\n" . $body, $this->secret);

        return hash_equals($expected, strtolower($signature));
    }
}
