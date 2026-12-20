<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use Larmias\Contracts\CacheInterface;

use function is_array;

/**
 * 当前会话待确认流程的记录（文件缓存，与聊天记录共用同一个存储）。
 *
 * 一个会话同一时刻只保留一条待确认流程：报价待确认或收货待确认。
 */
final class PendingStore
{
    public const PREFIX = 'ai:assistant:pending:';

    public function __construct(protected CacheInterface $cache)
    {
    }

    /**
     * @return null|array{flow: string, workflow: string, run_id: string, text: string, message: string, actions: array<int, array{id: string, name: string, description: string}>, expires_at: null|int, created_at: int}
     */
    public function get(string $thread): ?array
    {
        $data = $this->cache->get(self::PREFIX . $thread);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function put(string $thread, array $data): void
    {
        $this->cache->set(self::PREFIX . $thread, $data);
    }

    public function forget(string $thread): void
    {
        $this->cache->delete(self::PREFIX . $thread);
    }
}