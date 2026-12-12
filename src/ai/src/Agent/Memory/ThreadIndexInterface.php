<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Memory;

/**
 * 会话列表索引：让界面能列出历史线程，消息本身仍由 MessageStoreInterface 保存。
 */
interface ThreadIndexInterface
{
    /**
     * 记录一次运行，首次出现时用 $title 作为会话标题.
     */
    public function touch(string $threadId, string $title = ''): void;

    /**
     * 从索引中移除线程.
     */
    public function forget(string $threadId): void;

    /**
     * 按最近活跃时间倒序返回线程列表.
     * @return array<int, array{id: string, title: string, updated_at: int}>
     */
    public function all(?int $limit = null): array;
}
