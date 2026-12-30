<?php

declare(strict_types=1);

namespace Larmias\Task\Client;

use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Task\Exceptions\TaskException;
use Larmias\Task\Exceptions\TaskTimeoutException;
use Throwable;

use function is_array;
use function sprintf;

class SyncWait
{
    /**
     * @var array<string, ChannelInterface>
     */
    protected array $channels = [];

    public function __construct(protected CoroutineInterface $coroutine, protected ChannelFactoryInterface $factory, protected float $timeout = 10.0)
    {
    }

    public function isSupported(): bool
    {
        return $this->coroutine->isCoroutine();
    }

    public function add(string $id): void
    {
        if (! $this->coroutine->isCoroutine() || isset($this->channels[$id])) {
            return;
        }

        $this->channels[$id] = $this->factory->make(1);
    }

    public function has(string $id): bool
    {
        return isset($this->channels[$id]);
    }

    public function cancel(string $id): void
    {
        if (! isset($this->channels[$id])) {
            return;
        }

        $this->channels[$id]->close();
        unset($this->channels[$id]);
    }

    public function done(string $id, mixed $result = null): void
    {
        $this->deliver($id, ['result' => $result]);
    }

    public function fail(string $id, Throwable $e): void
    {
        $this->deliver($id, ['exception' => $e]);
    }

    /**
     * @throws Throwable
     */
    public function wait(string $id): mixed
    {
        if (! $this->coroutine->isCoroutine()) {
            throw new TaskException('Synchronous task wait requires a coroutine context');
        }

        if (! isset($this->channels[$id])) {
            throw new TaskException('Task wait channel is not registered: ' . $id);
        }

        $channel = $this->channels[$id];
        try {
            $payload = $channel->pop($this->timeout);
            if (! is_array($payload)) {
                throw new TaskTimeoutException(sprintf('Task wait timed out after %.1fs: %s', $this->timeout, $id));
            }
            if (isset($payload['exception']) && $payload['exception'] instanceof Throwable) {
                throw $payload['exception'];
            }
            return $payload['result'] ?? null;
        } finally {
            // cancel() 可能已关闭并移除该通道，close 幂等且避免读取已删除的键
            $channel->close();
            unset($this->channels[$id]);
        }
    }

    /**
     * @param array{result?: mixed, exception?: Throwable} $payload
     */
    protected function deliver(string $id, array $payload): void
    {
        if (! isset($this->channels[$id])) {
            return;
        }

        // 不阻塞事件回调：通道容量为 1，正常 push 立即成功
        $this->channels[$id]->push($payload, 0.01);
    }
}
