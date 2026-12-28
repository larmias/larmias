<?php

declare(strict_types=1);

namespace Larmias\Engine\Sync;

use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;

/**
 * 同步运行时通道工厂：创建内存队列通道。
 */
class ChannelFactory implements ChannelFactoryInterface
{
    /**
     * @param int $size
     * @return ChannelInterface
     */
    public function make(int $size = 0): ChannelInterface
    {
        return new Channel($size);
    }
}
