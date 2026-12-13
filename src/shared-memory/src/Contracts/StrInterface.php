<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Contracts;

interface StrInterface
{
    /**
     * @param string $key
     * @return mixed
     */
    public function get(string $key): mixed;

    /**
     * @param string $key
     * @param string $value
     * @return bool
     */
    public function set(string $key, string $value): bool;

    /**
     * 设置值并指定过期时间（秒）
     * @param string $key
     * @param string $value
     * @param int $ttl
     * @return bool
     */
    public function setex(string $key, string $value, int $ttl): bool;

    /**
     * 设置已有键的过期时间（秒），ttl <= 0 时删除该键
     * @param string $key
     * @param int $ttl
     * @return bool
     */
    public function expire(string $key, int $ttl): bool;

    /**
     * @param string $key
     * @return bool
     */
    public function del(string $key): bool;

    /**
     * @param string $key
     * @return bool
     */
    public function exists(string $key): bool;

    /**
     * @param string $key
     * @param int $step
     * @return string
     */
    public function incr(string $key, int $step): string;

    /**
     * @param string $key
     * @param int $step
     * @return string
     */
    public function decr(string $key, int $step): string;

    /**
     * 返回剩余生存时间：-2 键不存在，-1 未设置过期时间，其余为剩余秒数
     * @param string $key
     * @return int
     */
    public function ttl(string $key): int;

    /**
     * 清理所有已过期键
     * @return void
     */
    public function purgeExpired(): void;

    /**
     * @return bool
     */
    public function clear(): bool;

    /**
     * @return int
     */
    public function count(): int;
}