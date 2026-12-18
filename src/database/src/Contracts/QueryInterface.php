<?php

declare(strict_types=1);

namespace Larmias\Database\Contracts;

use Closure;
use Generator;
use Larmias\Contracts\PaginatorInterface;

interface QueryInterface
{
    /**
     * @var int
     */
    public const BUILD_SQL_INSERT = 1;

    /**
     * @var int
     */
    public const BUILD_SQL_BATCH_INSERT = 2;

    /**
     * @var int
     */
    public const BUILD_SQL_DELETE = 3;

    /**
     * @var int
     */
    public const BUILD_SQL_UPDATE = 4;

    /**
     * @var int
     */
    public const BUILD_SQL_SELECT = 5;

    /**
     * 设置数据.
     * @param array<mixed> $data
     */
    public function data(array $data): static;

    /**
     * 获取数据.
     * @return array<mixed>
     */
    public function getData(): array;

    /**
     * 设置表名称.
     * @param array<mixed>|string $name
     */
    public function table(array|string $name): static;

    /**
     * 获取表名称.
     * @return array<mixed>|string
     */
    public function getTable(): array|string;

    /**
     * 获取名称不含表前缀
     */
    public function getName(): string;

    /**
     * 设置表别名.
     * @param array<mixed>|string $name
     */
    public function alias(array|string $name): static;

    /**
     * 设置表名不含前缀
     */
    public function name(string $name): static;

    /**
     * @param array<mixed> $bindings
     */
    public function fieldRaw(string $field, array $bindings = []): static;

    /**
     * @param array<mixed>|ExpressionInterface|string $field
     */
    public function field(array|ExpressionInterface|string $field): static;

    public function where(mixed $field, mixed $op = null, mixed $value = null, string $logic = 'AND'): static;

    public function orWhere(mixed $field, mixed $op = null, mixed $value = null): static;

    /**
     * @param array<mixed> $bindings
     */
    public function whereRaw(string $expression, array $bindings = []): static;

    public function whereNull(string $field, string $logic = 'AND'): static;

    public function whereNotNull(string $field, string $logic = 'AND'): static;

    public function whereIn(string $field, mixed $value, string $logic = 'AND'): static;

    public function whereNotIn(string $field, mixed $value, string $logic = 'AND'): static;

    public function whereBetween(string $field, mixed $value, string $logic = 'AND'): static;

    public function whereNotBetween(string $field, mixed $value, string $logic = 'AND'): static;

    public function whereLike(string $field, mixed $value, string $logic = 'AND'): static;

    public function whereNotLike(string $field, mixed $value, string $logic = 'AND'): static;

    /**
     * @param mixed $value SQL 字符串或查询闭包
     */
    public function whereExists(mixed $value, string $logic = 'AND'): static;

    /**
     * @param mixed $value SQL 字符串或查询闭包
     */
    public function whereNotExists(mixed $value, string $logic = 'AND'): static;

    public function whereColumn(string $field, int|string $op, ?string $value = null, string $logic = 'AND'): static;

    /**
     * WHERE CLOSURE.
     */
    public function whereClosure(Closure $closure): static;

    /**
     * 按条件设置查询.
     */
    public function when(mixed $condition, mixed $query, mixed $otherwise = null): static;

    /**
     * @param array<mixed>|string $table
     */
    public function join(array|string $table, mixed $condition, string $joinType = 'INNER'): static;

    /**
     * @param array<mixed>|string $table
     */
    public function innerJoin(array|string $table, mixed $condition): static;

    /**
     * @param array<mixed>|string $table
     */
    public function leftJoin(array|string $table, mixed $condition): static;

    /**
     * @param array<mixed>|string $table
     */
    public function rightJoin(array|string $table, mixed $condition): static;

    /**
     * @param array<mixed>|string $field
     */
    public function groupBy(array|string $field): static;

    /**
     * @param array<mixed> $bindings
     */
    public function groupByRaw(string $expression, array $bindings = []): static;

    /**
     * 设置排序查询.
     * @param array<mixed>|string $field
     */
    public function orderBy(array|string $field, ?string $order = null): static;

    /**
     * 设置原生排序查询.
     * @param array<mixed> $bindings
     */
    public function orderByRaw(string $expression, array $bindings = []): static;

    /**
     * @param array<mixed> $bindings
     */
    public function having(string $expression, array $bindings = []): static;

    /**
     * @param array<mixed> $bindings
     */
    public function orHaving(string $expression, array $bindings = []): static;

    public function offset(int $offset): static;

    public function limit(int $limit): static;

    /**
     * 设置分页查询.
     */
    public function page(int $page, int $perPage): static;

    /**
     * 设置递增.
     */
    public function incr(string $field, float $step = 1.0): static;

    /**
     * 设置递减.
     */
    public function decr(string $field, float $step = 1.0): static;

    /**
     * 设置软删除.
     * @param string $field 查询字段（支持 {table} 模板）
     * @param array<mixed> $condition
     * @param null|mixed $softDelValue
     * @param null|string $column 写入列名，默认从 $field 推导
     */
    public function useSoftDelete(string $field, array $condition, mixed $softDelValue, ?string $column = null): static;

    /**
     * 设置悲观锁
     */
    public function lockForUpdate(): static;

    /**
     * 设置乐观锁
     */
    public function sharedLock(): static;

    /**
     * 设置UNION.
     */
    public function union(mixed $union, bool $all = false): static;

    /**
     * 设置UNION ALL.
     */
    public function unionAll(mixed $union): static;

    /**
     * 设置distinct查询.
     */
    public function distinct(bool $distinct = true): static;

    /**
     * 设置强制索引.
     */
    public function forceIndex(string $index): static;

    /**
     * 设置查询注释.
     */
    public function comment(string $comment): static;

    /**
     * 构建原生表达式.
     * @param array<mixed> $bindings
     */
    public function raw(string $sql, array $bindings = []): ExpressionInterface;

    /**
     * 执行增改查语句.
     * @param array<mixed> $bindings
     */
    public function execute(string $sql, array $bindings = []): int;

    /**
     * 执行查询语句.
     * @param array<mixed> $bindings
     * @return array<mixed>
     */
    public function query(string $sql, array $bindings = []): array;

    /**
     * 插入数据返回影响条数.
     * @param null|array<mixed> $data
     */
    public function insert(?array $data = null): int;

    /**
     * 插入数据返回新增id.
     * @param null|array<mixed> $data
     */
    public function insertGetId(?array $data = null): ?string;

    /**
     * 插入数据集返回影响条数.
     * @param null|array<mixed> $data
     */
    public function insertAll(?array $data = null): int;

    /**
     * 根据条件更新数据.
     * @param null|array<mixed> $data
     */
    public function update(?array $data = null, mixed $condition = null): int;

    /**
     * 根据条件删除数据.
     */
    public function delete(mixed $condition = null): int;

    /**
     * 分页查询.
     * @param array<mixed> $config
     */
    public function paginate(int $perPage = 25, string $pageName = 'page', ?int $page = null, array $config = []): PaginatorInterface;

    /**
     * 数据分块查询.
     */
    public function chunk(int $count, callable $callback, string $column = 'id', string $order = 'asc'): bool;

    /**
     * 分批遍历（生成器，逐条产出）.
     */
    public function lazy(int $count = 1000, string $column = 'id', string $order = 'asc'): Generator;

    /**
     * 逐条遍历（生成器）.
     */
    public function cursor(int $count = 1000, string $column = 'id', string $order = 'asc'): Generator;

    /**
     * 逐条执行回调，返回 false 中断.
     */
    public function each(callable $callback, int $count = 1000, string $column = 'id', string $order = 'asc'): bool;

    /**
     * 按主键升序分批.
     */
    public function chunkById(int $count, callable $callback, string $column = 'id'): bool;

    /**
     * 聚合查询条数.
     */
    public function count(string $field = '*'): int;

    /**
     * 聚合查询求和.
     */
    public function sum(string $field): float;

    /**
     * 聚合查询求最小值
     * @return float
     */
    public function min(string $field): mixed;

    /**
     * 聚合查询求最大值
     * @return float
     */
    public function max(string $field): mixed;

    /**
     * 聚合查询求平均值
     */
    public function avg(string $field): float;

    /**
     * 构建SQL.
     * @return string
     */
    /**
     * 是否存在满足条件的记录.
     */
    public function exists(): bool;

    /**
     * 是否不存在满足条件的记录.
     */
    public function doesntExist(): bool;

    /**
     * 构建 SQL 预处理（保留占位符，不内联绑定）.
     */
    public function buildPrepare(int $buildType = self::BUILD_SQL_SELECT): SqlPrepareInterface;

    public function buildSql(int $buildType = self::BUILD_SQL_SELECT, bool $sub = false): string;

    /**
     * 开启事务
     */
    public function beginTransaction(): void;

    /**
     * 事务提交.
     */
    public function commit(): void;

    /**
     * 事务回滚.
     */
    public function rollback(): void;

    /**
     * 事务闭包.
     */
    public function transaction(Closure $callback): mixed;

    /**
     * @return array<mixed>
     */
    public function getOptions(): array;

    /**
     * @param array<mixed> $options
     */
    public function setOptions(array $options, bool $merge = false): static;

    public function getPrimaryKey(): string;

    public function setPrimaryKey(string $primaryKey): static;

    public function getConnection(): ConnectionInterface;

    public function setConnection(ConnectionInterface $connection): static;

    public function getBuilder(): BuilderInterface;

    public function setBuilder(BuilderInterface $builder): static;
}
