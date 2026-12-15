<?php

declare(strict_types=1);

namespace Larmias\Database\Query;

use Larmias\Contracts\CollectionInterface;
use Larmias\Contracts\PaginatorInterface;
use Larmias\Database\Contracts\BuilderInterface;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\ExecuteResultInterface;
use Larmias\Database\Contracts\ExpressionInterface;
use Larmias\Database\Contracts\QueryInterface;
use Larmias\Database\Contracts\SequenceInterface;
use Larmias\Database\Contracts\SqlPrepareInterface;
use Larmias\Database\Entity\Expression;
use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Model;
use Larmias\Database\Query\Concerns\AggregateQuery;
use Larmias\Database\Query\Concerns\Transaction;
use Larmias\Database\Query\Concerns\WhereQuery;
use Larmias\Database\Query\Concerns\JoinQuery;
use Larmias\Paginator\Paginator;
use Larmias\Collection\Arr;
use Larmias\Collection\Collection;
use Closure;
use RuntimeException;
use Throwable;
use Larmias\Stringable\Str;
use function array_filter;
use function array_key_exists;
use function array_key_first;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function end;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function Larmias\Support\value;
use function preg_match;
use function preg_replace;
use function call_user_func;
use function count;
use function str_contains;
use function strrpos;
use function substr;
use function trim;
use const SORT_REGULAR;

abstract class BaseQuery implements QueryInterface
{
    use WhereQuery;
    use JoinQuery;
    use AggregateQuery;
    use Transaction;

    /**
     * 查询选项
     * @var array
     */
    protected array $options = [
        'primary_key' => 'id',
        'returning' => false,
        'data' => [],
        'table' => '',
        'name' => '',
        'alias' => [],
        'field' => [],
        'where' => [],
        'join' => [],
        'group' => [],
        'order' => [],
        'offset' => null,
        'limit' => null,
        'having' => [],
        'incr' => [],
        'union' => [],
        'soft_delete' => [],
        'lock' => '',
        'distinct' => false,
        'forceIndex' => null,
        'comment' => null,
    ];

    /**
     * @var ConnectionInterface
     */
    protected ConnectionInterface $connection;

    /**
     * @var BuilderInterface
     */
    protected BuilderInterface $builder;

    /**
     * 设置数据
     * @param array $data
     * @return static
     */
    public function data(array $data): static
    {
        $this->options['data'] = $data;
        return $this;
    }

    /**
     * 获取数据
     * @return array
     */
    public function getData(): array
    {
        return $this->options['data'];
    }

    /**
     * 设置表名称
     * @param string|array $name
     * @return static
     */
    public function table(string|array $name): static
    {
        $table = [];

        if (is_string($name)) {
            if (str_ends_with($name, ')')) {
                $name = [$name];
            } else {
                $nameSplit = explode(',', $name);
                $name = [];
                foreach ($nameSplit as $nameItem) {
                    if (str_contains($nameItem, ' ')) {
                        [$item, $alias] = explode(' ', $nameItem);
                        $name[$item] = $alias;
                    } else {
                        $name[] = $nameItem;
                    }
                }
            }
        }

        foreach ($name as $key => $value) {
            if (is_numeric($key)) {
                $table[] = $value;
            } else {
                $table[$key] = $value;
                $this->alias([$key => $value]);
            }
        }

        if (Arr::isList($table) && count($table) == 1) {
            $table = $table[0];
        }

        $this->options['table'] = $table;

        return $this;
    }

    /**
     * 获取表名称
     * @return string|array
     */
    public function getTable(): string|array
    {
        return $this->options['table'];
    }

    /**
     * 获取名称不含表前缀
     * @return string
     */
    public function getName(): string
    {
        return $this->options['name'];
    }

    /**
     * 设置表别名
     * @param string|array $name
     * @return static
     */
    public function alias(string|array $name): static
    {
        if (is_string($name)) {
            $name = [$this->getTable() => $name];
        }
        $this->options['alias'] = array_merge($this->options['alias'], $name);
        return $this;
    }

    /**
     * 设置表名称不含前缀
     * @param string $name
     * @return static
     */
    public function name(string $name): static
    {
        $this->options['name'] = $name;
        return $this->table($this->connection->getConfig('prefix', '') . $name);
    }

    /**
     * 设置查询字段RAW
     * @param string $field
     * @param array $bindings
     * @return static
     */
    public function fieldRaw(string $field, array $bindings = []): static
    {
        $this->options['field'][] = new Expression($field, $bindings);
        return $this;
    }

    /**
     * 设置查询字段
     * @param string|array|ExpressionInterface $field
     * @return static
     */
    public function field(string|array|ExpressionInterface $field): static
    {
        if ($field instanceof ExpressionInterface) {
            $this->options['field'][] = $field;
            return $this;
        }

        if (is_string($field)) {
            if (preg_match('/[\<\'\"\(]/', $field)) {
                return $this->fieldRaw($field);
            }
            $field = array_map('trim', explode(',', $field));
        }

        if (is_array($this->options['field'])) {
            $field = array_merge($this->options['field'], $field);
        }

        $this->options['field'] = array_unique($field, SORT_REGULAR);
        return $this;
    }

    /**
     * 设置分组查询
     * @param array|string $field
     * @return static
     */
    public function groupBy(array|string $field): static
    {
        if (is_string($field)) {
            $field = explode(',', $field);
        }
        $this->options['group'][] = $field;
        return $this;
    }

    /**
     * 设置分组查询RAW
     * @param string $expression
     * @param array $bindings
     * @return static
     */
    public function groupByRaw(string $expression, array $bindings = []): static
    {
        $this->options['group'][] = new Expression($expression, $bindings);
        return $this;
    }

    /**
     * 设置排序查询
     * @param array|string $field
     * @param string|null $order
     * @return static
     */
    public function orderBy(array|string $field, ?string $order = null): static
    {
        if (empty($order)) {
            $this->options['order'][] = $field;
        } else {
            $this->options['order'][] = is_string($field) ? [$field => $order] : [implode(',', $field) => $order];
        }
        return $this;
    }

    /**
     * 设置排序查询RAW
     * @param string $expression
     * @param array $bindings
     * @return static
     */
    public function orderByRaw(string $expression, array $bindings = []): static
    {
        $this->options['order'][] = new Expression($expression, $bindings);
        return $this;
    }

    /**
     * @param string $expression
     * @param array $bindings
     * @return static
     */
    public function having(string $expression, array $bindings = []): static
    {
        $this->options['having']['AND'][] = new Expression($expression, $bindings);
        return $this;
    }

    /**
     * @param string $expression
     * @param array $bindings
     * @return static
     */
    public function orHaving(string $expression, array $bindings = []): static
    {
        $this->options['having']['OR'][] = new Expression($expression, $bindings);
        return $this;
    }

    /**
     * @param int $offset
     * @return static
     */
    public function offset(int $offset): static
    {
        if ($offset < 0) {
            throw new QueryException('Offset cannot be negative');
        }
        $this->options['offset'] = $offset;
        return $this;
    }

    /**
     * @param int $limit
     * @return static
     */
    public function limit(int $limit): static
    {
        if ($limit < 0) {
            throw new QueryException('Limit cannot be negative');
        }
        $this->options['limit'] = $limit;
        return $this;
    }

    /**
     * 设置分页查询
     * @param int $page
     * @param int $perPage
     * @return static
     */
    public function page(int $page, int $perPage = 25): static
    {
        if ($page < 1 || $perPage < 1) {
            throw new QueryException('Page and per-page values must be greater than zero');
        }
        return $this->offset(($page - 1) * $perPage)->limit($perPage);
    }

    /**
     * 设置递增
     * @param string $field
     * @param float $step
     * @return static
     */
    public function incr(string $field, float $step = 1.0): static
    {
        $this->options['incr'][] = [$field, $step];
        return $this;
    }

    /**
     * 设置递减
     * @param string $field
     * @param float $step
     * @return static
     */
    public function decr(string $field, float $step = 1.0): static
    {
        return $this->incr($field, -$step);
    }

    /**
     * 设置软删除
     * @param string $field
     * @param array $condition
     * @param mixed $softDelValue
     * @return static
     */
    public function useSoftDelete(string $field, array $condition, mixed $softDelValue): static
    {
        $this->options['soft_delete'] = [$field, $condition, $softDelValue];
        return $this;
    }

    /**
     * 设置悲观锁
     * @return static
     */
    public function lockForUpdate(): static
    {
        $this->options['lock'] = __FUNCTION__;
        return $this;
    }

    /**
     * 设置乐观锁
     * @return static
     */
    public function sharedLock(): static
    {
        $this->options['lock'] = __FUNCTION__;
        return $this;
    }

    /**
     * 设置UNION
     * @param mixed $union
     * @param bool $all
     * @return static
     */
    public function union(mixed $union, bool $all = false): static
    {
        $this->options['union']['type'] = $all ? 'UNION ALL' : 'UNION';

        if (!isset($this->options['union']['list'])) {
            $this->options['union']['list'] = [];
        }

        $union = Arr::wrap($union);
        foreach ($union as $key => $u) {
            if ($u instanceof Closure) {
                $union[$key] = $this->parseClosure($u);
            }
        }

        $this->options['union']['list'] = array_merge($this->options['union']['list'], $union);

        return $this;
    }

    /**
     * 设置UNION ALL
     * @param mixed $union
     * @return static
     */
    public function unionAll(mixed $union): static
    {
        return $this->union($union, true);
    }

    /**
     * 设置distinct查询
     * @param bool $distinct
     * @return static
     */
    public function distinct(bool $distinct = true): static
    {
        $this->options['distinct'] = $distinct;
        return $this;
    }

    /**
     * 设置强制索引
     * @param string $index
     * @return static
     */
    public function forceIndex(string $index): static
    {
        if ($index === '') {
            throw new QueryException('Force index cannot be empty');
        }
        $this->options['forceIndex'] = $index;
        return $this;
    }

    /**
     * 查询注释
     * @param string $comment
     * @return static
     */
    public function comment(string $comment): static
    {
        $this->options['comment'] = $comment;
        return $this;
    }

    /**
     * 插入数据
     * @param array|null $data
     * @return int
     */
    public function insert(?array $data = null): int
    {
        $result = $this->buildExecute(__FUNCTION__, $data);
        $this->syncSequenceAfterInsert();
        return $result->getRowCount();
    }

    /**
     * 插入数据返回新增ID
     * @param array|null $data
     * @return string|null
     */
    public function insertGetId(?array $data = null): ?string
    {
        $this->options['returning'] = true;

        try {
            $result = $this->buildExecute('insert', $data);
            $this->syncSequenceAfterInsert();
            return $result->getInsertId();
        } finally {
            $this->options['returning'] = false;
        }
    }

    /**
     * 批量插入数据
     * @param array|null $data
     * @return int
     */
    public function insertAll(?array $data = null): int
    {
        $result = $this->buildExecute(__FUNCTION__, $data);
        $this->syncSequenceAfterInsert();
        return $result->getRowCount();
    }

    /**
     * 显式指定主键写入后同步自增序列（PostgreSQL 的序列不会随显式写入前进）
     * @return void
     */
    protected function syncSequenceAfterInsert(): void
    {
        $table = $this->getTable();
        if (!is_string($table) || !$this->connection instanceof SequenceInterface) {
            return;
        }

        $primaryKey = $this->getPrimaryKey();
        $data = $this->getData();
        $rows = array_is_list($data) && is_array($data[0] ?? null) ? $data : [$data];

        foreach ($rows as $row) {
            if (isset($row[$primaryKey])) {
                $this->connection->syncSequence($table, $primaryKey);
                return;
            }
        }
    }

    /**
     * 更新数据
     * @param array|null $data
     * @param mixed $condition
     * @return int
     */
    public function update(?array $data = null, mixed $condition = null): int
    {
        $query = $this->cloneQuery();
        $result = $query->buildExecute('update', $data, $condition)->getRowCount();

        $this->resetWriteState();

        return $result;
    }

    /**
     * 删除数据
     * @param mixed $condition
     * @return int
     */
    public function delete(mixed $condition = null): int
    {
        return $this->cloneQuery()->buildExecute('delete', condition: $condition)->getRowCount();
    }

    /**
     * 清理一次性的写入状态（自增指令与写入数据）
     * @return void
     */
    protected function resetWriteState(): void
    {
        $this->options['incr'] = [];
        $this->options['data'] = [];
    }

    /**
     * 构建执行
     * @param string $method
     * @param array|null $data
     * @param mixed $condition
     * @return ExecuteResultInterface
     */
    protected function buildExecute(string $method, ?array $data = null, mixed $condition = null): ExecuteResultInterface
    {
        if ($data !== null) {
            $this->data($data);
        }
        if ($condition !== null) {
            $this->where($condition);
        }
        if ($method === 'delete') {
            $sqlPrepare = $this->buildDelete();
        } else {
            $options = $this->getOptions();
            $sqlPrepare = $this->builder->{$method}($options);
        }
        return $this->connection->execute($sqlPrepare->getSql(), $sqlPrepare->getBindings());
    }

    /**
     * 构建查询
     * @return ExecuteResultInterface
     */
    protected function buildQuery(): ExecuteResultInterface
    {
        $sqlPrepare = $this->buildSelect();
        return $this->connection->query($sqlPrepare->getSql(), $sqlPrepare->getBindings());
    }

    /**
     * 执行增改查语句
     * @param string $sql
     * @param array $bindings
     * @return int
     */
    public function execute(string $sql, array $bindings = []): int
    {
        return $this->connection->execute($sql, $bindings)->getRowCount();
    }

    /**
     * 执行查询语句
     * @param string $sql
     * @param array $bindings
     * @return array
     */
    public function query(string $sql, array $bindings = []): array
    {
        return $this->connection->query($sql, $bindings)->getResultSet();
    }

    /**
     * 构建原生表达式
     * @param string $sql
     * @param array $bindings
     * @return ExpressionInterface
     */
    public function raw(string $sql, array $bindings = []): ExpressionInterface
    {
        return new Expression($sql, $bindings);
    }

    /**
     * 是否存在满足条件的记录
     * @return bool
     */
    public function exists(): bool
    {
        return $this->cloneQuery()->first() !== null;
    }

    /**
     * 是否不存在满足条件的记录
     * @return bool
     */
    public function doesntExist(): bool
    {
        return !$this->exists();
    }

    /**
     * 构建SQL预处理（保留占位符）
     * @param int $buildType
     * @return SqlPrepareInterface
     */
    public function buildPrepare(int $buildType = self::BUILD_SQL_SELECT): SqlPrepareInterface
    {
        return match ($buildType) {
            self::BUILD_SQL_INSERT => $this->builder->insert($this->getOptions()),
            self::BUILD_SQL_BATCH_INSERT => $this->builder->insertAll($this->getOptions()),
            self::BUILD_SQL_UPDATE => $this->builder->update($this->getOptions()),
            self::BUILD_SQL_DELETE => $this->buildDelete(),
            default => $this->buildSelect()
        };
    }

    /**
     * 构建SQL语句（内联绑定）
     * @param int $buildType
     * @param bool $sub
     * @return string
     */
    public function buildSql(int $buildType = self::BUILD_SQL_SELECT, bool $sub = false): string
    {
        $sqlPrepare = $this->buildPrepare($buildType);

        $sql = $this->connection->buildSql($sqlPrepare->getSql(), $sqlPrepare->getBindings());
        return $sub ? '( ' . $sql . ' )' : $sql;
    }

    /**
     * @return static
     */
    public function newQuery(): static
    {
        $query = new static();
        $query->setConnection($this->connection);
        $query->setBuilder($this->newBuilder());
        return $query;
    }

    /**
     * @return BuilderInterface
     */
    public function newBuilder(): BuilderInterface
    {
        $builderClass = get_class($this->builder);
        return new $builderClass();
    }

    /**
     * @return array
     */
    public function getOptions(): array
    {
        $options = $this->options;
        if (!empty($options['empty_relation'])) {
            $options['where'] = [['logic' => 'AND', 'condition' => new Expression('1 = 0')]];
        }
        return $options;
    }

    /**
     * @param array $options
     * @param bool $merge
     * @return static
     */
    public function setOptions(array $options, bool $merge = false): static
    {
        $this->options = $merge ? array_merge($this->options, $options) : $options;
        return $this;
    }

    /**
     * @param string $key
     * @return static
     */
    public function removeOptions(string $key): static
    {
        unset($this->options[$key]);
        return $this;
    }

    /**
     * @return string
     */
    public function getPrimaryKey(): string
    {
        return $this->options['primary_key'];
    }

    /**
     * @param string $primaryKey
     * @return static
     */
    public function setPrimaryKey(string $primaryKey): static
    {
        $this->options['primary_key'] = $primaryKey;
        return $this;
    }

    /**
     * @return ConnectionInterface
     */
    public function getConnection(): ConnectionInterface
    {
        return $this->connection;
    }

    /**
     * @param ConnectionInterface $connection
     * @return static
     */
    public function setConnection(ConnectionInterface $connection): static
    {
        $this->connection = $connection;
        return $this;
    }

    /**
     * @return BuilderInterface
     */
    public function getBuilder(): BuilderInterface
    {
        return $this->builder;
    }

    /**
     * @param BuilderInterface $builder
     * @return static
     */
    public function setBuilder(BuilderInterface $builder): static
    {
        $this->builder = $builder;
        return $this;
    }

    /**
     * 克隆查询（隔离 options 与 builder 绑定）
     * @return static
     */
    protected function cloneQuery(): static
    {
        $query = clone $this;
        $query->setBuilder($this->newBuilder());

        return $query;
    }

    /**
     * 构建查询
     * @return SqlPrepareInterface
     */
    protected function buildSelect(): SqlPrepareInterface
    {
        $options = $this->getOptions();

        if (!empty($this->options['soft_delete'])) {
            [$field, $condition] = $this->options['soft_delete'];
            $options['where'][] = [
                'logic' => 'AND',
                'condition' => [$this->buildField($field), ...$condition],
            ];
        }

        return $this->builder->select($options);
    }

    /**
     * 构建删除
     * @return SqlPrepareInterface
     */
    protected function buildDelete(): SqlPrepareInterface
    {
        if (!empty($this->options['soft_delete'])) {
            [$field, , $softDelValue] = $this->options['soft_delete'];
            if ($field) {
                return $this->buildSoftDelete($this->buildField($field), $softDelValue);
            }
        }

        return $this->builder->delete($this->getOptions());
    }

    /**
     * 构建解析`字段`
     * @param string $field
     * @return string
     */
    protected function buildField(string $field): string
    {
        $table = $this->getTable();

        if (is_array($table)) {
            $table = (string)array_key_first($table);
        }

        if (isset($this->options['alias'][$table])) {
            $table = $this->options['alias'][$table];
        }

        return Str::template($field, [
            'table' => $table,
        ]);
    }

    /**
     * 构建软删除
     * @param string $field
     * @param mixed $softDelValue
     * @return SqlPrepareInterface
     */
    protected function buildSoftDelete(string $field, mixed $softDelValue): SqlPrepareInterface
    {
        $options = $this->getOptions();
        $options['data'] = [$field => value($softDelValue)];

        return $this->builder->update($options);
    }

    /**
     * 实例化集合
     * @param mixed $items
     * @return CollectionInterface
     */
    protected function newCollection(mixed $items = []): CollectionInterface
    {
        return new Collection($items);
    }

    /**
     * 解析闭包
     * @param Closure $closure
     * @return Closure
     */
    protected function parseClosure(Closure $closure): Closure
    {
        return function () use ($closure): QueryInterface {
            $query = $this->newQuery();
            $result = $closure($query);
            if ($result instanceof QueryInterface) {
                $query = $result;
            }
            return $query;
        };
    }

    /**
     * 分页查询
     * @param int $perPage
     * @param string $pageName
     * @param int|null $page
     * @param array $config
     * @return PaginatorInterface
     */
    public function paginate(int $perPage = 25, string $pageName = 'page', ?int $page = null, array $config = []): PaginatorInterface
    {
        $defaultConfig = [
            'query' => [], //url额外参数
            'fragment' => '', //url锚点
            'page_name' => $pageName, //分页变量
            'page' => $page,//页码
            'per_page' => $perPage, //每页数量
            'total' => null, //总页数
            'simple' => false, //分页简单模式
        ];

        $config = array_merge($defaultConfig, $config);
        if (!$config['page']) {
            $config['page'] = Paginator::getCurrentPage($config['page_name']);
        }

        $page = (int)max($config['page'], 1);
        $perPage = (int)$config['per_page'];
        $total = (int)$config['total'];

        if (!$total && !$config['simple']) {
            $countQuery = $this->cloneQuery();
            $countQuery->removeOptions('order')
                ->removeOptions('limit')
                ->removeOptions('offset')
                // 统计总数不需要加锁，PostgreSQL 也不允许行锁与聚合同用
                ->removeOptions('lock')
                ->removeOptions('with');

            $total = $countQuery->count();
        }

        if (!$config['simple'] && $total <= 0) {
            $results = $this->newCollection();
        } else {
            $results = $this->cloneQuery()->page($page, $perPage)->get();
        }

        return Paginator::make($results, $perPage, $page, $total, (bool)$config['simple'], $config);
    }

    /**
     * 数据分块查询
     * @param int $count
     * @param callable $callback
     * @param string $column
     * @param string $order
     * @return bool
     */
    public function chunk(int $count, callable $callback, string $column = 'id', string $order = 'asc'): bool
    {
        $order = $this->assertChunkParams($count, $order);
        $keys = $this->resolveChunkKeys($column);
        $cursor = null;

        do {
            $resultSet = $this->chunkQueryByKeys($keys, $order, $count, $cursor)->get();

            if ($resultSet->isEmpty()) {
                break;
            }

            $cursor = $this->nextChunkCursor($resultSet, $keys, $cursor);

            if (call_user_func($callback, $resultSet) === false) {
                return false;
            }
        } while (true);

        return true;
    }

    /**
     * 分批遍历（生成器，逐条产出，内存友好）
     * @param int $count
     * @param string $column
     * @param string $order
     * @return \Generator
     */
    public function lazy(int $count = 1000, string $column = 'id', string $order = 'asc'): \Generator
    {
        $order = $this->assertChunkParams($count, $order);
        $keys = $this->resolveChunkKeys($column);
        $cursor = null;

        do {
            $resultSet = $this->chunkQueryByKeys($keys, $order, $count, $cursor)->get();

            if ($resultSet->isEmpty()) {
                return;
            }

            $cursor = $this->nextChunkCursor($resultSet, $keys, $cursor);
            foreach ($resultSet as $model) {
                yield $model;
            }
        } while (true);
    }

    /**
     * 逐条遍历（生成器）
     * @param int $count
     * @param string $column
     * @param string $order
     * @return \Generator
     */
    public function cursor(int $count = 1000, string $column = 'id', string $order = 'asc'): \Generator
    {
        return $this->lazy($count, $column, $order);
    }

    /**
     * 逐条执行回调，返回 false 中断
     * @param callable $callback
     * @param int $count
     * @param string $column
     * @param string $order
     * @return bool
     */
    public function each(callable $callback, int $count = 1000, string $column = 'id', string $order = 'asc'): bool
    {
        foreach ($this->lazy($count, $column, $order) as $model) {
            if ($callback($model) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * 按主键升序分批
     * @param int $count
     * @param callable $callback
     * @param string $column
     * @return bool
     */
    public function chunkById(int $count, callable $callback, string $column = 'id'): bool
    {
        return $this->chunk($count, $callback, $column, 'asc');
    }

    /**
     * @param int $count
     * @param string $order
     * @return string
     */
    protected function assertChunkParams(int $count, string $order): string
    {
        if ($count < 1) {
            throw new QueryException('Chunk count must be greater than zero');
        }

        $order = strtolower($order);

        if (!in_array($order, ['asc', 'desc'], true)) {
            throw new QueryException('Chunk order must be asc or desc');
        }

        return $order;
    }

    /**
     * @param string $column
     * @return string
     */
    protected function chunkKey(string $column): string
    {
        $parts = explode('.', $column);
        return end($parts);
    }

    private function nextChunkCursor(CollectionInterface $rows, array $keys, ?array $previous): array
    {
        $row = $rows->last();
        $values = [];
        foreach ($keys as $key) {
            $lookup = $this->normalizeResultFieldKey($key);
            $value = $this->readResultValue($row, $lookup);
            if ($value === null) {
                throw new QueryException('Missing or null chunk key: ' . $lookup);
            }
            $values[] = $value;
        }

        if ($previous !== null && array_map('strval', $values) === array_map('strval', $previous)) {
            throw new QueryException('Missing or non-advancing chunk key');
        }

        return $values;
    }

    /**
     * 解析游标列与唯一键列，用于稳定分批
     * @param string $column
     * @return array<int, string>
     */
    protected function resolveChunkKeys(string $column): array
    {
        $column = trim($column);
        if ($column === '') {
            throw new QueryException('Chunk column cannot be empty');
        }

        $base = $this->normalizeResultFieldKey($column);
        if ($base === $this->getPrimaryKey()) {
            return [$column];
        }

        $table = $this->resolveChunkTable();
        try {
            $schema = $this->connection->getSchemaInfo($table);
        } catch (Throwable $e) {
            throw new QueryException('Unable to determine unique key for chunk query: ' . $e->getMessage());
        }

        $primaryKey = $schema['primaryKey'] ?? [];
        if (!is_array($primaryKey) || $primaryKey === []) {
            throw new QueryException('Unable to determine unique key for chunk query');
        }

        $keys = [$column];
        $prefix = $this->chunkColumnPrefix($column);
        foreach ($primaryKey as $pkColumn) {
            $pkColumn = (string)$pkColumn;
            $qualified = $prefix !== '' ? $prefix . '.' . $pkColumn : $pkColumn;
            if ($this->normalizeResultFieldKey($qualified) === $base) {
                continue;
            }
            $keys[] = $qualified;
        }

        return $keys;
    }

    /**
     * @return string
     */
    protected function resolveChunkTable(): string
    {
        $table = $this->getTable();
        if (is_array($table)) {
            if (count($table) !== 1) {
                throw new QueryException('Unable to determine unique key for chunk query');
            }
            $key = array_key_first($table);
            $table = is_string($key) ? $key : (string)array_values($table)[0];
        }

        if (!is_string($table) || $table === '' || str_contains($table, '(') || str_contains($table, ',') || str_contains($table, ' ')) {
            throw new QueryException('Unable to determine unique key for chunk query');
        }

        return $table;
    }

    /**
     * @param string $column
     * @return string
     */
    protected function chunkColumnPrefix(string $column): string
    {
        $pos = strrpos($column, '.');
        return $pos === false ? '' : trim(substr($column, 0, $pos), '`"\'');
    }

    /**
     * 构建单批分块查询
     * @param string $column
     * @param string $order
     * @param int $count
     * @param mixed $lastId
     * @return static
     */
    protected function chunkQuery(string $column, string $order, int $count, mixed $lastId): static
    {
        return $this->chunkQueryByKeys([$column], $order, $count, $lastId === null ? null : [$lastId]);
    }

    /**
     * @param array<int, string> $keys
     * @param string $order
     * @param int $count
     * @param array<int, mixed>|null $lastValues
     * @return static
     */
    protected function chunkQueryByKeys(array $keys, string $order, int $count, ?array $lastValues): static
    {
        $query = $this->cloneQuery();
        $query->removeOptions('order');
        foreach ($keys as $key) {
            $query->orderBy($key, $order);
        }
        $query->limit($count);

        if ($lastValues !== null) {
            // 初始 offset 只应用于第一批，后续批次改为游标推进
            $query->removeOptions('offset');
            $where = $this->options['where'] ?? [];
            if ($where) {
                $query->removeOptions('where')->where(fn($group) => $group->setOptions(['where' => $where], true));
            }
            $query->where(function ($group) use ($keys, $lastValues, $order): void {
                foreach ($keys as $index => $key) {
                    $condition = function ($sub) use ($keys, $lastValues, $index, $order): void {
                        for ($i = 0; $i < $index; $i++) {
                            $sub->where($keys[$i], '=', $lastValues[$i]);
                        }
                        $sub->where($keys[$index], $order === 'asc' ? '>' : '<', $lastValues[$index]);
                    };
                    if ($index === 0) {
                        $group->where($condition);
                    } else {
                        $group->orWhere($condition);
                    }
                }
            });
        }

        $this->ensureChunkProjection($query, $keys);

        return $query;
    }

    /**
     * @param self $query
     * @param array<int, string> $keys
     * @return void
     */
    protected function ensureChunkProjection(self $query, array $keys): void
    {
        if (empty($query->getOptions()['field'])) {
            return;
        }

        $existing = [];
        foreach ($query->getOptions()['field'] as $field) {
            if (is_string($field)) {
                $existing[$this->normalizeResultFieldKey($field)] = true;
            }
        }

        foreach ($keys as $key) {
            $normalized = $this->normalizeResultFieldKey($key);
            if (!isset($existing[$normalized])) {
                $query->field($key);
                $existing[$normalized] = true;
            }
        }
    }

    abstract public function get(): mixed;

    abstract public function first(): mixed;

    abstract public function value(string $name, mixed $default = null): mixed;

    /**
     * 将查询字段名/别名归一化为结果集键名
     * @param string $field
     * @return string
     */
    protected function normalizeResultFieldKey(string $field): string
    {
        $field = trim($field);
        if (preg_match('/\s+as\s+[`"\']?([A-Za-z_][A-Za-z0-9_]*)[`"\']?$/i', $field, $match) === 1) {
            return $match[1];
        }
        if (preg_match('/^[`"\']?[A-Za-z_][A-Za-z0-9_`"\']*(?:\.[`"\']?[A-Za-z_][A-Za-z0-9_`"\']*)*\s+(?:as\s+)?[`"\']?([A-Za-z_][A-Za-z0-9_]*)[`"\']?$/i', $field, $match) === 1) {
            return $match[1];
        }
        $field = trim($field, "`\"'");
        $parts = explode('.', $field);
        return trim((string)end($parts), "`\"'");
    }

    /**
     * @param string $field
     * @return bool
     */
    protected function fieldHasExplicitAlias(string $field): bool
    {
        $field = trim($field);
        return preg_match('/\s+as\s+/i', $field) === 1
            || preg_match('/^[`"\']?[A-Za-z_][A-Za-z0-9_`"\']*(?:\.[`"\']?[A-Za-z_][A-Za-z0-9_`"\']*)*\s+[`"\']?[A-Za-z_][A-Za-z0-9_]*[`"\']?$/i', $field) === 1;
    }

    /**
     * @param string $field
     * @return string
     */
    protected function fieldTablePrefix(string $field): string
    {
        $pos = strrpos(trim($field), '.');
        return $pos === false ? '' : trim(substr(trim($field), 0, $pos), '`"\'');
    }

    /**
     * 为取值查询准备投影字段，返回 原始字段 => 结果键 映射
     * @param self $query
     * @param array<int, string> $fields
     * @return array<string, string>
     */
    protected function prepareQueryFields(self $query, array $fields): array
    {
        $fields = array_values(array_filter($fields, fn ($field) => is_string($field) && trim($field) !== ''));
        $keys = [];
        foreach ($fields as $field) {
            $keys[$field] = $this->normalizeResultFieldKey($field);
        }

        if (empty($query->getOptions()['field'])) {
            $uniqueFields = array_values(array_unique($fields));
            $baseCounts = [];
            foreach ($uniqueFields as $field) {
                $base = $keys[$field];
                $baseCounts[$base] = ($baseCounts[$base] ?? 0) + 1;
            }

            $used = [];
            $allKeys = array_values($keys);
            $projection = [];
            foreach ($uniqueFields as $field) {
                $key = $keys[$field];
                if (!$this->fieldHasExplicitAlias($field) && ($baseCounts[$key] > 1 || isset($used[$key]))) {
                    $prefix = $this->fieldTablePrefix($field);
                    $candidate = $prefix !== '' ? $prefix . '_' . $key : $key . '_col';
                    $unique = $candidate;
                    $suffix = 2;
                    while (isset($used[$unique]) || in_array($unique, $allKeys, true)) {
                        $unique = $candidate . '_' . $suffix++;
                    }
                    $projection[] = [$field => $unique];
                    $keys[$field] = $unique;
                    $key = $unique;
                } else {
                    $projection[] = $field;
                }
                $used[$key] = true;
            }
            $query->field($projection);
        }

        return $keys;
    }

    /**
     * @param mixed $data
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    protected function readResultValue(mixed $data, string $key, mixed $default = null): mixed
    {
        if ($data instanceof Model) {
            $raw = $data->getData();
            return array_key_exists($key, $raw) ? $data->getAttribute($key) : $default;
        }
        if (is_array($data)) {
            return array_key_exists($key, $data) ? $data[$key] : $default;
        }
        if (is_object($data) && isset($data->{$key})) {
            return $data->{$key};
        }
        return $default;
    }

    /**
     * BaseQuery __call.
     * @param string $method
     * @param array $args
     * @return mixed
     */
    public function __call(string $method, array $args)
    {
        if (strtolower(substr($method, 0, 6)) == 'findby') {
            // 根据某个字段获取记录
            $field = Str::snake(substr($method, 6));
            return $this->where($field, '=', $args[0])->first();
        } else if (strtolower(substr($method, 0, 9)) == 'minefield') {
            // 根据某个字段获取记录的某个值
            $name = Str::snake(substr($method, 9));
            return $this->where($name, '=', $args[0])->value($args[1]);
        } else if (strtolower(substr($method, 0, 7)) == 'orwhere') {
            // orWhere查询
            $name = Str::snake(substr($method, 7));
            array_unshift($args, $name);
            return call_user_func_array([$this, 'orWhere'], $args);
        } else if (strtolower(substr($method, 0, 5)) == 'where') {
            // where查询
            $name = Str::snake(substr($method, 5));
            array_unshift($args, $name);
            return call_user_func_array([$this, 'where'], $args);
        }

        throw new RuntimeException('method not exist:' . static::class . '->' . $method);
    }
}
