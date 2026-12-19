<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\Auth;

use Larmias\Contracts\Cache\AtomicStringStoreInterface;

use function abs;
use function array_key_first;
use function count;
use function ctype_digit;
use function hash;
use function hash_equals;
use function hash_hmac;
use function max;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function time;

/**
 * HMAC-SHA256 请求签名校验。
 *
 * 签名串为：hex(hmac_sha256(timestamp . "\n" . body, secret))；
 * 带 nonce 时多一行：hex(hmac_sha256(timestamp . "\n" . nonce . "\n" . body, secret))，
 * 服务端在时间窗口内按 nonce 去重，防止请求被原样重放。
 */
class SignatureVerifier
{
    /**
     * 进程内去重表的容量上限，超出后淘汰最早的记录.
     */
    protected const MAX_SEEN = 1024;

    /**
     * 不校验时间戳时（window <= 0）nonce 的固定去重时长，秒.
     */
    protected const REPLAY_TTL = 86400;

    /**
     * 进程内分支的 nonce 记录：key => 过期时间.
     *
     * @var array<string, int>
     */
    protected array $seen = [];

    public function __construct(
        protected string $secret,
        protected int $window = 300,
        protected ?AtomicStringStoreInterface $store = null,
        protected string $replayPrefix = 'mcp:nonce:',
    ) {
    }

    public function verify(string $body, string $timestamp, string $signature, ?string $nonce = null): bool
    {
        if ($this->secret === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        if ($nonce !== null && ($nonce === '' || strlen($nonce) > 128)) {
            return false;
        }

        $time = (int) $timestamp;

        if ($this->window > 0 && abs(time() - $time) > $this->window) {
            return false;
        }

        if (str_starts_with($signature, 'sha256=')) {
            $signature = substr($signature, 7);
        }

        // 带 nonce 时签名串多一行，服务端据此在窗口内去重
        $payload = $nonce === null ? $timestamp . "\n" . $body : $timestamp . "\n" . $nonce . "\n" . $body;

        if (! hash_equals(hash_hmac('sha256', $payload, $this->secret), strtolower($signature))) {
            return false;
        }

        return $nonce === null || $this->firstUse($nonce);
    }

    /**
     * nonce 在窗口内只能出现一次.
     */
    protected function firstUse(string $nonce): bool
    {
        $key = $this->replayPrefix . hash('sha256', $this->secret . "\0" . $nonce);
        // window <= 0 表示不校验时间戳，但 nonce 仍要按固定时长去重，否则重放防护形同虚设
        $ttl = $this->window > 0 ? max(1, $this->window) : self::REPLAY_TTL;

        // 没有共享存储时退回进程内去重
        if ($this->store === null) {
            $now = time();
            $expiresAt = $this->seen[$key] ?? null;

            if ($expiresAt !== null && $expiresAt > $now) {
                return false;
            }

            $this->pruneSeen($now);
            $this->seen[$key] = $now + $ttl;

            return true;
        }

        // 期望值为 null 的 CAS 等价于 SETNX：首次写入成功，重放失败
        return $this->store->compareAndSwap($key, null, '1', $ttl);
    }

    /**
     * 清理过期的 nonce 记录，并保持进程内表有界.
     */
    protected function pruneSeen(int $now): void
    {
        foreach ($this->seen as $key => $expiresAt) {
            if ($expiresAt <= $now) {
                unset($this->seen[$key]);
            }
        }

        while (count($this->seen) >= self::MAX_SEEN) {
            unset($this->seen[array_key_first($this->seen)]);
        }
    }
}
