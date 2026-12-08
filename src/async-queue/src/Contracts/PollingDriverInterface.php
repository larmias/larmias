<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Contracts;

interface PollingDriverInterface extends QueueDriverInterface
{
    /** 立即处理一条可用任务，队列空闲时返回 false。 */
    public function consumeAvailable(?string $queue = null): bool;
}
