<?php

declare(strict_types=1);

namespace Larmias\Database\Contracts;

use Closure;
use Generator;
use Psr\EventDispatcher\EventDispatcherInterface;

interface ConnectionInterface extends TransactionInterface
{
    public function connect(): bool;

    public function isConnected(): bool;

    public function close(): bool;

    public function transaction(Closure $callback): mixed;

    public function inTransaction(): bool;

    /**
     * 执行语句.
     * @param array<mixed> $bindings
     */
    public function execute(string $sql, array $bindings = []): ExecuteResultInterface;

    /**
     * 查询结果集.
     * @param array<mixed> $bindings
     */
    public function query(string $sql, array $bindings = []): ExecuteResultInterface;

    /**
     * 游标查询.
     * @param array<mixed> $bindings
     * @param array<mixed> $options
     */
    public function cursor(string $sql, array $bindings = [], array $options = []): Generator;

    /**
     * 构建sql.
     * @param array<mixed> $bindings
     */
    public function buildSql(string $sql, array $bindings = []): string;

    /**
     * 获取配置.
     */
    public function getConfig(?string $name = null, mixed $default = null): mixed;

    /**
     * 获取数据表信息.
     * @return array<mixed>
     */
    public function getSchemaInfo(string $table, bool $force = false): array;

    /**
     * 是否支持事务保存点.
     */
    public function supportsSavepoints(): bool;

    public function getEventDispatcher(): ?EventDispatcherInterface;

    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): void;
}
