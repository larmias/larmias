<?php

declare(strict_types=1);

namespace Larmias\Engine\Contracts;

interface KernelInterface
{
    /**
     * @return EngineConfigInterface
     */
    public function getConfig(): EngineConfigInterface;

    /**
     * @param EngineConfigInterface $engineConfig
     * @return KernelInterface
     */
    public function setConfig(EngineConfigInterface $engineConfig): KernelInterface;

    /**
     * @param WorkerConfigInterface $workerConfig
     * @return KernelInterface
     */
    public function addWorker(WorkerConfigInterface $workerConfig): KernelInterface;

    /**
     * @return WorkerInterface[]
     */
    public function getWorkers(): array;

    /**
     * @return DriverInterface
     */
    public function getDriver(): DriverInterface;

    /**
     * @param DriverInterface|string $driver
     * @param array|null $settings
     * @return KernelInterface
     */
    public function setDriver(DriverInterface|string $driver, ?array $settings = null): KernelInterface;

    /**
     * @return int
     */
    public function run(): int;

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