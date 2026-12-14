<?php

declare(strict_types=1);

namespace Larmias\Coroutine\Concurrent;

use Larmias\Contracts\Concurrent\ConcurrentInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Contracts\Coroutine\CoroutineCallableInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\LoggerInterface;
use Larmias\Coroutine\ChannelFactory;
use Larmias\Coroutine\Coroutine;
use Throwable;

use function Larmias\Support\format_exception;
use function max;

class Concurrent implements ConcurrentInterface
{
    protected ?ChannelInterface $channel = null;

    protected int $running = 0;

    public function __construct(
        protected int $limit = 0,
        protected ?LoggerInterface $logger = null,
        protected ?ChannelFactoryInterface $factory = null,
        protected ?CoroutineInterface $coroutine = null,
    ) {
        $this->limit = max(0, $this->limit);
    }

    public function create(callable $callable): void
    {
        $channel = $this->throttleChannel();
        if ($channel !== null && ! $channel->push(true)) {
            // 降级环境（非阻塞通道）达到并发上限时不能静默丢任务
            $this->logger?->error('Concurrent task dropped: concurrency limit channel is full');
            return;
        }

        $started = false;
        ++$this->running;
        try {
            $this->createCoroutine(function () use ($callable, $channel, &$started): void {
                $started = true;
                try {
                    $callable();
                } catch (Throwable $e) {
                    $this->logger?->error(format_exception($e));
                } finally {
                    --$this->running;
                    $channel?->pop();
                }
            })->getId();
        } catch (Throwable $e) {
            // 协程已启动时由 finally 释放，避免二次扣减
            if (! $started) {
                --$this->running;
                $channel?->pop();
            }
            throw $e;
        }
    }

    public function limit(): int
    {
        return $this->limit;
    }

    public function length(): int
    {
        if ($this->limit <= 0) {
            return $this->running;
        }

        return $this->channel?->length() ?? 0;
    }

    public function getChannel(): ChannelInterface
    {
        return $this->channel ??= ($this->factory !== null
            ? $this->factory->make(max(1, $this->limit))
            : ChannelFactory::make(max(1, $this->limit)));
    }

    private function throttleChannel(): ?ChannelInterface
    {
        return $this->limit > 0 ? $this->getChannel() : null;
    }

    private function createCoroutine(callable $callable): CoroutineCallableInterface
    {
        return $this->coroutine !== null ? $this->coroutine->create($callable) : Coroutine::create($callable);
    }
}
