<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Client\Command;

use Larmias\SharedMemory\Client\Connection;

/**
 * @mixin Connection
 */
trait Str
{
    /**
     * @param string $key
     * @param mixed|null $default
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $result = $this->command('str:get', [$key]);
        return $result && $result->success ? $this->payload($result) : $default;
    }

    /**
     * @param string $key
     * @param string $value
     * @return bool
     */
    public function set(string $key, string $value): bool
    {
        $result = $this->command('str:set', [$key, $value]);
        return $result && $result->success && (bool)$this->payload($result);
    }

    /**
     * @param string $key
     * @param string $value
     * @param int $ttl
     * @return bool
     */
    public function setex(string $key, string $value, int $ttl): bool
    {
        $result = $this->command('str:setex', [$key, $value, $ttl]);
        return $result && $result->success && (bool)$this->payload($result);
    }

    /**
     * @param string $key
     * @param int $ttl
     * @return bool
     */
    public function expire(string $key, int $ttl): bool
    {
        $result = $this->command('str:expire', [$key, $ttl]);
        return $result && $result->success && (bool)$this->payload($result);
    }

    /**
     * @param string $key
     * @return bool
     */
    public function del(string $key): bool
    {
        $result = $this->command('str:del', [$key]);
        return $result && $result->success && (bool)$this->payload($result);
    }

    /**
     * @param string $key
     * @return bool
     */
    public function exists(string $key): bool
    {
        $result = $this->command('str:exists', [$key]);
        return $result && $result->success && (bool)$this->payload($result);
    }

    /**
     * @param string $key
     * @param int $step
     * @return int|false
     */
    public function incr(string $key, int $step = 1): int|false
    {
        $result = $this->command('str:incr', [$key, $step]);
        return $result && $result->success ? (int)$this->payload($result) : false;
    }

    /**
     * @param string $key
     * @param int $step
     * @return int|false
     */
    public function decr(string $key, int $step = 1): int|false
    {
        $result = $this->command('str:decr', [$key, $step]);
        return $result && $result->success ? (int)$this->payload($result) : false;
    }

    /**
     * 返回剩余生存时间：-2 键不存在，-1 未设置过期时间，通信失败返回 null
     * @param string $key
     * @return int|null
     */
    public function ttl(string $key): ?int
    {
        $result = $this->command('str:ttl', [$key]);
        return $result && $result->success ? (int)$this->payload($result) : null;
    }

    public function clear(): bool
    {
        $result = $this->command('str:clear');
        return $result && $result->success;
    }

    public function count(): ?int
    {
        $result = $this->command('str:count');
        return $result && $result->success ? (int)$this->payload($result) : null;
    }
}