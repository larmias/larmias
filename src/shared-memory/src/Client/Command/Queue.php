<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Client\Command;

use Larmias\SharedMemory\Client\Connection;
use Throwable;
use function array_values;
use function is_array;

/**
 * @mixin Connection
 */
trait Queue
{
    /**
     * @param string $key
     * @param string $value
     * @return bool
     * @throws Throwable
     */
    public function enqueue(string $key, string $value): bool
    {
        $result = $this->command('queue:enqueue', [$key, $value]);
        return $result && $result->success;
    }

    /**
     * @param string $key
     * @return string|null
     * @throws Throwable
     */
    public function dequeue(string $key): ?string
    {
        $result = $this->command('queue:dequeue', [$key]);
        $data = $result && $result->success ? $this->payload($result) : null;
        return $data === null ? null : (string)$data;
    }

    /**
     * @param string $key
     * @return bool
     * @throws Throwable
     */
    public function qeIsEmpty(string $key): bool
    {
        $result = $this->command('queue:isEmpty', [$key]);
        return $result && $result->success ? (bool)$this->payload($result) : true;
    }

    /**
     * @param string $key
     * @return int
     * @throws Throwable
     */
    public function qeCount(string $key): int
    {
        $result = $this->command('queue:count', [$key]);
        return $result && $result->success ? (int)$this->payload($result) : 0;
    }

    /**
     * @param string $key
     * @param int $ttl
     * @return bool
     * @throws Throwable
     */
    public function qeExpire(string $key, int $ttl): bool
    {
        $result = $this->command('queue:expire', [$key, $ttl]);
        return $result && $result->success && (bool)$this->payload($result);
    }

    /**
     * @param string $key
     * @return int|null
     * @throws Throwable
     */
    public function qeTtl(string $key): ?int
    {
        $result = $this->command('queue:ttl', [$key]);
        return $result && $result->success ? (int)$this->payload($result) : null;
    }

    /**
     * @param string $token
     * @return bool
     * @throws Throwable
     */
    public function ack(string $token): bool
    {
        $result = $this->command('queue:ack', [$token]);
        return $result && $result->success && (bool)$this->payload($result);
    }

    /**
     * @param string $token
     * @return bool
     * @throws Throwable
     */
    public function nack(string $token): bool
    {
        $result = $this->command('queue:nack', [$token]);
        return $result && $result->success && (bool)$this->payload($result);
    }

    /**
     * @param string $key
     * @return array
     * @throws Throwable
     */
    public function failed(string $key): array
    {
        $result = $this->command('queue:failed', [$key]);
        if (!$result || !$result->success) {
            return [];
        }

        $data = $this->payload($result);
        return is_array($data) ? array_values($data) : [];
    }

    /**
     * @param string $key
     * @return bool
     * @throws Throwable
     */
    public function clearFailed(string $key): bool
    {
        $result = $this->command('queue:clearFailed', [$key]);
        return $result && $result->success && (bool)$this->payload($result);
    }
}