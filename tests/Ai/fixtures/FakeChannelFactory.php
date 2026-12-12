<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;

class FakeChannelFactory implements ChannelFactoryInterface
{
    public function make(int $size = 0): ChannelInterface
    {
        return new FakeChannel();
    }
}
