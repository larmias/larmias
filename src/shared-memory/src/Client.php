<?php

declare(strict_types=1);

namespace Larmias\SharedMemory;

use Larmias\SharedMemory\Client\ClientFactory;
use Larmias\SharedMemory\Client\Contracts\ClientInterface;
use Larmias\SharedMemory\Client\Proxy\Connection;
use Larmias\SharedMemory\Message\Result;
use Throwable;

class Client implements ClientInterface
{
    /**
     * @var Connection|null
     */
    protected ?Connection $connection = null;

    /**
     * @param ClientFactory $clientFactory
     */
    public function __construct(protected ClientFactory $clientFactory)
    {
    }

    /**
     * @return Connection
     * @throws Throwable
     */
    public function getConnection(): Connection
    {
        if (!$this->connection) {
            $this->connection = $this->clientFactory->makeProxy();
        }

        return $this->connection;
    }

    /**
     * @param string $name
     * @param array $arguments
     * @return mixed
     * @throws Throwable
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->getConnection()->{$name}(...$arguments);
    }

    /**
     * @param string $password
     * @return bool
     * @throws Throwable
     */
    public function auth(string $password): bool
    {
        return (bool)$this->getConnection()->auth($password);
    }

    /**
     * @param string $name
     * @return bool
     * @throws Throwable
     */
    public function select(string $name): bool
    {
        return (bool)$this->getConnection()->select($name);
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function ping(): bool
    {
        return (bool)$this->getConnection()->ping();
    }

    /**
     * @param string $name
     * @param array $args
     * @return Result|null
     * @throws Throwable
     */
    public function command(string $name, array $args = []): ?Result
    {
        $result = $this->getConnection()->command($name, $args);
        return $result instanceof Result ? $result : null;
    }

    /**
     * @param string $name
     * @param array $args
     * @param string|null $id
     * @return bool
     * @throws Throwable
     */
    public function sendCommand(string $name, array $args = [], ?string $id = null): bool
    {
        return (bool)$this->getConnection()->sendCommand($name, $args, $id);
    }

    /**
     * @return Result|null
     * @throws Throwable
     */
    public function read(): ?Result
    {
        $result = $this->getConnection()->read();
        return $result instanceof Result ? $result : null;
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function connect(): bool
    {
        return (bool)$this->getConnection()->connect();
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function isConnected(): bool
    {
        return (bool)$this->getConnection()->isConnected();
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function close(): bool
    {
        return (bool)$this->getConnection()->close();
    }

    /**
     * @param string $key
     * @param mixed|null $default
     * @return mixed
     * @throws Throwable
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->getConnection()->get($key, $default);
    }

    /**
     * @param string $key
     * @param string $value
     * @return bool
     * @throws Throwable
     */
    public function set(string $key, string $value): bool
    {
        return (bool)$this->getConnection()->set($key, $value);
    }

    /**
     * @param string $key
     * @param string $value
     * @param int $ttl
     * @return bool
     * @throws Throwable
     */
    public function setex(string $key, string $value, int $ttl): bool
    {
        return (bool)$this->getConnection()->setex($key, $value, $ttl);
    }

    /**
     * @param string $key
     * @param int $ttl
     * @return bool
     * @throws Throwable
     */
    public function expire(string $key, int $ttl): bool
    {
        return (bool)$this->getConnection()->expire($key, $ttl);
    }

    /**
     * @param string $key
     * @return bool
     * @throws Throwable
     */
    public function del(string $key): bool
    {
        return (bool)$this->getConnection()->del($key);
    }

    /**
     * @param string $key
     * @return bool
     * @throws Throwable
     */
    public function exists(string $key): bool
    {
        return (bool)$this->getConnection()->exists($key);
    }

    /**
     * @param string $key
     * @param int $step
     * @return int|false
     * @throws Throwable
     */
    public function incr(string $key, int $step = 1): int|false
    {
        $result = $this->getConnection()->incr($key, $step);
        return $result === false ? false : (int)$result;
    }

    /**
     * @param string $key
     * @param int $step
     * @return int|false
     * @throws Throwable
     */
    public function decr(string $key, int $step = 1): int|false
    {
        $result = $this->getConnection()->decr($key, $step);
        return $result === false ? false : (int)$result;
    }

    /**
     * @param string $key
     * @return int|null
     * @throws Throwable
     */
    public function ttl(string $key): ?int
    {
        $result = $this->getConnection()->ttl($key);
        return $result === null ? null : (int)$result;
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function clear(): bool
    {
        return (bool)$this->getConnection()->clear();
    }

    /**
     * @return int|null
     * @throws Throwable
     */
    public function count(): ?int
    {
        $result = $this->getConnection()->count();
        return $result === null ? null : (int)$result;
    }

    /**
     * @param string $key
     * @param string $value
     * @return bool
     * @throws Throwable
     */
    public function enqueue(string $key, string $value): bool
    {
        return (bool)$this->getConnection()->enqueue($key, $value);
    }

    /**
     * @param string $key
     * @return string|null
     * @throws Throwable
     */
    public function dequeue(string $key): ?string
    {
        $result = $this->getConnection()->dequeue($key);
        return $result === null ? null : (string)$result;
    }

    /**
     * @param string $key
     * @return bool
     * @throws Throwable
     */
    public function qeIsEmpty(string $key): bool
    {
        return (bool)$this->getConnection()->qeIsEmpty($key);
    }

    /**
     * @param string $key
     * @return int
     * @throws Throwable
     */
    public function qeCount(string $key): int
    {
        return (int)$this->getConnection()->qeCount($key);
    }

    /**
     * @param string $key
     * @param int $ttl
     * @return bool
     * @throws Throwable
     */
    public function qeExpire(string $key, int $ttl): bool
    {
        return (bool)$this->getConnection()->qeExpire($key, $ttl);
    }

    /**
     * @param string $key
     * @return int|null
     * @throws Throwable
     */
    public function qeTtl(string $key): ?int
    {
        $result = $this->getConnection()->qeTtl($key);
        return $result === null ? null : (int)$result;
    }

    /**
     * @param string $token
     * @return bool
     * @throws Throwable
     */
    public function ack(string $token): bool
    {
        return (bool)$this->getConnection()->ack($token);
    }

    /**
     * @param string $token
     * @return bool
     * @throws Throwable
     */
    public function nack(string $token): bool
    {
        return (bool)$this->getConnection()->nack($token);
    }

    /**
     * @param string $key
     * @return array
     * @throws Throwable
     */
    public function failed(string $key): array
    {
        return (array)$this->getConnection()->failed($key);
    }

    /**
     * @param string $key
     * @return bool
     * @throws Throwable
     */
    public function clearFailed(string $key): bool
    {
        return (bool)$this->getConnection()->clearFailed($key);
    }

    /**
     * @param string|array $channels
     * @param string $message
     * @return bool
     * @throws Throwable
     */
    public function publish(string|array $channels, string $message): bool
    {
        return (bool)$this->getConnection()->publish($channels, $message);
    }

    /**
     * @param string $channel
     * @param int $ttl
     * @return bool
     * @throws Throwable
     */
    public function channelExpire(string $channel, int $ttl): bool
    {
        return (bool)$this->getConnection()->channelExpire($channel, $ttl);
    }

    /**
     * @param string $channel
     * @return int|null
     * @throws Throwable
     */
    public function channelTtl(string $channel): ?int
    {
        $result = $this->getConnection()->channelTtl($channel);
        return $result === null ? null : (int)$result;
    }
}
