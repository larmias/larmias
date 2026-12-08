<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Contracts;

interface WorkerInterface
{
    /**
     * @param string|null $name
     * @param string|null $queue
     * @return void
     */
    public function run(?string $name = null, ?string $queue = null): void;

    /**
     * 停止消费者。
     * @return void
     */
    public function stop(): void;
}
