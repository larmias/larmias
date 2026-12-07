<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\Scheduler;

use Larmias\Engine\WorkerMan\Contracts\SchedulerInterface;
use Larmias\Engine\WorkerMan\Worker;

abstract class AbstractScheduler implements SchedulerInterface
{
    /**
     * 配置项
     * @var array
     */
    protected array $config = [];

    public function getConfig(string $name, mixed $default = null): mixed
    {
        return $this->config[$name] ?? $default;
    }

    /**
     * 设置配置
     * @param array $config
     * @return SchedulerInterface
     */
    public function setConfig(array $config = []): SchedulerInterface
    {
        $this->config = $config;
        Worker::initConfig($this->config);
        return $this;
    }
}