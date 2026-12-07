<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Contracts;

interface WorkerInterface
{
    /**
     * @param int $workerId
     * @return void
     */
    public function workerStart(int $workerId): void;

    /**
     * @return void
     */
    public function process(): void;

    /**
     * @return void
     */
    public function workerStop(): void;

    /**
     * @return int
     */
    public function getWorkerNum(): int;
}