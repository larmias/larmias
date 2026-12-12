<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Memory;

/**
 * 不提供会话列表的存储：进程内存储或未启用索引时使用.
 */
final class NullThreadIndex implements ThreadIndexInterface
{
    public function touch(string $threadId, string $title = ''): void
    {
    }

    public function forget(string $threadId): void
    {
    }

    public function all(?int $limit = null): array
    {
        return [];
    }
}
