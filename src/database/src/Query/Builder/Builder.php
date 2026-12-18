<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Builder;

use Closure;
use Larmias\Contracts\Arrayable;
use Larmias\Database\Contracts\BuilderInterface;
use Larmias\Database\Contracts\ExpressionInterface;
use Larmias\Database\Contracts\SqlPrepareInterface;
use Larmias\Database\Entity\SqlPrepare;
use Larmias\Database\Exceptions\QueryException;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_shift;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function Larmias\Support\is_empty;
use function preg_match;
use function preg_split;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function strtoupper;
use function trim;

abstract class Builder implements BuilderInterface
{
    /**
     * 查询语句.
     */
    protected string $selectSql = 'SELECT<DISTINCT> <FIELD> FROM <TABLE><FORCE><JOIN><WHERE><GROUP><HAVING><UNION><ORDER><LIMIT> <LOCK><COMMENT>';

    /**
     * 新增语句.
     */
    protected string $insertSql = 'INSERT INTO <TABLE>(<FIELD>) VALUES (<DATA>) <COMMENT>';

    /**
     * 批量新增语句.
     */
    protected string $insertAllSql = 'INSERT INTO <TABLE>(<FIELD>) VALUES <DATA> <COMMENT>';

    /**
     * 修改语句.
     */
    protected string $updateSql = 'UPDATE <TABLE> SET <SET><JOIN><WHERE><ORDER><LIMIT> <LOCK><COMMENT>';

    /**
     * 删除语句.
     */
    protected string $deleteSql = 'DELETE FROM <TABLE><JOIN><WHERE><ORDER><LIMIT> <LOCK><COMMENT>';

    /**
     * 绑定的参数.
     * @var array<mixed>
     */
    protected array $bindings = [];

    /**
     * 绑定参数.
     */
    public function bind(mixed $value): void
    {
        if (is_array($value)) {
            $this->bindings = array_merge($this->bindings, $value);
        } else {
            $this->bindings[] = $value;
        }
    }

    /**
     * 新增.
     * @param array<mixed> $options
     */
    public function insert(array $options): SqlPrepareInterface
    {
        $data = $options['data'] ?? [];

        if (empty($data)) {
            throw new QueryException('Insert data cannot be empty');
        }

        $fields = array_keys($data);
        $sql = str_replace(['<TABLE>', '<FIELD>', '<DATA>', '<COMMENT>'], [
            $this->parseTable($options['table'], $options['alias'] ?? []),
            implode(',', array_map(fn ($field) => $this->escapeField($field), $fields)),
            rtrim(str_repeat('?,', count($data)), ','),
            $this->parseComment($options['comment'] ?? ''),
        ], $this->insertSql);
        $this->bind(array_values($data));
        return $this->createSqlPrepare($sql);
    }

    /**
     * 批量新增.
     * @param array<mixed> $options
     */
    public function insertAll(array $options): SqlPrepareInterface
    {
        $data = $options['data'] ?? [];

        if (empty($data)) {
            throw new QueryException('Insert data cannot be empty');
        }

        $fields = null;
        $rows = [];
        $rowIndex = 0;
        foreach ($data as $item) {
            ++$rowIndex;
            if (! is_array($item)) {
                throw new QueryException(sprintf('Insert row %d must be an array', $rowIndex));
            }
            if ($item === []) {
                throw new QueryException(sprintf('Insert row %d cannot be empty', $rowIndex));
            }
            $keys = array_keys($item);
            if ($fields === null) {
                foreach ($keys as $key) {
                    if (! is_string($key)) {
                        throw new QueryException(sprintf('Insert row %d must use string field names', $rowIndex));
                    }
                }
                $fields = $keys;
            }

            $values = [];
            foreach ($fields as $field) {
                if (! array_key_exists($field, $item)) {
                    throw new QueryException(sprintf(
                        'Insert row %d field mismatch: expected [%s], got [%s]',
                        $rowIndex,
                        implode(',', $fields),
                        implode(',', array_map('strval', $keys))
                    ));
                }
                $values[] = $item[$field];
            }

            if (count($keys) !== count($fields)) {
                throw new QueryException(sprintf(
                    'Insert row %d field mismatch: expected [%s], got [%s]',
                    $rowIndex,
                    implode(',', $fields),
                    implode(',', array_map('strval', $keys))
                ));
            }

            $rows[] = $values;
        }

        $sqlValues = [];
        foreach ($rows as $values) {
            $sqlValues[] = sprintf('(%s)', rtrim(str_repeat('?,', count($values)), ','));
            $this->bind($values);
        }
        $sql = str_replace(['<TABLE>', '<FIELD>', '<DATA>', '<COMMENT>'], [
            $this->parseTable($options['table']),
            implode(',', array_map(fn ($field) => $this->escapeField($field), $fields)),
            implode(',', $sqlValues),
            $this->parseComment($options['comment'] ?? ''),
        ], $this->insertAllSql);
        return $this->createSqlPrepare($sql);
    }

    /**
     * 修改.
     * @param array<mixed> $options
     */
    public function update(array $options): SqlPrepareInterface
    {
        $sql = str_replace(['<TABLE>', '<SET>', '<JOIN>', '<WHERE>', '<ORDER>', '<LIMIT>', '<LOCK>', '<COMMENT>'], [
            $this->parseTable($options['table']),
            $this->parseUpdateSet($options['data'], $options['incr'] ?? []),
            $this->parseJoin($options['join'] ?? [], $options['alias'] ?? []),
            $where = $this->parseWhere($options['where'] ?? []),
            $this->parseOrder($options['order'] ?? []),
            $this->parseLimit($options['limit'] ?? null, $options['offset'] ?? null),
            $this->parseLock($options['lock'] ?? ''),
            $this->parseComment($options['comment'] ?? ''),
        ], $this->updateSql);

        if (empty($where)) {
            throw new QueryException('Update condition cannot be empty');
        }

        return $this->createSqlPrepare($sql);
    }

    /**
     * 删除.
     * @param array<mixed> $options
     */
    public function delete(array $options): SqlPrepareInterface
    {
        $sql = str_replace(['<TABLE>', '<JOIN>', '<WHERE>', '<ORDER>', '<LIMIT>', '<LOCK>', '<COMMENT>'], [
            $this->parseTable($options['table']),
            $this->parseJoin($options['join'] ?? [], $options['alias'] ?? []),
            $where = $this->parseWhere($options['where'] ?? []),
            $this->parseOrder($options['order'] ?? []),
            $this->parseLimit($options['limit'] ?? null, $options['offset'] ?? null),
            $this->parseLock($options['lock'] ?? ''),
            $this->parseComment($options['comment'] ?? ''),
        ], $this->deleteSql);

        if (empty($where)) {
            throw new QueryException('Delete condition cannot be empty');
        }

        return $this->createSqlPrepare($sql);
    }

    /**
     * 查询.
     * @param array<mixed> $options
     */
    public function select(array $options): SqlPrepareInterface
    {
        $subject = [
            $this->parseDistinct($options['distinct'] ?? false),
            $this->parseField($options['field'] ?? []),
            $this->parseTable($options['table'] ?? '', $options['alias'] ?? []),
            $this->parseForceIndex($options['forceIndex'] ?? ''),
            $this->parseJoin($options['join'] ?? [], $options['alias'] ?? []),
            $this->parseWhere($options['where'] ?? []),
            $this->parseGroup($options['group'] ?? []),
            $this->parseHaving($options['having'] ?? []),
            $this->parseUnion($options['union'] ?? []),
            $this->parseOrder($options['order'] ?? []),
            $this->parseLimit($options['limit'] ?? null, $options['offset'] ?? null),
            $this->parseLock($options['lock'] ?? ''),
            $this->parseComment($options['comment'] ?? ''),
        ];
        $sql = str_replace(['<DISTINCT>', '<FIELD>', '<TABLE>', '<FORCE>', '<JOIN>', '<WHERE>', '<GROUP>', '<HAVING>', '<UNION>', '<ORDER>', '<LIMIT>', '<LOCK>', '<COMMENT>'], $subject, $this->selectSql);
        return $this->createSqlPrepare($sql);
    }

    /**
     * 聚合查询.
     */
    public function aggregate(string $type, string $field, string $name): string
    {
        $type = strtoupper($type);
        if (! in_array($type, ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'], true)) {
            throw new QueryException('Unsupported aggregate type');
        }

        return sprintf('%s(%s)', $type, $this->escapeField($field)) . ' ' . $this->escapeField($name);
    }

    /**
     * 创建SQL预处理.
     */
    public function createSqlPrepare(string $sql): SqlPrepareInterface
    {
        $sqlPrepare = new SqlPrepare($sql, $this->bindings);
        $this->bindings = [];
        return $sqlPrepare;
    }

    /**
     * 解析字段.
     * @param array<mixed> $fields
     */
    public function parseField(array $fields): string
    {
        $values = [];
        foreach ($fields as $field) {
            if ($field instanceof ExpressionInterface) {
                $values[] = $this->parseExpression($field);
            } else {
                if (! is_array($field)) {
                    $field = explode(',', (string) $field);
                }
                foreach ($field as $key => $value) {
                    if (is_numeric($key)) {
                        $values[] = $this->buildAlias($value);
                    } else {
                        $values[] = $this->buildAlias($key, $value);
                    }
                }
            }
        }

        return empty($values) ? '*' : implode(',', $values);
    }

    /**
     * 解析表名.
     * @param array<mixed>|string $table
     * @param array<mixed> $alias
     */
    public function parseTable(array|string $table, array $alias = []): string
    {
        if (is_array($table)) {
            $values = [];
            foreach ($table as $key => $val) {
                if (is_numeric($key)) {
                    $values[] = $this->parseTable((string) $val, $alias);
                } else {
                    $values[] = $this->buildAlias($key, $val);
                }
            }
            return implode(',', $values);
        }

        return $this->buildAlias($table, $alias[$table] ?? '');
    }

    /**
     * 解析修改字段.
     * @param array<mixed> $data
     * @param array<mixed> $incr
     */
    public function parseUpdateSet(array $data, array $incr): string
    {
        if (empty($data) && empty($incr)) {
            throw new QueryException('Update data cannot be empty');
        }

        $fields = array_keys($data);
        $this->bind(array_values($data));
        $set = array_map(fn ($field) => $this->escapeField($field) . ' = ?', $fields);
        foreach ($incr as $item) {
            [$field, $value] = $item;
            if ($value != 0) {
                $field = $this->escapeField($field);
                $set[] = sprintf('%s = %s %s ?', $field, $field, $value > 0 ? '+' : '-');
                $this->bind(abs($value));
            }
        }

        return implode(',', $set);
    }

    /**
     * 解析JOIN.
     * @param array<mixed> $joins
     * @param array<mixed> $alias
     */
    public function parseJoin(array $joins, array $alias = []): string
    {
        $values = [];
        foreach ($joins as $join) {
            [$table, $on, $type] = $join;
            $table = $this->parseTable($table, $alias);

            if ($on instanceof ExpressionInterface) {
                $condition = $this->parseExpression($on);
            } elseif ($on instanceof Closure) {
                $condition = $this->parseWhere($on()->getOptions()['where'], false);
            } elseif (is_array($on)) {
                if (count($on) == 2) {
                    $val = $on[1];
                    $on[1] = '=';
                    $on[2] = $val;
                }
                $condition = $this->escapeField($on[0]) . ' ' . $this->validateOperator($on[1]) . ' ' . $this->escapeField($on[2]);
            } else {
                $condition = $on;
            }

            $values[] = $this->buildJoin($table, $condition, $this->validateJoinType($type));
        }
        return implode('', $values);
    }

    /**
     * 解析WHERE.
     * @param array<mixed> $where
     */
    public function parseWhere(array $where, bool $firstLogic = true): string
    {
        $values = [];

        foreach ($this->normalizeWhere($where) as [$logic, $whereItem]) {
            $condition = $this->parseWhereItem($whereItem);

            if (is_empty($condition)) {
                continue;
            }

            if (empty($values)) {
                $values[] = $firstLogic ? $this->buildWhere($condition) : $this->buildWhereLogic($condition, '');
            } else {
                $values[] = $this->buildWhereLogic($condition, $logic);
            }
        }

        return implode('', $values);
    }

    /**
     * 解析分组查询.
     * @param array<mixed> $groups
     */
    public function parseGroup(array $groups): string
    {
        $values = [];
        foreach ($groups as $group) {
            if ($group instanceof ExpressionInterface) {
                $values[] = $this->parseExpression($group);
            } elseif (is_array($group)) {
                foreach ($group as $item) {
                    $values[] = $this->escapeField($item);
                }
            } else {
                $values[] = $this->escapeField((string) $group);
            }
        }

        if (empty($values)) {
            return '';
        }

        return $this->buildGroup(implode(',', $values));
    }

    /**
     * 解析排序查询.
     * @param array<mixed> $orders
     */
    public function parseOrder(array $orders): string
    {
        $values = [];

        foreach ($orders as $order) {
            if ($order instanceof ExpressionInterface) {
                $values[] = $this->parseExpression($order);
            } elseif (is_array($order)) {
                foreach ($order as $key => $value) {
                    $direction = $this->normalizeOrderDirection((string) $value);
                    $fields = $this->parseOrderFields((string) $key);
                    $values[] = implode(',', $fields) . ' ' . $direction;
                }
            } else {
                $values[] = $this->parseOrderItem((string) $order);
            }
        }

        if (empty($values)) {
            return '';
        }

        return $this->buildOrder(implode(',', $values));
    }

    /**
     * 解析HAVING.
     * @param array<mixed> $having
     */
    public function parseHaving(array $having): string
    {
        $values = [];
        foreach ($this->normalizeHaving($having) as [$logic, $item]) {
            if ($item instanceof ExpressionInterface) {
                $value = $this->parseExpression($item);
            } else {
                $value = (string) $item;
            }
            $values[] = empty($values) ? $this->buildHaving($value) : $this->buildHavingLogic($value, $logic);
        }
        return implode('', $values);
    }

    /**
     * 解析UNION.
     * @param array<mixed> $union
     */
    public function parseUnion(array $union): string
    {
        if (empty($union)) {
            return '';
        }

        $type = $union['type'];
        $sql = [];

        foreach ($union['list'] as $u) {
            if ($u instanceof Closure) {
                // SQLite 等方言不接受 UNION ( SELECT ... ) 的括号，这里不加
                $sql[] = $type . ' ' . $this->parseClosure($u, false);
            } elseif (is_string($u)) {
                $sql[] = $type . ' ( ' . $u . ' )';
            }
        }

        return ' ' . implode(' ', $sql);
    }

    /**
     * 解析Distinct.
     */
    public function parseDistinct(bool $distinct): string
    {
        return ! empty($distinct) ? ' DISTINCT' : '';
    }

    /**
     * 解析Lock.
     */
    public function parseLock(string $lockType): string
    {
        $value = match ($lockType) {
            'lockForUpdate' => 'FOR UPDATE',
            'sharedLock' => 'LOCK IN SHARE MODE',
            default => '',
        };

        return empty($value) ? '' : ' ' . trim($value) . ' ';
    }

    /**
     * 解析FORCE INDEX.
     * @param array<mixed>|string $index
     */
    public function parseForceIndex(array|string $index): string
    {
        if (empty($index)) {
            return '';
        }

        if (is_array($index)) {
            $index = implode(',', array_map(fn ($item) => $this->escapeField((string) $item), $index));
        } else {
            $index = $this->escapeField($index);
        }

        return sprintf(' FORCE INDEX ( %s ) ', $index);
    }

    /**
     * 解析COMMENT.
     */
    public function parseComment(string $comment): string
    {
        $comment = str_replace(['/*', '*/', "\0"], '', $comment);
        return ! empty($comment) ? ' /* ' . $comment . ' */' : '';
    }

    /**
     * 解析LIMIT.
     */
    public function parseLimit(?int $limit, ?int $offset = null): string
    {
        if ($limit === null && ! $offset) {
            return '';
        }

        if (($limit !== null && $limit < 0) || ($offset !== null && $offset < 0)) {
            throw new QueryException('Limit and offset cannot be negative');
        }

        if (! $offset) {
            $this->bind($limit);
            return $this->buildLimit('?');
        }

        if ($limit === null) {
            // 只限制偏移时 MySQL 没有专门的语法，按官方文档用一个足够大的行数表示到结果集末尾
            $this->bind($offset);
            return $this->buildLimit('18446744073709551615', '?');
        }

        $this->bind([$offset, $limit]);

        return $this->buildLimit('?', '?');
    }

    /**
     * 解析WHERE ITEM.
     */
    public function parseWhereItem(mixed $where): string
    {
        if (is_string($where)) {
            return $where;
        }

        if ($where instanceof ExpressionInterface) {
            return $this->parseExpression($where);
        }

        if ($where instanceof Closure) {
            $subWhere = $this->parseWhere($where()->getOptions()['where'], false);
            return $subWhere ? '( ' . $subWhere . ' )' : '';
        }

        return $this->parseWhereOp($where);
    }

    /**
     * 解析WHERE OP.
     * @param array<mixed> $where
     */
    public function parseWhereOp(array $where): string
    {
        if (count($where) === 2 && is_string($where[0]) && in_array(strtoupper(trim($where[0])), ['EXISTS', 'NOT EXISTS'], true)) {
            return $this->parseWhereExists($where[1], strtoupper(trim($where[0])));
        }

        [$field, $op] = $where;
        $value = $where[2] ?? null;
        $field = $this->escapeField($field);
        [$op, $value] = $this->optimize($op, $value);
        $op = $this->validateOperator($op);

        switch ($op) {
            case 'NULL':
            case 'IS NULL':
                return $this->buildWhereNull($field);
            case 'NOT NULL':
            case 'IS NOT NULL':
                return $this->buildWhereNotNull($field);
            case 'IN':
            case 'NOT IN':
                return $this->parseWhereIn($field, $value, $op);
            case 'BETWEEN':
            case 'NOT BETWEEN':
                return $this->parseWereBetween($field, $value, $op);
            case 'LIKE':
            case 'NOT LIKE':
                return $this->parseWhereLike($field, $value, $op);
            case 'EXISTS':
            case 'NOT EXISTS':
                return $this->parseWhereExists($value, $op);
            case 'COLUMN':
                return $this->parseWhereColumn($field, $value);
            default:
                $val = '?';
                if ($value instanceof Closure) {
                    $val = $this->parseClosure($value);
                } else {
                    $this->bind($value);
                }
                return sprintf('%s %s %s', $field, $op, $val);
        }
    }

    /**
     * 优化操作符和操作值
     * @return array<mixed>
     */
    public function optimize(string $op, mixed $value): array
    {
        $op = trim(strtoupper($op));

        switch ($op) {
            case '=':
            case '!=':
            case '<>':
                if ($value === null) {
                    $op = $op == '=' ? 'NULL' : 'NOT NULL';
                } elseif (is_array($value) || $value instanceof Arrayable) {
                    $op = $op == '=' ? 'IN' : 'NOT IN';
                    return $this->optimize($op, $value);
                }
                break;
            case 'IN':
            case 'NOT IN':
                if (! $value instanceof Closure) {
                    $value = $this->valueToArray($value);

                    if (count($value) === 1) {
                        $only = array_values($value)[0];

                        if ($only === null) {
                            $op = $op === 'IN' ? 'NULL' : 'NOT NULL';
                            $value = null;
                        } else {
                            $op = $op === 'IN' ? '=' : '<>';
                            $value = $only;
                        }
                    }
                }
                break;
        }

        return [$op, $value];
    }

    /**
     * 转数组.
     * @return array<mixed>
     */
    public function valueToArray(mixed $value): array
    {
        if (is_empty($value)) {
            return [];
        }

        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            return explode(',', $value);
        }

        if ($value instanceof Arrayable) {
            return $value->toArray();
        }

        return [$value];
    }

    /**
     * 解析原生表达式.
     */
    public function parseExpression(ExpressionInterface $expression): string
    {
        $this->bind($expression->getBindings());
        return $expression->getValue();
    }

    /**
     * 构建字段别名.
     */
    public function buildAlias(string $field, string $alias = ''): string
    {
        if (empty($alias)) {
            return $this->escapeField($field);
        }

        return sprintf('%s AS %s', $this->escapeField($field), $this->escapeField($alias));
    }

    /**
     * 构建WHERE.
     */
    public function buildWhere(string $condition = ''): string
    {
        return ' WHERE ' . $condition;
    }

    public function buildWhereLogic(string $condition = '', string $logic = 'AND'): string
    {
        return sprintf('%s%s%s', empty($logic) ? '' : ' ', empty($logic) ? '' : $logic . ' ', $condition);
    }

    public function buildHaving(string $condition = ''): string
    {
        return ' Having ' . $condition;
    }

    public function buildHavingLogic(string $condition = '', string $logic = 'AND'): string
    {
        return sprintf(' %s %s', $logic, $condition);
    }

    public function buildJoin(string $table, string $condition, string $joinType = 'INNER'): string
    {
        return sprintf(' %s JOIN %s ON %s', strtoupper($joinType), $table, $condition);
    }

    public function buildGroup(string $value): string
    {
        return sprintf(' GROUP BY %s', $value);
    }

    public function buildOrder(string $value): string
    {
        return sprintf(' ORDER BY %s', $value);
    }

    /**
     * 构建LIMIT.
     */
    public function buildLimit(string $limit, ?string $offset = null): string
    {
        return ' LIMIT ' . ($offset ? ($offset . ',' . $limit) : $limit);
    }

    /**
     * 构建WHERE NULL.
     */
    public function buildWhereNull(string $field): string
    {
        return $field . ' IS NULL';
    }

    /**
     * 构建WHERE NOT NULL.
     */
    public function buildWhereNotNull(string $field): string
    {
        return $field . ' IS NOT NULL';
    }

    /**
     * 构建语句WHERE IN.
     */
    public function buildWhereIn(string $field, string $value, string $op = 'IN'): string
    {
        return sprintf('%s %s (%s)', $field, $op, $value);
    }

    /**
     * @param array<mixed> $value
     */
    public function buildWhereBetween(string $field, array $value, string $op = 'BETWEEN'): string
    {
        return sprintf('%s %s %s AND %s', $field, $op, $value[0], $value[1]);
    }

    public function buildWhereLike(string $field, string $value, string $op = 'LIKE'): string
    {
        return sprintf('%s %s %s', $field, $op, $value);
    }

    public function buildWhereExists(string $value, string $op = 'EXISTS'): string
    {
        return sprintf('%s ( %s )', $op, $value);
    }

    public function buildWhereColumn(string $field, string $op, string $value): string
    {
        return sprintf('(%s %s %s)', $field, $op, $value);
    }

    /**
     * 转义字段.
     */
    abstract public function escapeField(string $field): string;

    /**
     * @return array<int, mixed>
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }

    /**
     * @param array<int, mixed> $bindings
     */
    public function setBindings(array $bindings): self
    {
        $this->bindings = $bindings;
        return $this;
    }

    /**
     * 归一化 where 结构（支持有序结构 {logic, condition} 与旧的按 logic 分组结构）.
     * @param array<mixed> $where
     * @return array<mixed>
     */
    protected function normalizeWhere(array $where): array
    {
        $items = [];

        foreach ($where as $key => $value) {
            if (is_string($key)) {
                foreach ((array) $value as $condition) {
                    $items[] = [strtoupper($key), $condition];
                }
                continue;
            }

            if (is_array($value) && array_key_exists('condition', $value)) {
                $items[] = [strtoupper((string) ($value['logic'] ?? 'AND')), $value['condition']];
                continue;
            }

            $items[] = ['AND', $value];
        }

        return $items;
    }

    /**
     * 归一化 having 结构（支持有序结构 {logic, condition} 与旧的按 logic 分组结构）.
     * @param array<mixed> $having
     * @return array<mixed>
     */
    protected function normalizeHaving(array $having): array
    {
        $items = [];
        foreach ($having as $key => $value) {
            if (is_string($key)) {
                foreach ((array) $value as $condition) {
                    $items[] = [strtoupper($key), $condition];
                }
                continue;
            }
            if (is_array($value) && array_key_exists('condition', $value)) {
                $items[] = [strtoupper((string) ($value['logic'] ?? 'AND')), $value['condition']];
                continue;
            }
            $items[] = ['AND', $value];
        }
        return $items;
    }

    /**
     * 解析WHERE IN.
     */
    protected function parseWhereIn(string $field, mixed $value, string $op = 'IN'): string
    {
        if ($value instanceof Closure) {
            return $this->buildWhereIn($field, $this->parseClosure($value, false), $op);
        }

        if (is_empty($value)) {
            return $op === 'IN' ? '1 = 0' : '1 = 1';
        }

        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if ($this->isIntegerList($value)) {
            return $this->buildWhereIn($field, implode(',', $value), $op);
        }

        $this->bind($value);

        return $this->buildWhereIn($field, rtrim(str_repeat('?,', count($value)), ','), $op);
    }

    /**
     * 是否全部为整数（可安全内联，减少绑定数量）.
     * @param array<mixed> $value
     */
    protected function isIntegerList(array $value): bool
    {
        foreach ($value as $item) {
            if (! is_int($item)) {
                return false;
            }
        }

        return ! empty($value);
    }

    /**
     * 解析WHERE BETWEEN.
     */
    protected function parseWereBetween(string $field, mixed $value, string $op = 'BETWEEN'): string
    {
        if (is_string($value)) {
            $value = str_contains($value, ',') ? explode(',', $value) : [$value];
        }

        if (! is_array($value) || count($value) !== 2) {
            throw new QueryException('Between value must contain exactly two items');
        }

        $this->bind($value);

        return $this->buildWhereBetween($field, ['?', '?'], $op);
    }

    /**
     * 解析WHERE LIKE.
     */
    protected function parseWhereLike(string $field, mixed $value, string $op = 'LIKE'): string
    {
        $this->bind($value);
        return $this->buildWhereLike($field, '?', $op);
    }

    /**
     * 解析WHERE EXISTS.
     */
    protected function parseWhereExists(mixed $value, string $op = 'EXISTS'): string
    {
        if ($value instanceof Closure) {
            $value = $this->parseClosure($value, false);
        }

        if (! is_string($value) || $value === '') {
            throw new QueryException('Exists value must be a non-empty SQL string or query closure');
        }

        return $this->buildWhereExists($value, $op);
    }

    /**
     * 解析WHERE 字段比对.
     */
    protected function parseWhereColumn(string $field, mixed $value): string
    {
        return $this->buildWhereColumn(
            $this->escapeColumnIdentifier($field),
            $this->validateOperator($value[0]),
            $this->escapeField($value[1])
        );
    }

    /**
     * 仅对普通标识符转义，保留原生表达式.
     */
    protected function escapeColumnIdentifier(string $field): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/', trim($field))
            ? $this->escapeField($field)
            : $field;
    }

    /**
     * 解析单个排序片段（支持 "field" 与 "field DESC"）.
     */
    protected function parseOrderItem(string $order): string
    {
        $parts = [];

        foreach (explode(',', $order) as $item) {
            $item = trim($item);

            if ($item === '') {
                continue;
            }

            $segments = preg_split('/\s+/', $item);
            $field = (string) array_shift($segments);
            $direction = $segments[0] ?? null;

            $parts[] = $this->escapeField($field)
                . ($direction === null ? '' : ' ' . $this->normalizeOrderDirection($direction));
        }

        return implode(',', $parts);
    }

    /**
     * 解析排序字段（支持 "a,b"）.
     * @return array<mixed>
     */
    protected function parseOrderFields(string $fields): array
    {
        $values = [];

        foreach (explode(',', $fields) as $field) {
            $field = trim($field);

            if ($field !== '') {
                $values[] = $this->escapeField($field);
            }
        }

        return $values;
    }

    /**
     * 解析闭包构建子SQL.
     */
    protected function parseClosure(Closure $closure, bool $sub = true): string
    {
        $query = $closure();
        $sqlPrepare = $query->buildPrepare();

        $this->bind($sqlPrepare->getBindings());

        $sql = $sqlPrepare->getSql();

        return $sub ? '( ' . $sql . ' )' : $sql;
    }

    protected function validateOperator(string $operator): string
    {
        $operator = trim(strtoupper($operator));
        $allowed = [
            '=', '!=', '<>', '<', '>', '<=', '>=', '<=>',
            'LIKE', 'NOT LIKE',
            'IN', 'NOT IN',
            'BETWEEN', 'NOT BETWEEN',
            'NULL', 'IS NULL', 'NOT NULL', 'IS NOT NULL',
            'EXISTS', 'NOT EXISTS',
            'COLUMN',
        ];

        if (! in_array($operator, $allowed, true)) {
            throw new QueryException(sprintf('Unsupported where operator [%s]', $operator));
        }

        return $operator;
    }

    protected function normalizeOrderDirection(string $direction): string
    {
        $direction = strtoupper(trim($direction));
        return match ($direction) {
            'ASC', 'DESC' => $direction,
            default => throw new QueryException(sprintf('Unsupported order direction [%s]', $direction)),
        };
    }

    protected function validateJoinType(string $type): string
    {
        $type = strtoupper(trim($type));
        $allowed = ['INNER', 'LEFT', 'RIGHT', 'FULL', 'CROSS', 'LEFT OUTER', 'RIGHT OUTER', 'FULL OUTER'];

        if (! in_array($type, $allowed, true)) {
            throw new QueryException(sprintf('Unsupported join type [%s]', $type));
        }

        return $type;
    }

    protected function validateIdentifierSegment(string $segment): string
    {
        $segment = trim($segment);
        if ($segment === '' || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment)) {
            throw new QueryException(sprintf('Invalid identifier [%s]', $segment));
        }

        return $segment;
    }
}
