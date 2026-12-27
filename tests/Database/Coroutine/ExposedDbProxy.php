<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use Larmias\Contracts\ContextInterface;
use Larmias\Database\Pool\DbPool;
use Larmias\Database\Pool\DbProxy;

/**
 * 暴露连接池、上下文与配置的代理，供断言连接池不变量.
 */
class ExposedDbProxy extends DbProxy
{
    public RecordingDispatcher $recorder;

    public function dbPool(): DbPool
    {
        return $this->pool;
    }

    public function dbContext(): ContextInterface
    {
        return $this->context;
    }

    /**
     * @return array<string, mixed>
     */
    public function poolOptions(): array
    {
        return $this->config['pool'] ?? [];
    }
}
