<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

use function count;
use function microtime;

/**
 * 服务端发起、等待客户端响应的请求表。
 *
 * 与 CancellationRegistry 一样只存在进程内：客户端回包必须落在同一个 worker 才能被唤醒。
 */
class ServerRequestRegistry
{
    /**
     * 请求 id => 会话、响应与过期时间。
     *
     * @var array<int, array{session: null|string, response: null|array<string, mixed>, expires: float}>
     */
    protected array $pending = [];

    protected int $sequence = 0;

    public function nextId(): int
    {
        return ++$this->sequence;
    }

    public function register(int $id, ?string $sessionId, float $ttl): void
    {
        $this->pending[$id] = [
            'session' => $sessionId,
            'response' => null,
            'expires' => microtime(true) + $ttl,
        ];
    }

    /**
     * 客户端回包时调用；没有匹配的请求说明已超时或不属于本 worker。
     *
     * @param array<string, mixed> $message
     */
    public function resolve(int|string $id, array $message, ?string $sessionId = null): bool
    {
        if (! isset($this->pending[$id])) {
            return false;
        }

        // 只有发起请求的会话能应答，避免其他会话抢答
        if ($this->pending[$id]['session'] !== $sessionId) {
            return false;
        }

        $this->pending[$id]['response'] = $message;

        return true;
    }

    /**
     * 取走已到达的响应；未到达或已过期返回 null。
     *
     * @return null|array<string, mixed>
     */
    public function take(int $id): ?array
    {
        $entry = $this->pending[$id] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['response'] === null) {
            if (microtime(true) > $entry['expires']) {
                unset($this->pending[$id]);
            }

            return null;
        }

        unset($this->pending[$id]);

        return $entry['response'];
    }

    public function forget(int $id): void
    {
        unset($this->pending[$id]);
    }

    public function pendingCount(): int
    {
        return count($this->pending);
    }
}
