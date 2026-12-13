<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Store;

use Larmias\SharedMemory\Contracts\QueueInterface;
use Larmias\SharedMemory\Exceptions\ServerException;
use SplQueue;
use function array_keys;
use function array_shift;
use function array_values;
use function bin2hex;
use function count;
use function max;
use function md5;
use function random_bytes;
use function sprintf;
use function time;

class Queue implements QueueInterface
{
    /**
     * 最大队列数量
     * @var int
     */
    public const MAX_QUEUES = 10000;

    /**
     * 单个队列最大长度
     * @var int
     */
    public const MAX_ITEMS = 100000;

    /**
     * 最大投递尝试次数
     * @var int
     */
    public const MAX_ATTEMPTS = QueueInterface::MAX_ATTEMPTS;

    /**
     * 未确认消息的重投超时时间（秒）
     * @var int
     */
    public const RETRY_TIMEOUT = 60;

    /**
     * @var SplQueue[]
     */
    protected array $map = [];

    /**
     * @var array
     */
    protected array $consumer = [];

    /**
     * @var array
     */
    protected array $watcher = [];

    /**
     * @var array<string, int>
     */
    protected array $expire = [];

    /**
     * token => ['key' => string, 'data' => string, 'time' => int]
     * @var array
     */
    protected array $inFlight = [];

    /**
     * key => [hash => attempts]
     * @var array
     */
    protected array $attempt = [];

    /**
     * key => string[]
     * @var array
     */
    protected array $failed = [];

    /**
     * @param string $key
     * @param string $data
     * @return bool
     */
    public function enqueue(string $key, string $data): bool
    {
        $this->checkExpired($key);
        $queue = $this->getQueue($key);
        if ($queue->count() >= self::MAX_ITEMS) {
            throw new ServerException(sprintf('Queue is full, max items: %d', self::MAX_ITEMS));
        }
        $queue->enqueue($data);

        return true;
    }

    /**
     * @param string $key
     * @return string|null
     */
    public function dequeue(string $key): ?string
    {
        $this->checkExpired($key);
        if (!isset($this->map[$key]) || $this->map[$key]->isEmpty()) {
            return null;
        }
        return $this->map[$key]->dequeue();
    }

    /**
     * @param string $key
     * @return bool
     */
    public function isEmpty(string $key): bool
    {
        $this->checkExpired($key);
        return !isset($this->map[$key]) || $this->map[$key]->isEmpty();
    }

    /**
     * @param string $key
     * @return int
     */
    public function count(string $key): int
    {
        $this->checkExpired($key);
        return isset($this->map[$key]) ? $this->map[$key]->count() : 0;
    }

    /**
     * @param string $key
     * @param int $ttl
     * @return bool
     */
    public function expire(string $key, int $ttl): bool
    {
        $this->checkExpired($key);
        if (!$this->keyExists($key)) {
            return false;
        }

        if ($ttl <= 0) {
            $this->deleteKey($key);
            return true;
        }

        $this->expire[$key] = time() + $ttl;
        return true;
    }

    /**
     * @param string $key
     * @return int
     */
    public function ttl(string $key): int
    {
        $this->checkExpired($key);
        if (!$this->keyExists($key)) {
            return -2;
        }
        if (!isset($this->expire[$key])) {
            return -1;
        }

        return max(0, $this->expire[$key] - time());
    }

    /**
     * @return void
     */
    public function purgeExpired(): void
    {
        foreach (array_keys($this->expire) as $key) {
            $this->checkExpired($key);
        }
    }

    /**
     * @param int $id
     * @param string $key
     * @return bool
     */
    public function addWatch(int $id, string $key): bool
    {
        if ($this->hasWatch($id, $key)) {
            return false;
        }

        $this->watcher[$id][$key] = 1;

        return true;
    }

    /**
     * @param int $id
     * @param string|null $key
     * @return bool
     */
    public function hasWatch(int $id, ?string $key = null): bool
    {
        if ($key === null) {
            return !empty($this->watcher[$id]);
        }

        return isset($this->watcher[$id][$key]);
    }

    /**
     * 删除监听
     * @param int $id
     * @return bool
     */
    public function unWatch(int $id): bool
    {
        if (!$this->hasWatch($id)) {
            return false;
        }

        $keys = array_keys($this->watcher[$id]);
        foreach ($keys as $key) {
            $this->delConsumer($key, $id);
        }

        unset($this->watcher[$id]);

        return true;
    }

    /**
     * 添加消费者
     * @param string $key
     * @param int $id
     * @return bool
     */
    public function addConsumer(string $key, int $id): bool
    {
        $this->checkExpired($key);
        if ($this->hasConsumer($key, $id)) {
            return true;
        }

        $this->consumer[$key][$id] = 1;
        $this->addWatch($id, $key);

        return true;
    }

    /**
     * 删除消费者
     * @param string $key
     * @param int|null $id
     * @return bool
     */
    public function delConsumer(string $key, ?int $id = null): bool
    {
        if (!$this->hasConsumer($key, $id)) {
            return false;
        }

        if ($id === null) {
            unset($this->consumer[$key]);
            $this->removeWatchers($key);
        } else {
            unset($this->consumer[$key][$id], $this->watcher[$id][$key]);
        }

        return true;
    }

    /**
     * 是否存在该消费者
     * @param string $key
     * @param int|null $id
     * @return bool
     */
    public function hasConsumer(string $key, ?int $id = null): bool
    {
        $this->checkExpired($key);
        if (empty($this->consumer[$key])) {
            return false;
        }

        return $id === null || isset($this->consumer[$key][$id]);
    }

    /**
     * 消费者调度
     * @param string $key
     * @return int|false
     */
    public function dispatchConsumer(string $key): int|false
    {
        $this->checkExpired($key);
        if (empty($this->consumer[$key])) {
            return false;
        }

        $id = key($this->consumer[$key]);
        unset($this->consumer[$key][$id]);
        $this->addConsumer($key, $id);
        return $id;
    }

    /**
     * @param string $key
     * @param string $data
     * @return string
     */
    public function addInFlight(string $key, string $data): string
    {
        $token = bin2hex(random_bytes(8));
        $this->inFlight[$token] = [
            'key' => $key,
            'data' => $data,
            'time' => time(),
        ];

        return $token;
    }

    /**
     * @param string $token
     * @return bool
     */
    public function ack(string $token): bool
    {
        $item = $this->inFlight[$token] ?? null;
        if ($item === null) {
            return false;
        }

        unset($this->inFlight[$token], $this->attempt[$item['key']][md5($item['data'])]);

        return true;
    }

    /**
     * @param string $token
     * @return string|null
     */
    public function nack(string $token): ?string
    {
        $item = $this->inFlight[$token] ?? null;
        if ($item === null) {
            return null;
        }

        unset($this->inFlight[$token]);
        $this->getQueue($item['key'])->enqueue($item['data']);

        return $item['key'];
    }

    /**
     * @param string $token
     * @return bool
     */
    public function dropInFlight(string $token): bool
    {
        if (!isset($this->inFlight[$token])) {
            return false;
        }

        unset($this->inFlight[$token]);

        return true;
    }

    /**
     * @return array
     */
    public function recoverExpired(): array
    {
        $keys = [];
        $now = time();
        foreach ($this->inFlight as $token => $item) {
            if ($item['time'] + self::RETRY_TIMEOUT > $now) {
                continue;
            }

            unset($this->inFlight[$token]);
            $key = $item['key'];
            $attempts = $this->attempt[$key][md5($item['data'])] ?? 0;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->fail($key, $item['data']);
                continue;
            }

            $this->getQueue($key)->enqueue($item['data']);
            $keys[$key] = $key;
        }

        return array_values($keys);
    }

    /**
     * @return array
     */
    public function requeueAllInFlight(): array
    {
        $keys = [];
        foreach ($this->inFlight as $token => $item) {
            unset($this->inFlight[$token]);
            $key = $item['key'];
            $this->getQueue($key)->enqueue($item['data']);
            unset($this->attempt[$key][md5($item['data'])]);
            $keys[$key] = $key;
        }

        return array_values($keys);
    }

    /**
     * @param string $key
     * @param string $data
     * @return int
     */
    public function addAttempt(string $key, string $data): int
    {
        $hash = md5($data);
        return $this->attempt[$key][$hash] = ($this->attempt[$key][$hash] ?? 0) + 1;
    }

    /**
     * @param string $key
     * @param string $data
     * @return void
     */
    public function fail(string $key, string $data): void
    {
        $this->failed[$key] ??= [];
        if (count($this->failed[$key]) >= self::MAX_ITEMS) {
            array_shift($this->failed[$key]);
        }
        $this->failed[$key][] = $data;
        unset($this->attempt[$key][md5($data)]);
    }

    /**
     * @param string $key
     * @return array
     */
    public function failed(string $key): array
    {
        $this->checkExpired($key);
        return $this->failed[$key] ?? [];
    }

    /**
     * @param string $key
     * @return bool
     */
    public function clearFailed(string $key): bool
    {
        unset($this->failed[$key]);
        return true;
    }

    /**
     * @param string $key
     * @return bool
     */
    protected function keyExists(string $key): bool
    {
        return isset($this->map[$key]) || !empty($this->consumer[$key]);
    }

    /**
     * @param string $key
     * @return void
     */
    protected function checkExpired(string $key): void
    {
        if (isset($this->expire[$key]) && $this->expire[$key] <= time()) {
            $this->deleteKey($key);
        }
    }

    /**
     * @param string $key
     * @return void
     */
    protected function deleteKey(string $key): void
    {
        unset($this->map[$key], $this->consumer[$key], $this->expire[$key], $this->attempt[$key], $this->failed[$key]);
        foreach ($this->inFlight as $token => $item) {
            if ($item['key'] === $key) {
                unset($this->inFlight[$token]);
            }
        }
        $this->removeWatchers($key);
    }

    /**
     * @param string $key
     * @return void
     */
    protected function removeWatchers(string $key): void
    {
        foreach ($this->watcher as $id => $keys) {
            unset($this->watcher[$id][$key]);
            if (empty($this->watcher[$id])) {
                unset($this->watcher[$id]);
            }
        }
    }

    /**
     * @param string $key
     * @return SplQueue
     */
    protected function getQueue(string $key): SplQueue
    {
        if (!isset($this->map[$key])) {
            if (count($this->map) >= self::MAX_QUEUES) {
                throw new ServerException(sprintf('Queue store is full, max queues: %d', self::MAX_QUEUES));
            }
            $this->map[$key] = new SplQueue();
        }

        return $this->map[$key];
    }
}
