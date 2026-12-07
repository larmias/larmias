<?php

declare(strict_types=1);

namespace Larmias\Client;

use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;

class Runtime
{
    /** @var EventLoopInterface|null */
    protected static ?EventLoopInterface $eventLoop = null;

    /** @var TimerInterface|null */
    protected static ?TimerInterface $timer = null;

    /** @var CoroutineInterface|null */
    protected static ?CoroutineInterface $coroutine = null;

    /**
     * @return EventLoopInterface|null
     */
    public static function getEventLoop(): ?EventLoopInterface
    {
        return static::$eventLoop;
    }

    /**
     * @param EventLoopInterface|null $eventLoop
     */
    public static function setEventLoop(?EventLoopInterface $eventLoop): void
    {
        static::$eventLoop = $eventLoop;
    }

    /**
     * @return TimerInterface|null
     */
    public static function getTimer(): ?TimerInterface
    {
        return static::$timer;
    }

    /**
     * @param TimerInterface|null $timer
     */
    public static function setTimer(?TimerInterface $timer): void
    {
        static::$timer = $timer;
    }

    public static function getCoroutine(): ?CoroutineInterface
    {
        return self::$coroutine;
    }

    public static function isCo(): bool
    {
        return self::$coroutine?->isCoroutine() ?? false;
    }

    public static function setCoroutine(?CoroutineInterface $coroutine): void
    {
        self::$coroutine = $coroutine;
    }

    public static function sleep(float $seconds): void
    {
        Runtime::getTimer()?->sleep($seconds);
    }
}
