<?php

declare(strict_types=1);

namespace Larmias\Engine;

use Larmias\Engine\Bootstrap\BeforeStartCallback;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Contracts\DriverInterface;
use Larmias\Engine\Contracts\EngineConfigInterface;
use Larmias\Engine\Contracts\WorkerConfigInterface;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Contracts\WorkerInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Stringable\Str;
use RuntimeException;
use Throwable;
use function class_exists;

class Kernel implements KernelInterface
{
    /**
     * @var EngineConfigInterface
     */
    protected EngineConfigInterface $engineConfig;

    /**
     * @var DriverInterface
     */
    protected DriverInterface $driver;

    /**
     * @var WorkerInterface[]
     */
    protected array $workers = [];

    /**
     * Kernel constructor.
     */
    public function __construct(protected ContainerInterface $container)
    {
        $this->engineConfig = new EngineConfig();
    }

    public static function make(ContainerInterface $container): static
    {
        return new static($container);
    }

    /**
     * @throws Throwable
     */
    public function setConfig(EngineConfigInterface $engineConfig): self
    {
        $this->engineConfig = $engineConfig;
        $this->setDriver($engineConfig->getDriver(), $engineConfig->getSettings());
        return $this;
    }

    /**
     * @return int
     * @throws Throwable
     */
    public function run(): int
    {
        $this->initWorkers();
        $this->container->invoke([BeforeStartCallback::class, 'onBeforeStart'], [$this]);
        $this->driver->run($this);
        return 0;
    }

    /**
     * @return void
     */
    public function initWorkers(): void
    {
        $workers = $this->engineConfig->getWorkers();
        foreach ($workers as $worker) {
            $this->addWorker($worker);
        }
    }

    /**
     * @param WorkerConfigInterface $workerConfig
     * @return KernelInterface
     */
    public function addWorker(WorkerConfigInterface $workerConfig): KernelInterface
    {
        $enabled = $workerConfig->getSettings()[Constants::OPTION_ENABLED] ?? true;
        if (!$enabled) {
            return $this;
        }

        $class = match ($workerConfig->getType()) {
            WorkerType::TCP_SERVER => $this->driver->getTcpServerClass(),
            WorkerType::UDP_SERVER => $this->driver->getUdpServerClass(),
            WorkerType::HTTP_SERVER => $this->driver->getHttpServerClass(),
            WorkerType::WEBSOCKET_SERVER => $this->driver->getWebSocketServerClass(),
            WorkerType::WORKER_PROCESS => $this->driver->getProcessClass(),
            default => null,
        };

        if (!$class || !class_exists($class)) {
            throw new RuntimeException('not support: ' . WorkerType::getText($workerConfig->getType()));
        }

        $workerName = $workerConfig->getName();
        if (!$workerName) {
            $workerName = Str::random(12);
        }
        $this->workers[$workerName] = new $class($this->container, $this, $workerConfig);
        return $this;
    }

    /**
     * @return WorkerInterface[]
     */
    public function getWorkers(): array
    {
        return $this->workers;
    }

    /**
     * @return EngineConfigInterface
     */
    public function getConfig(): EngineConfigInterface
    {
        return $this->engineConfig;
    }

    /**
     * @return DriverInterface
     */
    public function getDriver(): DriverInterface
    {
        return $this->driver;
    }

    /**
     * @throws Throwable
     */
    public function setDriver(DriverInterface|string $driver, ?array $settings = null): self
    {
        if (is_string($driver)) {
            $driver = $this->container->get($driver);
        }

        $this->engineConfig->setDriver(get_class($driver));
        if (!is_null($settings)) {
            $this->engineConfig->setSettings($settings);
        }
        $this->driver = $driver;
        $this->driver->setSettings($this->engineConfig->getSettings());
        return $this;
    }

    /**
     * @param bool $force
     * @return void
     */
    public function stop(bool $force = true): void
    {
        $this->driver->stop($force);
    }

    /**
     * @param bool $force
     * @return void
     */
    public function reload(bool $force = true): void
    {
        $this->driver->reload($force);
    }
}
