<?php

declare(strict_types=1);

namespace Larmias\Redis\Pool;

use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Pool\Connection as BaseConnection;
use Redis;
use RedisException;
use RuntimeException;
use Throwable;

use function array_merge;
use function in_array;
use function strtolower;

class RedisConnection extends BaseConnection implements ConnectionInterface
{
    /**
     * @var array<string, mixed>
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

    protected ?Redis $redis = null;

    protected int $database = 0;

    protected bool $watched = false;

    // A native handle can outlive the borrower and bypass session tracking.
    protected bool $nativeHandleExposed = false;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge($this->config, $config);
    }

    /**
     * @param array<int, mixed> $arguments
     * @throws Throwable
     */
    public function __call(string $name, array $arguments): mixed
    {
        if ($this->redis === null) {
            throw new RuntimeException('Redis connection is not established.');
        }
        $command = strtolower($name);
        $inTransaction = $this->redis->getMode() !== Redis::ATOMIC;
        if (in_array($command, ['subscribe', 'psubscribe', 'ssubscribe'], true)) {
            // 订阅回调会拿到原生对象，调用方可能留存：归还时必须关闭连接
            $this->nativeHandleExposed = true;
        }
        $result = $this->redis->{$name}(...$arguments);
        if ($result === $this->redis && $this->redis->getMode() === Redis::ATOMIC) {
            // 仅在非事务状态下返回原生对象才视为句柄暴露：MULTI/PIPELINE 中（含 multi()、pipeline()
            // 本身）返回 phpredis 自身只是链式调用约定，事务状态由 getMode() 跟踪、reset() 清理。
            $this->nativeHandleExposed = true;
        }
        if ($command === 'watch' && $result !== false) {
            $this->watched = true;
        } elseif ($command === 'select' && $result !== false) {
            $this->database = (int) $arguments[0];
        } elseif ($command === 'unwatch' && $result !== false) {
            $this->watched = false;
        } elseif (in_array($command, ['exec', 'discard'], true) && $inTransaction) {
            // 事务内的 EXEC / DISCARD 执行完毕（含被 WATCH 打断而返回 false 的情况），服务端已清掉全部 WATCH
            $this->watched = false;
        }
        return $result;
    }

    /**
     * @throws Throwable
     */
    public function connect(): bool
    {
        $redis = $this->createRedis((string) $this->config['host'], (int) $this->config['port'], (float) $this->config['timeout']);
        try {
            $options = $this->config['options'] ?? [];
            $readTimeout = (float) $this->config['read_timeout'];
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

            $db = (int) $this->config['db'];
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
     * @throws Throwable
     */
    public function reset(): bool
    {
        if ($this->redis === null) {
            return false;
        }

        if ($this->redis->getMode() !== Redis::ATOMIC && ! $this->redis->discard()) {
            return false;
        }
        if (($this->watched || $this->nativeHandleExposed) && ! $this->redis->unwatch()) {
            return false;
        }
        $this->watched = false;

        $db = (int) $this->config['db'];
        if ($this->redis->getDbNum() !== $db && ! $this->redis->select($db)) {
            return false;
        }
        $this->database = $db;
        return true;
    }

    public function ping(): bool
    {
        try {
            return $this->redis !== null && (bool) $this->redis->ping();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @throws Throwable
     */
    public function isConnected(): bool
    {
        return isset($this->redis) && $this->redis->isConnected();
    }

    /**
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
     * @throws Throwable
     */
    public function close(): bool
    {
        if (! isset($this->redis)) {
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
     * @return null|Redis 未建立连接时返回 null
     */
    public function getRaw(): ?Redis
    {
        $this->nativeHandleExposed = $this->redis !== null;
        return $this->redis;
    }

    /**
     * 会话是否已收尾：不在事务/管道中、没有 WATCH、库号与配置一致，且没有向调用方交出原生句柄。
     */
    public function isSessionClosed(): bool
    {
        if ($this->redis === null || $this->nativeHandleExposed) {
            return false;
        }
        return $this->redis->getMode() === Redis::ATOMIC
            && ! $this->watched
            && $this->redis->getDbNum() === (int) $this->config['db'];
    }

    public function getDatabase(): int
    {
        return $this->redis?->getDbNum() ?? $this->database;
    }

    public function setDatabase(int $db): void
    {
        if ($this->redis !== null) {
            $this->assertRedisResult($this->redis->select($db), $this->redis, 'Redis database selection failed.');
        }
        $this->database = $db;
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @throws Throwable
     */
    protected function createRedis(string $host, int $port, float $timeout): Redis
    {
        $redis = new Redis();
        if (! $redis->connect($host, $port, $timeout)) {
            throw new RuntimeException('Connection connect failed.');
        }
        return $redis;
    }

    /**
     * @throws RedisException
     */
    protected function assertRedisResult(mixed $result, Redis $redis, string $fallbackMessage): void
    {
        if ($result !== false) {
            return;
        }

        throw new RedisException($redis->getLastError() ?: $fallbackMessage);
    }
}
