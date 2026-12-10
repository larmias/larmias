<?php

declare(strict_types=1);

namespace Larmias\Redis\Pool;

use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Pool\Connection as BaseConnection;
use RuntimeException;
use Throwable;
use Redis;
use RedisException;
use function array_merge;
use function strtolower;

class RedisConnection extends BaseConnection implements ConnectionInterface
{
    /**
     * @var array
     */
    protected array $config = [
        'host' => '127.0.0.1',
        'port' => 6379,
        'auth' => null,
        'db' => 0,
        'timeout' => 0.0,
        'read_timeout' => 0.0,
        'options' => [],
    ];

    /**
     * @var Redis|null
     */
    protected ?Redis $redis = null;

    /**
     * @var int
     */
    protected int $database = 0;

    protected bool $watched = false;

    // A native handle can outlive the borrower and bypass session tracking.
    protected bool $nativeHandleExposed = false;

    /**
     * @param array $config
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge($this->config, $config);
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function connect(): bool
    {
        $redis = $this->createRedis((string)$this->config['host'], (int)$this->config['port'], (float)$this->config['timeout']);
        try {
            $options = $this->config['options'] ?? [];
            $readTimeout = (float)$this->config['read_timeout'];
            if ($readTimeout !== 0.0) {
                $options += [Redis::OPT_READ_TIMEOUT => $readTimeout];
            }
            foreach ($options as $name => $value) {
                $this->assertRedisResult($redis->setOption($name, $value), $redis, 'Failed to set Redis option.');
            }

            $auth = $this->config['auth'];
            if ($auth !== null && $auth !== '') {
                $this->assertRedisResult($redis->auth($auth), $redis, 'Redis authentication failed.');
            }

            $db = (int)$this->config['db'];
            if ($db !== 0) {
                $this->assertRedisResult($redis->select($db), $redis, 'Redis database selection failed.');
            }
            if ($this->redis !== null) {
                $this->close();
            }
            $this->database = $db;
        } catch (Throwable $e) {
            // 建连成功后若初始化失败，必须关闭 socket，避免连接泄漏
            try {
                $redis->close();
            } catch (Throwable) {
            }
            throw $e;
        }

        $this->redis = $redis;
        $this->watched = false;
        $this->nativeHandleExposed = false;

        return true;
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function reset(): bool
    {
        if ($this->redis === null) {
            return false;
        }

        if ($this->redis->getMode() !== Redis::ATOMIC && !$this->redis->discard()) {
            return false;
        }
        if (($this->watched || $this->nativeHandleExposed) && !$this->redis->unwatch()) {
            return false;
        }
        $this->watched = false;

        $db = (int)$this->config['db'];
        if ($this->redis->getDbNum() !== $db && !$this->redis->select($db)) {
            return false;
        }
        $this->database = $db;
        return true;
    }

    /**
     * @return bool
     */
    public function ping(): bool
    {
        try {
            return $this->redis !== null && (bool)$this->redis->ping();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function isConnected(): bool
    {
        return isset($this->redis) && $this->redis->isConnected();
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function reconnect(): bool
    {
        if (isset($this->redis)) {
            $this->close();
        }

        $this->connect();

        return true;
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function close(): bool
    {
        if (!isset($this->redis)) {
            return true;
        }
        $redis = $this->redis;
        $this->redis = null;
        $this->watched = false;
        $this->nativeHandleExposed = false;
        return $redis->close();
    }

    public function closeIfExposed(): void
    {
        if ($this->nativeHandleExposed) {
            $this->close();
        }
    }

    /**
     * @return Redis|null 未建立连接时返回 null
     */
    public function getRaw(): ?Redis
    {
        $this->nativeHandleExposed = $this->redis !== null;
        return $this->redis;
    }

    /**
     * @return int
     */
    public function getDatabase(): int
    {
        return $this->redis?->getDbNum() ?? $this->database;
    }

    /**
     * @param int $db
     * @return void
     */
    public function setDatabase(int $db): void
    {
        if ($this->redis !== null) {
            $this->assertRedisResult($this->redis->select($db), $this->redis, 'Redis database selection failed.');
        }
        $this->database = $db;
    }

    /**
     * @return array
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @param string $host
     * @param int $port
     * @param float $timeout
     * @return Redis
     * @throws Throwable
     */
    protected function createRedis(string $host, int $port, float $timeout): Redis
    {
        $redis = new Redis();
        if (!$redis->connect($host, $port, $timeout)) {
            throw new RuntimeException('Connection connect failed.');
        }
        return $redis;
    }

    /**
     * @param mixed $result
     * @param Redis $redis
     * @param string $fallbackMessage
     * @return void
     * @throws RedisException
     */
    protected function assertRedisResult(mixed $result, Redis $redis, string $fallbackMessage): void
    {
        if ($result !== false) {
            return;
        }

        throw new RedisException($redis->getLastError() ?: $fallbackMessage);
    }

    /**
     * @param string $name
     * @param array $arguments
     * @return mixed
     * @throws Throwable
     */
    public function __call(string $name, array $arguments)
    {
        if ($this->redis === null) {
            throw new RuntimeException('Redis connection is not established.');
        }
        $result = $this->redis->{$name}(...$arguments);
        if ($result === $this->redis) {
            $this->nativeHandleExposed = true;
        }
        if (strtolower($name) === 'watch' && $result !== false) {
            $this->watched = true;
        }
        return $result;
    }
}
