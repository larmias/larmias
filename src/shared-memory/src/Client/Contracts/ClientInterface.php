<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Client\Contracts;

use Larmias\SharedMemory\Message\Result;

interface ClientInterface
{
    /**
     * @param string $password
     * @return bool
     */
    public function auth(string $password): bool;

    /**
     * @param string $name
     * @return bool
     */
    public function select(string $name): bool;

    /**
     * @return bool
     */
    public function ping(): bool;

    /**
     * @param string $name
     * @param array $args
     * @return Result|null
     */
    public function command(string $name, array $args = []): ?Result;

    /**
     * @param string $name
     * @param array $args
     * @param string|null $id
     * @return bool
     */
    public function sendCommand(string $name, array $args = [], ?string $id = null): bool;

    /**
     * @return Result|null
     */
    public function read(): ?Result;

    /**
     * @return bool
     */
    public function connect(): bool;

    /**
     * @return bool
     */
    public function isConnected(): bool;

    /**
     * @return bool
     */
    public function close(): bool;

    /**
     * @param string $key
     * @param mixed|null $default
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * @param string $key
     * @param string $value
     * @return bool
     */
    public function set(string $key, string $value): bool;

    /**
     * @param string $key
     * @param string $value
     * @param int $ttl
     * @return bool
     */
    public function setex(string $key, string $value, int $ttl): bool;

    /**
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
     * @return int|false
     */
    public function incr(string $key, int $step = 1): int|false;

    /**
     * @param string $key
     * @param int $step
     * @return int|false
     */
    public function decr(string $key, int $step = 1): int|false;

    /**
     * @param string $key
     * @return int|null
     */
    public function ttl(string $key): ?int;

    /**
     * @return bool
     */
    public function clear(): bool;

    /**
     * @return int|null
     */
    public function count(): ?int;

    /**
     * @param string $key
     * @param string $value
     * @return bool
     */
    public function enqueue(string $key, string $value): bool;

    /**
     * @param string $key
     * @return string|null
     */
    public function dequeue(string $key): ?string;

    /**
     * @param string $key
     * @return bool
     */
    public function qeIsEmpty(string $key): bool;

    /**
     * @param string $key
     * @return int
     */
    public function qeCount(string $key): int;

    /**
     * @param string $key
     * @param int $ttl
     * @return bool
     */
    public function qeExpire(string $key, int $ttl): bool;

    /**
     * @param string $key
     * @return int|null
     */
    public function qeTtl(string $key): ?int;

    /**
     * @param string $token
     * @return bool
     */
    public function ack(string $token): bool;

    /**
     * @param string $token
     * @return bool
     */
    public function nack(string $token): bool;

    /**
     * @param string $key
     * @return array
     */
    public function failed(string $key): array;

    /**
     * @param string $key
     * @return bool
     */
    public function clearFailed(string $key): bool;

    /**
     * @param string|array $channels
     * @param string $message
     * @return bool
     */
    public function publish(string|array $channels, string $message): bool;

    /**
     * @param string $channel
     * @param int $ttl
     * @return bool
     */
    public function channelExpire(string $channel, int $ttl): bool;

    /**
     * @param string $channel
     * @return int|null
     */
    public function channelTtl(string $channel): ?int;
}