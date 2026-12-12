<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Session;

use Larmias\Ai\Mcp\Server\Contracts\McpSessionStoreInterface;
use Larmias\Contracts\CacheInterface;

use function is_array;

/**
 * 基于缓存的多 worker 会话存储。
 */
class CacheSessionStore implements McpSessionStoreInterface
{
    public function __construct(
        protected CacheInterface $cache,
        protected string $prefix = 'mcp:session:',
        protected int $ttl = 1800,
    ) {
    }

    public function get(string $id): ?McpSession
    {
        $data = $this->cache->get($this->prefix . $id);

        if (! is_array($data)) {
            return null;
        }

        $session = new McpSession(
            (string) ($data['id'] ?? $id),
            (string) ($data['protocolVersion'] ?? ''),
            (bool) ($data['initialized'] ?? false),
            (int) ($data['createdAt'] ?? 0),
        );

        if ($session->isExpired($this->ttl)) {
            $this->delete($id);

            return null;
        }

        return $session;
    }

    public function put(McpSession $session): void
    {
        $this->cache->set($this->prefix . $session->id, [
            'id' => $session->id,
            'protocolVersion' => $session->protocolVersion,
            'initialized' => $session->initialized,
            'createdAt' => $session->createdAt,
        ], $this->ttl > 0 ? $this->ttl : null);
    }

    public function delete(string $id): void
    {
        $this->cache->delete($this->prefix . $id);
    }
}
