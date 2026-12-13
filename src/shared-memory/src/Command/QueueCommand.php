<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Command;

use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\SharedMemory\ConnectionManager;
use Larmias\SharedMemory\Contracts\QueueInterface;
use Larmias\SharedMemory\Message\Result;
use Larmias\SharedMemory\StoreManager;
use SplQueue;
use Throwable;
use function call_user_func_array;

class QueueCommand extends Command
{
    /**
     * @var string[]
     */
    protected array $actions = [
        'enqueue', 'dequeue', 'isEmpty', 'count', 'addConsumer', 'delConsumer', 'hasConsumer',
        'expire', 'ttl', 'ack', 'nack', 'failed', 'clearFailed',
    ];

    /**
     * @var QueueInterface
     */
    protected QueueInterface $queue;

    /**
     * @return void
     * @throws Throwable
     */
    public function initialize(): void
    {
        $this->queue = StoreManager::queue();
    }

    /**
     * @param string $key
     * @param string $data
     * @return bool
     */
    public function enqueue(string $key, string $data): bool
    {
        $res = $this->queue->enqueue($key, $data);
        $this->dispatch($key);
        return $res;
    }

    /**
     * 添加消费者
     * @param string $key
     * @return array
     * @throws Throwable
     */
    public function addConsumer(string $key): array
    {
        $result = $this->queue->addConsumer($key, $this->getConnection()->getId());
        $this->dispatch($key);
        return [
            'type' => __FUNCTION__,
            'data' => $result,
        ];
    }

    /**
     * 删除消费者
     * @param string $key
     * @return array
     * @throws Throwable
     */
    public function delConsumer(string $key): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->queue->delConsumer($key, $this->getConnection()->getId()),
        ];
    }

    /**
     * 消费者是否存在
     * @param string $key
     * @return array
     * @throws Throwable
     */
    public function hasConsumer(string $key): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->queue->hasConsumer($key, $this->getConnection()->getId()),
        ];
    }

    /**
     * @param string $key
     * @param int $ttl
     * @return array
     */
    public function expire(string $key, int $ttl): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->queue->expire($key, $ttl),
        ];
    }

    /**
     * @param string $key
     * @return array
     */
    public function ttl(string $key): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->queue->ttl($key),
        ];
    }

    /**
     * @param string $token
     * @return array
     */
    public function ack(string $token): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->queue->ack($token),
        ];
    }

    /**
     * @param string $token
     * @return array
     */
    public function nack(string $token): array
    {
        $key = $this->queue->nack($token);
        if ($key !== null) {
            $this->dispatch($key);
        }
        return [
            'type' => __FUNCTION__,
            'data' => $key !== null,
        ];
    }

    /**
     * @param string $key
     * @return array
     */
    public function failed(string $key): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->queue->failed($key),
        ];
    }

    /**
     * @param string $key
     * @return array
     */
    public function clearFailed(string $key): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->queue->clearFailed($key),
        ];
    }

    /**
     * @param string $name
     * @param array $args
     * @return mixed
     * @throws Throwable
     */
    public function __call(string $name, array $args): mixed
    {
        return call_user_func_array([$this->queue, $name], $args);
    }

    /**
     * @param ConnectionInterface $connection
     * @return void
     * @throws Throwable
     */
    public static function onClose(ConnectionInterface $connection): void
    {
        StoreManager::queue()->unWatch($connection->getId());
    }

    /**
     * 清理过期队列、重投超时消息并继续派发
     * @param WorkerInterface $worker
     * @return void
     */
    public static function onTick(WorkerInterface $worker): void
    {
        foreach (StoreManager::getStores('queue') as $queue) {
            if (!$queue instanceof QueueInterface) {
                continue;
            }
            foreach ($queue->recoverExpired() as $key) {
                self::dispatchQueue($queue, $key);
            }
            $queue->purgeExpired();
        }
    }

    /**
     * @param string $key
     * @return void
     */
    protected function dispatch(string $key): void
    {
        self::dispatchQueue($this->queue, $key);
    }

    /**
     * @param QueueInterface $queue
     * @param string $key
     * @return void
     */
    protected static function dispatchQueue(QueueInterface $queue, string $key): void
    {
        $failQueue = new SplQueue();
        while ($queue->hasConsumer($key) && !$queue->isEmpty($key)) {
            $item = $queue->dequeue($key);
            if ($item === null) {
                break;
            }

            if ($queue->addAttempt($key, $item) > QueueInterface::MAX_ATTEMPTS) {
                $queue->fail($key, $item);
                continue;
            }

            $consumer = $queue->dispatchConsumer($key);
            $connection = $consumer === false ? null : ConnectionManager::get($consumer);
            $sent = false;
            $token = null;
            if ($connection) {
                $token = $queue->addInFlight($key, $item);
                try {
                    $sent = $connection->send(Result::build([
                        'type' => 'consume',
                        'queue' => $key,
                        'data' => $item,
                        'token' => $token,
                    ])) !== false;
                } catch (Throwable) {
                    $sent = false;
                }
            }
            if (!$sent) {
                if ($token !== null) {
                    $queue->dropInFlight($token);
                }
                $failQueue->enqueue($item);
            }
        }

        while (!$failQueue->isEmpty()) {
            $queue->enqueue($key, (string)$failQueue->dequeue());
        }
    }
}
