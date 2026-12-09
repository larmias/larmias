<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Builder;

use Larmias\Database\Contracts\SqlPrepareInterface;
use Larmias\Database\Entity\SqlPrepare;

/**
 * 子查询桩件，用于测试 Builder 的闭包子查询解析
 */
class StubQuery
{
    /**
     * @param array $options
     * @param SqlPrepareInterface $prepare
     */
    public function __construct(
        protected array               $options = [],
        protected SqlPrepareInterface $prepare = new SqlPrepare('SELECT 1', [])
    )
    {
    }

    /**
     * @return array
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @return SqlPrepareInterface
     */
    public function buildPrepare(): SqlPrepareInterface
    {
        return $this->prepare;
    }
}
