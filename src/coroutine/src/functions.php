<?php

declare(strict_types=1);

namespace Larmias\Coroutine;

use Closure;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Coroutine\Concurrent\Parallel;
use Larmias\Coroutine\Sync\Once;
use Larmias\Coroutine\Sync\Waiter;
use RuntimeException;
use Throwable;

/**
 * @param array<int|string, callable> $callables
 * @return array<int|string, mixed>
 * @throws Throwable
 */
function parallel(array $callables, int $concurrent = 0): array
{
    $parallel = new Parallel($concurrent);
    foreach ($callables as $key => $callable) {
        $parallel->add($callable, $key);
    }
    return $parallel->wait();
}

/**
 * @throws Throwable
 */
function wait(Closure $closure, ?float $timeout = null): mixed
{
    return (new Waiter())->wait($closure, $timeout);
}

function go(callable $callable, mixed ...$params): int
{
    return Coroutine::create($callable, ...$params)->getId();
}

function channel(int $size = 0): ChannelInterface
{
    return ChannelFactory::make($size);
}

function defer(callable $callable): void
{
    Coroutine::defer($callable);
}

function try_lock(callable $callable, ?string $key = null): mixed
{
    if (! Locker::lock($key)) {
        throw new RuntimeException('Coroutine lock acquisition failed');
    }
    try {
        return $callable();
    } finally {
        Locker::unlock($key);
    }
}

function once(callable $callable, ?string $key = null): bool
{
    return Once::getInstance()->do($callable, $key);
}
