<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Contracts;

interface ChannelInterface
{
    /**
     * @param string|array $channels
     * @param int $id
     * @return array
     */
    public function subscribe(string|array $channels, int $id): array;

    /**
     * @param string|array $channels
     * @param int $id
     * @return array
     */
    public function unsubscribe(string|array $channels, int $id): array;

    /**
     * @param string|array $channels
     * @return array
     */
    public function publish(string|array $channels): array;

    /**
     * @param int $id
     * @return array
     */
    public function channels(int $id): array;

    /**
     * @param int $id
     * @return bool
     */
    public function unsubscribeAll(int $id): bool;

    /**
     * 设置频道过期时间（秒），ttl <= 0 时删除频道
     * @param string $channel
     * @param int $ttl
     * @return bool
     */
    public function expire(string $channel, int $ttl): bool;

    /**
     * 返回剩余生存时间：-2 不存在，-1 无过期时间，其余为剩余秒数
     * @param string $channel
     * @return int
     */
    public function ttl(string $channel): int;

    /**
     * 清理所有已过期频道
     * @return void
     */
    public function purgeExpired(): void;
}