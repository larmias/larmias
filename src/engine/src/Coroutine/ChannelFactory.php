<?php

declare(strict_types=1);

namespace Larmias\Engine\Coroutine;

use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use RuntimeException;

class ChannelFactory implements ChannelFactoryInterface
{
    /**
     * @var string|null
     */
    protected static ?string $driverClass = null;

    /**
     * @param string|null $driverClass
     * @return void
     */
    public static function setDriver(?string $driverClass = null): void
    {
        static::$driverClass = $driverClass;
    }

    /**
     * make channel
     * @param int $size
     * @return ChannelInterface
     */
    public function make(int $size = 0): ChannelInterface
    {
        if (!static::isSupport()) {
            throw new RuntimeException("not support: Channel");
        }

        return new static::$driverClass($size);
    }

    /**
     * 是否支持Channel
     * @return bool
     */
    public static function isSupport(): bool
    {
        return static::$driverClass !== null;
    }
}