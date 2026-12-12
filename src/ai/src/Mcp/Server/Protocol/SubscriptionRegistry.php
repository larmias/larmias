<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

use function array_keys;

/**
 * 资源订阅表：记录每个会话订阅了哪些 URI。
 *
 * 只存在进程内，跨 worker 推送需要额外的 pub/sub。
 */
class SubscriptionRegistry
{
    /**
     * 无会话（stateless）时使用的订阅者标识，与 SSE 流的 key 保持一致。
     */
    public const ANONYMOUS = 'anonymous';

    /**
     * sessionId => [uri => true].
     *
     * @var array<string, array<string, true>>
     */
    protected array $subscriptions = [];

    public function subscribe(?string $sessionId, string $uri): void
    {
        $this->subscriptions[$this->key($sessionId)][$uri] = true;
    }

    public function unsubscribe(?string $sessionId, string $uri): bool
    {
        $key = $this->key($sessionId);

        if (! isset($this->subscriptions[$key][$uri])) {
            return false;
        }

        unset($this->subscriptions[$key][$uri]);

        if ($this->subscriptions[$key] === []) {
            unset($this->subscriptions[$key]);
        }

        return true;
    }

    /**
     * 订阅了该 URI 的所有会话。
     *
     * @return array<int, string>
     */
    public function subscribers(string $uri): array
    {
        $subscribers = [];

        foreach ($this->subscriptions as $sessionId => $uris) {
            if (isset($uris[$uri])) {
                $subscribers[] = (string) $sessionId;
            }
        }

        return $subscribers;
    }

    public function isSubscribed(?string $sessionId, string $uri): bool
    {
        return isset($this->subscriptions[$this->key($sessionId)][$uri]);
    }

    /**
     * 会话结束时清空它的订阅。
     */
    public function removeSession(?string $sessionId): void
    {
        unset($this->subscriptions[$this->key($sessionId)]);
    }

    /**
     * @return array<int, string>
     */
    public function sessions(): array
    {
        return array_keys($this->subscriptions);
    }

    protected function key(?string $sessionId): string
    {
        return $sessionId === null || $sessionId === '' ? self::ANONYMOUS : $sessionId;
    }
}
