<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Stub;

use Larmias\AsyncQueue\Contracts\MessageInterface;
use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueInfoInterface;
use Larmias\AsyncQueue\Message\QueueInfo;

/**
 * 仅记录 push 调用的驱动，用于测试 Queue 门面。
 */
class StubQueueDriver implements QueueDriverInterface
{
    /**
     * @var array<int, array{message: MessageInterface, delay: int}>
     */
    public array $pushed = [];

    public function push(MessageInterface $message, int $delay = 0): MessageInterface
    {
        $this->pushed[] = ['message' => $message, 'delay' => $delay];
        return $message;
    }

    public function pop(float $timeout = 0, ?string $queue = null): ?MessageInterface
    {
        return null;
    }

    public function ack(MessageInterface $message): bool
    {
        return true;
    }

    public function fail(MessageInterface $message): bool
    {
        return true;
    }

    public function retry(MessageInterface $message, int $delay = 0): ?MessageInterface
    {
        return $message;
    }

    public function delete(MessageInterface $message): bool
    {
        return true;
    }

    public function consumer(?string $queue = null, ?float $waitTime = null): void
    {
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

    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        return $default;
    }
}
