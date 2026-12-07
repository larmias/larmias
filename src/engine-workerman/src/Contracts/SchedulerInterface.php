<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\Contracts;

interface SchedulerInterface
{
    /**
     * @param WorkerInterface $worker
     * @return SchedulerInterface
     */
    public function addWorker(WorkerInterface $worker): SchedulerInterface;

    public function getConfig(string $name, mixed $default = null): mixed;

    public function setConfig(array $config = []): SchedulerInterface;

    /**
     * @return void
     */
    public function start(): void;

    /**
     * @param bool $force
     * @return void
     */
    public function stop(bool $force = true): void;

    /**
     * @param bool $force
     * @return void
     */
    public function reload(bool $force = true): void;
}