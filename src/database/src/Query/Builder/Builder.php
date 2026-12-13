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
use function array_keys;
use function array_map;
use function array_shift;
use function array_values;
use function count;
use function current;
use function in_array;
use function explode;
use function implode;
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
     * 查询语句
     * @var string
     */
    protected string $selectSql = 'SELECT<DISTINCT> <FIELD> FROM <TABLE><FORCE><JOIN><WHERE><GROUP><HAVING><UNION><ORDER><LIMIT> <LOCK><COMMENT>';

    /**
     * 新增语句
     * @var string
     */
    protected string $insertSql = 'INSERT INTO <TABLE>(<FIELD>) VALUES (<DATA>) <COMMENT>';

    /**
     * 批量新增语句
     * @var string
     */
    protected string $insertAllSql = 'INSERT INTO <TABLE>(<FIELD>) VALUES <DATA> <COMMENT>';

    /**
     * 修改语句
     * @var string
     */
    protected string $updateSql = 'UPDATE <TABLE> SET <SET><JOIN><WHERE><ORDER><LIMIT> <LOCK><COMMENT>';

    /**
     * 删除语句
     * @var string
     */
    protected string $deleteSql = 'DELETE FROM <TABLE><JOIN><WHERE><ORDER><LIMIT> <LOCK><COMMENT>';

    /**
     * 绑定的参数
     * @var array
     */
    protected array $bindings = [];

    /**
     * 绑定参数
     * @param mixed $value
     * @return void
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
     * 新增
     * @param array $options
     * @return SqlPrepareInterface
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
            implode(',', array_map(fn($field) => $this->escapeField($field), $fields)),
            rtrim(str_repeat("?,", count($data)), ','),
            $this->parseComment($options['comment'] ?? '')
        ], $this->insertSql);
        $this->bind(array_values($data));
        return $this->createSqlPrepare($sql);
    }

    /**
     * 批量新增
     * @param array $options
     * @return SqlPrepareInterface
     */
    public function insertAll(array $options): SqlPrepareInterface
    {
        $data = $options['data'] ?? [];

        if (empty($data)) {
            throw new QueryException('Insert data cannot be empty');
        }

        $fields = array_keys(current($data));
        $sqlValues = [];
        foreach ($data as $item) {
            $values = array_values($item);
            $sqlValues[] = sprintf('(%s)', rtrim(str_repeat("?,", count($values)), ','));
            $this->bind($values);
        }
        $sql = str_replace(['<TABLE>', '<FIELD>', '<DATA>', '<COMMENT>'], [
            $this->parseTable($options['table']),
            implode(',', array_map(fn($field) => $this->escapeField($field), $fields)),
            implode(',', $sqlValues),
            $this->parseComment($options['comment'] ?? '')
        ], $this->insertAllSql);
        return $this->createSqlPrepare($sql);
    }

    /**
     * 修改
     * @param array $options
     * @return SqlPrepareInterface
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
     * 删除
     * @param array $options
     * @return SqlPrepareInterface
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
     * 查询
     * @param array $options
     * @return SqlPrepareInterface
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
     * 聚合查询
     * @param string $type
     * @param string $field
     * @param string $name
     * @return string
     */
    public function aggregate(string $type, string $field, string $name): string
    {
        $type = strtoupper($type);
        if (!in_array($type, ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'], true)) {
            throw new QueryException('Unsupported aggregate type');
        }

        return sprintf('%s(%s)', $type, $this->escapeField($field)) . ' ' . $this->escapeField($name);
    }

    /**
     * 创建SQL预处理
     * @param string $sql
     * @return SqlPrepareInterface
     */
    public function createSqlPrepare(string $sql): SqlPrepareInterface
    {
        $sqlPrepare = new SqlPrepare($sql, $this->bindings);
        $this->bindings = [];
        return $sqlPrepare;
    }

    /**
     * 解析字段
     * @param array $fields
     * @return string
     */
    public function parseField(array $fields): string
    {
        $values = [];
        foreach ($fields as $field) {
            if ($field instanceof ExpressionInterface) {
                $values[] = $this->parseExpression($field);
            } else {
                if (!is_array($field)) {
                    $field = explode(',', (string)$field);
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
     * 解析表名
     * @param string|array $table
     * @param array $alias
     * @return string
     */
    public function parseTable(string|array $table, array $alias = []): string
    {
        if (is_array($table)) {
            $values = [];
            foreach ($table as $key => $val) {
                if (is_numeric($key)) {
                    $values[] = $this->parseTable((string)$val, $alias);
                } else {
                    $values[] = $this->buildAlias($key, $val);
                }
            }
            return implode(',', $values);
        }

        return $this->buildAlias($table, $alias[$table] ?? '');
    }

    /**
     * 解析修改字段
     * @param array $data
     * @param array $incr
     * @return string
     */
    public function parseUpdateSet(array $data, array $incr): string
    {
        if (empty($data) && empty($incr)) {
            throw new QueryException('Update data cannot be empty');
        }

        $fields = array_keys($data);
        $this->bind(array_values($data));
        $set = array_map(fn($field) => $this->escapeField($field) . ' = ?', $fields);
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
     * 解析JOIN
     * @param array $joins
     * @param array $alias
     * @return string
     */
    public function parseJoin(array $joins, array $alias = []): string
    {
        $values = [];
        foreach ($joins as $join) {
            [$table, $on, $type] = $join;
            $table = $this->parseTable($table, $alias);

            if ($on instanceof ExpressionInterface) {
                $condition = $this->parseExpression($on);
            } else if ($on instanceof Closure) {
                $condition = $this->parseWhere($on()->getOptions()['where'], false);
            } else if (is_array($on)) {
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
     * 解析WHERE
     * @param array $where
     * @param bool $firstLogic
     * @return string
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
     * 归一化 where 结构（支持有序结构 {logic, condition} 与旧的按 logic 分组结构）
     * @param array $where
     * @return array
     */
    protected function normalizeWhere(array $where): array
    {
        $items = [];

        foreach ($where as $key => $value) {
            if (is_string($key)) {
                foreach ((array)$value as $condition) {
                    $items[] = [strtoupper($key), $condition];
                }
                continue;
            }

            if (is_array($value) && array_key_exists('condition', $value)) {
                $items[] = [strtoupper((string)($value['logic'] ?? 'AND')), $value['condition']];
                continue;
            }

            $items[] = ['AND', $value];
        }

        return $items;
    }

    /**
     * 解析分组查询
     * @param array $groups
     * @return string
     */
    public function parseGroup(array $groups): string
    {
        $values = [];
        foreach ($groups as $group) {
            if ($group instanceof ExpressionInterface) {
                $values[] = $this->parseExpression($group);
            } else if (is_array($group)) {
                foreach ($group as $item) {
                    $values[] = $this->escapeField($item);
                }
            } else {
                $values[] = $this->escapeField((string)$group);
            }
        }

        if (empty($values)) {
            return '';
        }

        return $this->buildGroup(implode(',', $values));
    }

    /**
     * 解析排序查询
     * @param array $orders
     * @return string
     */
    public function parseOrder(array $orders): string
    {
        $values = [];

        foreach ($orders as $order) {
            if ($order instanceof ExpressionInterface) {
                $values[] = $this->parseExpression($order);
            } else if (is_array($order)) {
                foreach ($order as $key => $value) {
                    $direction = $this->normalizeOrderDirection((string)$value);
                    $fields = $this->parseOrderFields((string)$key);
                    $values[] = implode(',', $fields) . ' ' . $direction;
                }
            } else {
                $values[] = $this->parseOrderItem((string)$order);
            }
        }

        if (empty($values)) {
            return '';
        }

        return $this->buildOrder(implode(',', $values));
    }

    /**
     * 解析HAVING
     * @param array $having
     * @return string
     */
    public function parseHaving(array $having): string
    {
        $values = [];
        foreach ($having as $logic => $items) {
            foreach ($items as $item) {
                if ($item instanceof ExpressionInterface) {
                    $value = $this->parseExpression($item);
                } else {
                    $value = (string)$item;
                }
                $values[] = empty($values) ? $this->buildHaving($value) : $this->buildHavingLogic($value, $logic);
            }
        }
        return implode('', $values);
    }

    /**
     * 解析UNION
     * @param array $union
     * @return string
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
     * 解析Distinct
     * @param bool $distinct
     * @return string
     */
    public function parseDistinct(bool $distinct): string
    {
        return !empty($distinct) ? ' DISTINCT' : '';
    }

    /**
     * 解析Lock
     * @param string $lockType
     * @return string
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
     * 解析FORCE INDEX
     * @param string|array $index
     * @return string
     */
    public function parseForceIndex(string|array $index): string
    {
        if (empty($index)) {
            return '';
        }

        if (is_array($index)) {
            $index = implode(',', array_map(fn($item) => $this->escapeField((string)$item), $index));
        } else {
            $index = $this->escapeField($index);
        }

        return sprintf(" FORCE INDEX ( %s ) ", $index);
    }

    /**
     * 解析COMMENT
     * @param string $comment
     * @return string
     */
    public function parseComment(string $comment): string
    {
        $comment = str_replace(['/*', '*/', "\0"], '', $comment);
        return !empty($comment) ? ' /* ' . $comment . ' */' : '';
    }

    /**
     * 解析LIMIT
     * @param int|null $limit
     * @param int|null $offset
     * @return string
     */
    public function parseLimit(?int $limit, ?int $offset = null): string
    {
        if (!$limit && !$offset) {
            return '';
        }

        if (($limit !== null && $limit < 0) || ($offset !== null && $offset < 0)) {
            throw new QueryException('Limit and offset cannot be negative');
        }

        if (!$offset) {
            $this->bind($limit);
            return $this->buildLimit('?');
        }

        if (!$limit) {
            // 只限制偏移时 MySQL 没有专门的语法，按官方文档用一个足够大的行数表示到结果集末尾
            $this->bind($offset);
            return $this->buildLimit('18446744073709551615', '?');
        }

        $this->bind([$offset, $limit]);

        return $this->buildLimit('?', '?');
    }

    /**
     * 解析WHERE ITEM
     * @param mixed $where
     * @return string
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
     * 解析WHERE OP
     * @param array $where
     * @return string
     */
    public function parseWhereOp(array $where): string
    {
        // 软删除的 null 条件等场景只会给出 [字段, 操作符]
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
                return $this->parseWhereExists($field, $value, $op);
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
     * 解析WHERE IN
     * @param string $field
     * @param mixed $value
     * @param string $op
     * @return string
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
     * 是否全部为整数（可安全内联，减少绑定数量）
     * @param array $value
     * @return bool
     */
    protected function isIntegerList(array $value): bool
    {
        foreach ($value as $item) {
            if (!is_int($item)) {
                return false;
            }
        }

        return !empty($value);
    }

    /**
     * 解析WHERE BETWEEN
     * @param string $field
     * @param mixed $value
     * @param string $op
     * @return string
     */
    protected function parseWereBetween(string $field, mixed $value, string $op = 'BETWEEN'): string
    {
        if (is_string($value)) {
            $value = str_contains($value, ',') ? explode(',', $value) : [$value];
        }

        if (!is_array($value) || count($value) !== 2) {
            throw new QueryException('Between value must contain exactly two items');
        }

        $this->bind($value);

        return $this->buildWhereBetween($field, ['?', '?'], $op);
    }

    /**
     * 解析WHERE LIKE
     * @param string $field
     * @param mixed $value
     * @param string $op
     * @return string
     */
    protected function parseWhereLike(string $field, mixed $value, string $op = 'LIKE'): string
    {
        $this->bind($value);
        return $this->buildWhereLike($field, '?', $op);
    }

    /**
     * 解析WHERE EXISTS
     * @param string $field
     * @param mixed $value
     * @param string $op
     * @return string
     */
    protected function parseWhereExists(string $field, mixed $value, string $op = 'EXISTS'): string
    {
        if ($value instanceof Closure) {
            $value = $this->parseClosure($value, false);
        }

        if (!is_string($value) || $value === '') {
            throw new QueryException('Exists value must be a non-empty SQL string or query closure');
        }

        return $this->buildWhereExists($field, $value, $op);
    }

    /**
     * 解析WHERE 字段比对
     * @param string $field
     * @param mixed $value
     * @return string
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
     * 仅对普通标识符转义，保留原生表达式
     * @param string $field
     * @return string
     */
    protected function escapeColumnIdentifier(string $field): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/', trim($field))
            ? $this->escapeField($field)
            : $field;
    }

    /**
     * 解析单个排序片段（支持 "field" 与 "field DESC"）
     * @param string $order
     * @return string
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
            $field = (string)array_shift($segments);
            $direction = $segments[0] ?? null;

            $parts[] = $this->escapeField($field)
                . ($direction === null ? '' : ' ' . $this->normalizeOrderDirection($direction));
        }

        return implode(',', $parts);
    }

    /**
     * 解析排序字段（支持 "a,b"）
     * @param string $fields
     * @return array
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
     * 优化操作符和操作值
     * @param string $op
     * @param mixed $value
     * @return array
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
                } else if (is_array($value) || $value instanceof Arrayable) {
                    $op = $op == '=' ? 'IN' : 'NOT IN';
                    return $this->optimize($op, $value);
                }
                break;
            case 'IN':
            case 'NOT IN':
                if (!($value instanceof Closure)) {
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
     * 转数组
     * @param mixed $value
     * @return array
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
     * 解析原生表达式
     * @param ExpressionInterface $expression
     * @return string
     */
    public function parseExpression(ExpressionInterface $expression): string
    {
        $this->bind($expression->getBindings());
        return $expression->getValue();
    }

    /**
     * 构建字段别名
     * @param string $field
     * @param string $alias
     * @return string
     */
    public function buildAlias(string $field, string $alias = ''): string
    {
        if (empty($alias)) {
            return $this->escapeField($field);
        }

        return sprintf('%s AS %s', $this->escapeField($field), $this->escapeField($alias));
    }

    /**
     * 构建WHERE
     * @param string $condition
     * @return string
     */
    public function buildWhere(string $condition = ''): string
    {
        return ' WHERE ' . $condition;
    }

    /**
     * @param string $condition
     * @param string $logic
     * @return string
     */
    public function buildWhereLogic(string $condition = '', string $logic = 'AND'): string
    {
        return sprintf('%s%s%s', empty($logic) ? '' : ' ', empty($logic) ? '' : $logic . ' ', $condition);
    }

    /**
     * @param string $condition
     * @return string
     */
    public function buildHaving(string $condition = ''): string
    {
        return ' Having ' . $condition;
    }

    /**
     * @param string $condition
     * @param string $logic
     * @return string
     */
    public function buildHavingLogic(string $condition = '', string $logic = 'AND'): string
    {
        return sprintf(' %s %s', $logic, $condition);
    }

    /**
     * @param string $table
     * @param string $condition
     * @param string $joinType
     * @return string
     */
    public function buildJoin(string $table, string $condition, string $joinType = 'INNER'): string
    {
        return sprintf(' %s JOIN %s ON %s', strtoupper($joinType), $table, $condition);
    }

    /**
     * @param string $value
     * @return string
     */
    public function buildGroup(string $value): string
    {
        return sprintf(' GROUP BY %s', $value);
    }

    /**
     * @param string $value
     * @return string
     */
    public function buildOrder(string $value): string
    {
        return sprintf(' ORDER BY %s', $value);
    }

    /**
     * 构建LIMIT
     * @param string $limit
     * @param string|null $offset
     * @return string
     */
    public function buildLimit(string $limit, ?string $offset = null): string
    {
        return ' LIMIT ' . ($offset ? ($offset . ',' . $limit) : $limit);
    }

    /**
     * 构建WHERE NULL
     * @param string $field
     * @return string
     */
    public function buildWhereNull(string $field): string
    {
        return $field . ' IS NULL';
    }

    /**
     * 构建WHERE NOT NULL
     * @param string $field
     * @return string
     */
    public function buildWhereNotNull(string $field): string
    {
        return $field . ' IS NOT NULL';
    }

    /**
     * 构建语句WHERE IN
     * @param string $field
     * @param string $value
     * @param string $op
     * @return string
     */
    public function buildWhereIn(string $field, string $value, string $op = 'IN'): string
    {
        return sprintf('%s %s (%s)', $field, $op, $value);
    }

    /**
     * @param string $field
     * @param array $value
     * @param string $op
     * @return string
     */
    public function buildWhereBetween(string $field, array $value, string $op = 'BETWEEN'): string
    {
        return sprintf('%s %s %s AND %s', $field, $op, $value[0], $value[1]);
    }

    /**
     * @param string $field
     * @param string $value
     * @param string $op
     * @return string
     */
    public function buildWhereLike(string $field, string $value, string $op = 'LIKE'): string
    {
        return sprintf('%s %s %s', $field, $op, $value);
    }

    /**
     * @param string $field
     * @param string $value
     * @param string $op
     * @return string
     */
    public function buildWhereExists(string $field, string $value, string $op = 'EXISTS'): string
    {
        return sprintf('%s %s ( %s )', $field, $op, $value);
    }

    /**
     * @param string $field
     * @param string $value
     * @param string $op
     * @return string
     */
    public function buildWhereColumn(string $field, string $op, string $value): string
    {
        return sprintf('(%s %s %s)', $field, $op, $value);
    }

    /**
     * 转义字段
     * @param string $field
     * @return string
     */
    abstract public function escapeField(string $field): string;

    /**
     * 解析闭包构建子SQL
     * @param Closure $closure
     * @param bool $sub
     * @return string
     */
    protected function parseClosure(Closure $closure, bool $sub = true): string
    {
        $query = $closure();
        $sqlPrepare = $query->buildPrepare();

        $this->bind($sqlPrepare->getBindings());

        $sql = $sqlPrepare->getSql();

        return $sub ? '( ' . $sql . ' )' : $sql;
    }

    public function getBindings(): array
    {
        return $this->bindings;
    }

    public function setBindings(array $bindings): self
    {
        $this->bindings = $bindings;
        return $this;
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

        if (!in_array($operator, $allowed, true)) {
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

        if (!in_array($type, $allowed, true)) {
            throw new QueryException(sprintf('Unsupported join type [%s]', $type));
        }

        return $type;
    }

    protected function validateIdentifierSegment(string $segment): string
    {
        $segment = trim($segment);
        if ($segment === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment)) {
            throw new QueryException(sprintf('Invalid identifier [%s]', $segment));
        }

        return $segment;
    }
}
