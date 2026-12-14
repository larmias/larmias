<?php

declare(strict_types=1);

namespace Larmias\Coroutine\Concurrent;

use Larmias\Contracts\Concurrent\ParallelExecutionException;
use Larmias\Contracts\Concurrent\ParallelInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Contracts\Coroutine\CoroutineCallableInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Coroutine\ChannelFactory;
use Larmias\Coroutine\Coroutine;
use Larmias\Coroutine\Sync\WaitGroup;
use Throwable;

use function count;
use function sprintf;

use const PHP_EOL;

class Parallel implements ParallelInterface
{
    /**
     * @var array<int|string, callable>
     */
    protected array $callbacks = [];

    protected ?ChannelInterface $concurrentChannel = null;

    /**
     * @var array<int|string, mixed>
     */
    protected array $results = [];

    /**
     * @var array<int|string, Throwable>
     */
    protected array $throwable = [];

    public function __construct(
        protected int $concurrent = 0,
        protected ?ChannelFactoryInterface $factory = null,
        protected ?CoroutineInterface $coroutine = null,
    ) {
    }

    public function add(callable $callable, int|string|null $key = null): ParallelInterface
    {
        if ($key === null) {
            $this->callbacks[] = $callable;
        } else {
            $this->callbacks[$key] = $callable;
        }

        return $this;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function wait(bool $throw = true): array
    {
        $this->results = [];
        $this->throwable = [];

        $wg = new WaitGroup($this->factory);
        $wg->add(count($this->callbacks));
        $channel = $this->channel();

        foreach ($this->callbacks as $key => $callback) {
            $acquired = $channel !== null ? $channel->push(true) : true;
            $this->results[$key] = null;
            $started = false;
            try {
                $this->createCoroutine(function () use ($callback, $key, $wg, $channel, $acquired, &$started): void {
                    $started = true;
                    try {
                        $this->results[$key] = $callback();
                    } catch (Throwable $throwable) {
                        $this->throwable[$key] = $throwable;
                        unset($this->results[$key]);
                    } finally {
                        // 未取得令牌时不能 pop，否则会抢走其他任务的名额
                        if ($acquired) {
                            $channel?->pop();
                        }
                        $wg->done();
                    }
                })->getId();
            } catch (Throwable $throwable) {
                if (! $started) {
                    unset($this->results[$key]);
                    $this->throwable[$key] = $throwable;
                    if ($acquired) {
                        $channel?->pop();
                    }
                    $wg->done();
                }
            }
        }

        $wg->wait();

        if ($throw && ($throwableCount = $this->throwableCount()) > 0) {
            $message = 'Detecting ' . $throwableCount . ' throwable occurred during parallel execution:' . PHP_EOL . $this->formatThrowable($this->throwable);
            $executionException = new ParallelExecutionException($message);
            $executionException->setResults($this->results);
            $executionException->setThrowables($this->throwable);
            throw $executionException;
        }

        return $this->results;
    }

    public function count(): int
    {
        return count($this->callbacks);
    }

    public function clear(): void
    {
        $this->callbacks = [];
        $this->results = [];
        $this->throwable = [];
    }

    /**
     * Format throwable into a nice list.
     *
     * @param array<int|string, Throwable> $throwable
     */
    protected function formatThrowable(array $throwable): string
    {
        $output = '';
        foreach ($throwable as $key => $value) {
            $output .= sprintf('(%s) %s: %s' . PHP_EOL . '%s' . PHP_EOL, $key, $value::class, $value->getMessage(), $value->getTraceAsString());
        }
        return $output;
    }

    protected function throwableCount(): int
    {
        return count($this->throwable);
    }

    protected function channel(): ?ChannelInterface
    {
        if ($this->concurrent <= 0) {
            return null;
        }

        return $this->concurrentChannel ??= ($this->factory !== null ? $this->factory->make($this->concurrent) : ChannelFactory::make($this->concurrent));
    }

    protected function createCoroutine(callable $callable): CoroutineCallableInterface
    {
        return $this->coroutine !== null ? $this->coroutine->create($callable) : Coroutine::create($callable);
    }
}
