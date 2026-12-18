<?php

declare(strict_types=1);

namespace Larmias\Database\Connections;

use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Pool\Connection as PoolConnection;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_merge;
use function Larmias\Collection\data_get;

abstract class Connection extends PoolConnection implements ConnectionInterface
{
    /**
     * @var array<mixed>
     */
    protected array $config = [];

    /**
     * 是否支持事务保存点.
     */
    protected bool $supportsSavepoints = false;

    protected string $executeSql = '';

    /**
     * @var array<mixed>
     */
    protected array $executeBindings = [];

    protected float $executeTime = 0.0;

    protected ?EventDispatcherInterface $eventDispatcher = null;

    /**
     * @param array<mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge($this->config, $config);
    }

    /**
     * 获取配置.
     */
    public function getConfig(?string $name = null, mixed $default = null): mixed
    {
        if ($name === null) {
            return $this->config;
        }
        return data_get($this->config, $name, $default);
    }

    /**
     * 是否支持事务保存点.
     */
    public function supportsSavepoints(): bool
    {
        return (bool) ($this->config['savepoints'] ?? $this->supportsSavepoints);
    }

    public function getEventDispatcher(): ?EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
    }

    /**
     * 派发事件，未设置事件分发器时忽略.
     */
    protected function dispatch(object $event): void
    {
        $this->eventDispatcher?->dispatch($event);
    }
}
