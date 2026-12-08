<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Stub;

use Larmias\AsyncQueue\Contracts\MessageInterface;
use Larmias\AsyncQueue\Contracts\QueueInfoInterface;
use Larmias\AsyncQueue\Driver\QueueDriver;
use Larmias\AsyncQueue\Message\QueueInfo;

/**
 * 内存队列驱动，用于测试 QueueDriver 的通用消费/重试/失败逻辑。
 */
class MemoryQueueDriver extends QueueDriver
{
    /**
     * @var MessageInterface[]
     */
    public array $messages = [];

    /**
     * @var MessageInterface[]
     */
    public array $acked = [];

    /**
     * @var MessageInterface[]
     */
    public array $failed = [];

    /**
     * @var MessageInterface[]
     */
    public array $deleted = [];

    protected array $config = [
        'name' => 'default',
        'prefix' => 'test:',
        'timeout' => 1,
        'timespan' => 0,
    ];

    public function push(MessageInterface $message, int $delay = 0): MessageInterface
    {
        $message->setAttempts($message->getAttempts() + 1);
        $this->messages[] = $message;
        return $message;
    }

    public function pop(float $timeout = 0, ?string $queue = null): ?MessageInterface
    {
        return array_shift($this->messages);
    }

    public function ack(MessageInterface $message): bool
    {
        $this->acked[] = $message;
        return true;
    }

    public function fail(MessageInterface $message): bool
    {
        $this->failed[] = $message;
        return true;
    }

    public function delete(MessageInterface $message): bool
    {
        $this->deleted[] = $message;
        return true;
    }

    public function flush(?string $queue = null, ?string $type = null): bool
    {
        return true;
    }

    public function info(?string $queue = null): QueueInfoInterface
    {
        return new QueueInfo();
    }

    public function reloadFailMessage(?string $queue = null): int
    {
        return 0;
    }

    public function reloadTimeoutMessage(?string $queue = null): int
    {
        return 0;
    }
}
