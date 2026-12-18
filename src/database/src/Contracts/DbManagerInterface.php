<?php

declare(strict_types=1);

namespace Larmias\Database\Contracts;

use Larmias\Contracts\AfterCommitInterface;
use Larmias\Database\Model\Contracts\QueryInterface as ModelQueryInterface;
use Larmias\Database\Query\Contracts\QueryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

interface DbManagerInterface extends AfterCommitInterface
{
    /**
     * 获取数据库连接.
     */
    public function connection(?string $name = null): ConnectionInterface;

    /**
     * 实例化查询.
     */
    public function newQuery(ConnectionInterface $connection): QueryInterface;

    /**
     * 实例化模型查询.
     */
    public function newModelQuery(ConnectionInterface $connection): ModelQueryInterface;

    /**
     * 获取数据库配置.
     */
    public function getConfig(?string $name = null, mixed $default = null): mixed;

    /**
     * 设置数据库配置.
     * @param array<mixed> $config
     */
    public function setConfig(array $config): DbManagerInterface;

    /**
     * 获取事件调度对象
     */
    public function getEventDispatcher(): EventDispatcherInterface;

    /**
     * 设置事件调度事件.
     */
    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): DbManagerInterface;
}
