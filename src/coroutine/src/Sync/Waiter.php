<?php

declare(strict_types=1);

namespace Larmias\Coroutine\Sync;

use Closure;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Sync\WaiterInterface;
use Larmias\Contracts\Sync\WaitTimeoutException;
use Larmias\Coroutine\ChannelFactory;
use Larmias\Coroutine\Coroutine;
use Larmias\Coroutine\Exceptions\ExceptionThrower;
use Throwable;

use function sprintf;

class Waiter implements WaiterInterface
{
    protected float $pushTimeout;

    protected float $popTimeout;

    public function __construct(
        float $timeout = 10.0,
        protected ?ChannelFactoryInterface $factory = null,
        protected ?CoroutineInterface $coroutine = null,
    ) {
        $this->pushTimeout = $timeout;
        $this->popTimeout = $timeout;
    }

    /**
     * @throws Throwable
     */
    public function wait(Closure $closure, ?float $timeout = null): mixed
    {
        $timeout ??= $this->popTimeout;
        $channel = $this->makeChannel();

        $this->createCoroutine(function () use ($channel, $closure): void {
            try {
                $result = ['value' => $closure()];
            } catch (Throwable $exception) {
                $result = new ExceptionThrower($exception);
            }
            $channel->push($result, $this->pushTimeout);
        });

        $result = $channel->pop($timeout);
        if ($result === false) {
            if ($channel->isClosing()) {
                throw new WaitTimeoutException(sprintf('Channel closed while waiting, reason: %s', $timeout));
            }
            throw new WaitTimeoutException(sprintf('Channel wait failed, reason: Timed out for %s s', $timeout));
        }
        if ($result instanceof ExceptionThrower) {
            throw $result->getThrowable();
        }

        return $result['value'] ?? null;
    }

    private function makeChannel(): ChannelInterface
    {
        return $this->factory !== null ? $this->factory->make(1) : ChannelFactory::make(1);
    }

    private function createCoroutine(callable $callable): void
    {
        if ($this->coroutine !== null) {
            $this->coroutine->create($callable);
            return;
        }

        Coroutine::create($callable);
    }
}
