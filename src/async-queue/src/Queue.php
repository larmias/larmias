<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue;

use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\AsyncQueue\Exceptions\QueueException;
use Larmias\AsyncQueue\Message\Message;
use Larmias\Contracts\AfterCommitInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\AsyncQueue\Contracts\MessageInterface;
use function is_array;
use function is_null;
use function sprintf;
use function Larmias\Support\throw_unless;

class Queue implements QueueInterface
{
    /** @var array<string, QueueDriverInterface> */
    protected array $drivers = [];

    /**
     * @param ContainerInterface $container
     * @param ConfigInterface $config
     */
    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
    }

    /**
     * @param string $handler
     * @param array<array-key, mixed> $data
     * @param int $delay
     * @param string|null $queue
     * @param int $maxAttempts 最大尝试次数，0 表示不重试，处理失败直接进入 failed 队列
     * @param bool $afterCommit 是否在当前数据库事务提交后再入队
     * @return MessageInterface
     */
    public function push(string $handler, array $data = [], int $delay = 0, ?string $queue = null, int $maxAttempts = 0, bool $afterCommit = false): MessageInterface
    {
        $message = new Message($handler, $data, queue: $queue, maxAttempts: $maxAttempts);
        $driver = $this->driver();

        if ($afterCommit && $this->container->has(AfterCommitInterface::class)) {
            $afterCommitManager = $this->container->get(AfterCommitInterface::class);
            throw_unless($afterCommitManager instanceof AfterCommitInterface, QueueException::class, sprintf('After-commit service must implement %s.', AfterCommitInterface::class));

            if ($afterCommitManager->afterCommit(static function () use ($driver, $message, $delay): void {
                $driver->push($message, $delay);
            })) {
                return $message;
            }
        }

        return $driver->push($message, $delay);
    }

    /**
     * @param string|null $name
     * @return QueueDriverInterface
     */
    public function driver(?string $name = null): QueueDriverInterface
    {
        $name = $name ?: $this->getConfig('default');
        if (isset($this->drivers[$name])) {
            return $this->drivers[$name];
        }
        $config = $this->getConfig('queues.' . $name);
        throw_unless(is_array($config) && !empty($config['driver']), QueueException::class, sprintf('Queue [%s] is not configured.', (string)$name));
        $store = $this->container->make($config['driver'], ['config' => $config], true);
        throw_unless($store instanceof QueueDriverInterface, QueueException::class, sprintf('Queue driver [%s] must implement %s.', (string)$config['driver'], QueueDriverInterface::class));
        return $this->drivers[$name] = $store;
    }

    /**
     * 获取配置.
     * @param string|null $name
     * @param mixed $default
     * @return mixed
     */
    public function getConfig(?string $name = null, mixed $default = null): mixed
    {
        if (is_null($name)) {
            return $this->config->get('async_queue');
        }
        return $this->config->get('async_queue.' . $name, $default);
    }
}
