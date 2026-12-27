<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use Larmias\Contracts\ContainerInterface;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\DbManager;

/**
 * 固定返回指定代理的管理器：让模型查询走被测的独立连接池.
 */
class ProxyDbManager extends DbManager
{
    public function __construct(ContainerInterface $container, private readonly ExposedDbProxy $proxy)
    {
        parent::__construct($container, []);
    }

    public function connection(?string $name = null): ConnectionInterface
    {
        return $this->proxy;
    }
}
