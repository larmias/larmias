<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Builder;

use Larmias\Database\Contracts\ExpressionInterface;
use Larmias\Database\Contracts\SqlPrepareInterface;
use Larmias\Database\Entity\SqlPrepare;
use Larmias\Database\Exceptions\QueryException;

use function array_key_first;
use function array_merge;
use function count;
use function end;
use function explode;
use function is_array;
use function is_numeric;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function strtoupper;
use function trim;

class PgsqlBuilder extends Builder
{
    /**
     * 行锁语句.
     * @var array<string, string>
     */
    protected const LOCK_CLAUSES = [
        'lockForUpdate' => 'FOR UPDATE',
        'sharedLock' => 'FOR SHARE',
    ];

    /**
     * 修改语句.
     */
    protected string $updateSql = 'UPDATE <TABLE> SET <SET><WHERE><COMMENT>';

    /**
     * 删除语句.
     */
    protected string $deleteSql = 'DELETE FROM <TABLE><WHERE><COMMENT>';

    /**
     * 转义字段.
     */
    public function escapeField(string $field): string
    {
        $field = trim($field);
        if (! $field || is_numeric($field) || $field == '*' || str_ends_with($field, ')')) {
            return (string) $field;
        }

        $table = '';
        $alias = '';
        $separator = '';

        $separators = [' AS ', ' as ', ' '];
        foreach ($separators as $item) {
            if (str_contains($field, $item)) {
                $separator = $item;
                [$field, $alias] = explode($item, $field);
            }
        }

        if (str_contains($field, '.')) {
            [$table, $field] = explode('.', $field, 2);
        }

        if ($field != '*') {
            $field = $this->escapeString($field);
        }

        if ($table) {
            $field = $this->escapeString($table) . '.' . $field;
        }

        if ($alias) {
            $field = $field . $separator . $this->escapeString($alias);
        }

        return $field;
    }

    /**
     * 字符串转义.
     */
    public function escapeString(string $string): string
    {
        return '"' . str_replace('"', '""', $this->validateIdentifierSegment($string)) . '"';
    }

    /**
     * 构建LIMIT.
     */
    public function buildLimit(string $limit, ?string $offset = null): string
    {
        return $offset ? ' LIMIT ' . $limit . ' OFFSET ' . $offset . ' ' : ' LIMIT ' . $limit . ' ';
    }

    /**
     * 解析LIMIT：本方言按 LIMIT ? OFFSET ? 的顺序绑定.
     * @param int|null $limit
     * @param int|null $offset
     * @return string
     */
    public function parseLimit(?int $limit, ?int $offset = null): string
    {
        if ($limit === null && ($offset === null || $offset === 0)) {
            return '';
        }

        if (($limit !== null && $limit < 0) || ($offset !== null && $offset < 0)) {
            throw new QueryException('Limit and offset cannot be negative');
        }

        if ($offset === null || $offset === 0) {
            $this->bind($limit);

            return $this->buildLimit('?');
        }

        if ($limit === null) {
            // 只限制偏移时用 LIMIT ALL 占位，保证 OFFSET 的绑定位置
            $this->bind($offset);

            return $this->buildLimit('ALL', '?');
        }

        $this->bind([$limit, $offset]);

        return $this->buildLimit('?', '?');
    }

    /**
     * 解析Lock.
     */
    public function parseLock(string $lockType): string
    {
        $clause = self::LOCK_CLAUSES[$lockType] ?? '';

        return $clause === '' ? '' : ' ' . $clause . ' ';
    }

    /**
     * 查询.
     * @param array $options
     * @return SqlPrepareInterface
     */
    public function select(array $options): SqlPrepareInterface
    {
        $this->validateLock($options);

        return parent::select($options);
    }

    /**
     * 解析FORCE INDEX.
     * @param array<int, string>|string $index
     */
    public function parseForceIndex(array|string $index): string
    {
        return '';
    }

    /**
     * 优化操作符和操作值
     * @return array{0: string, 1: mixed}
     */
    public function optimize(string $op, mixed $value): array
    {
        [$op, $value] = parent::optimize($op, $value);

        if (strtoupper(trim($op)) === '<=>') {
            $op = 'IS NOT DISTINCT FROM';
        }

        return [$op, $value];
    }

    /**
     * 新增.
     * @param array<string, mixed> $options
     */
    public function insert(array $options): SqlPrepareInterface
    {
        $prepare = parent::insert($options);

        if (! empty($options['returning'])) {
            $primaryKey = (string) ($options['primary_key'] ?? 'id');
            $prepare->setSql(rtrim($prepare->getSql()) . ' RETURNING ' . $this->escapeField($primaryKey));
        }

        return $prepare;
    }

    /**
     * 修改.
     * @param array<string, mixed> $options
     */
    public function update(array $options): SqlPrepareInterface
    {
        if (! empty($options['lock'])) {
            throw new QueryException('PostgreSQL does not support lock clauses in UPDATE');
        }

        // 与基类一致：按解析后的条件判断，克隆实例解析避免污染当前绑定
        if (trim((clone $this)->parseWhere($options['where'] ?? [])) === '') {
            throw new QueryException('Update condition cannot be empty');
        }

        $this->validateSingleTable($options, 'UPDATE');

        $table = $this->parseTable($options['table'], $options['alias'] ?? []);

        if (empty($options['join']) && $this->isEmptyLimit($options)) {
            $sql = str_replace(['<TABLE>', '<SET>', '<WHERE>', '<COMMENT>'], [
                $table,
                $this->parseUpdateSet($options['data'], $options['incr'] ?? []),
                $this->parseWhere($options['where']),
                $this->parseComment($options['comment'] ?? ''),
            ], $this->updateSql);

            return $this->createSqlPrepare($sql);
        }

        return $this->buildUpdateByCtid($options, $table);
    }

    /**
     * 删除.
     * @param array<string, mixed> $options
     */
    public function delete(array $options): SqlPrepareInterface
    {
        if (! empty($options['lock'])) {
            throw new QueryException('PostgreSQL does not support lock clauses in DELETE');
        }

        if (trim((clone $this)->parseWhere($options['where'] ?? [])) === '') {
            throw new QueryException('Delete condition cannot be empty');
        }

        $this->validateSingleTable($options, 'DELETE');

        $table = $this->parseTable($options['table'], $options['alias'] ?? []);

        if (empty($options['join']) && $this->isEmptyLimit($options)) {
            $sql = str_replace(['<TABLE>', '<WHERE>', '<COMMENT>'], [
                $table,
                $this->parseWhere($options['where']),
                $this->parseComment($options['comment'] ?? ''),
            ], $this->deleteSql);

            return $this->createSqlPrepare($sql);
        }

        $this->bindings = [];

        $sub = $this->select($this->buildCtidSelectOptions($options));

        return new SqlPrepare(
            sprintf('DELETE FROM %s WHERE %s IN ( %s )', $table, $this->escapeField('ctid'), $sub->getSql()),
            $sub->getBindings()
        );
    }

    /**
     * 校验行锁：PostgreSQL 不允许行锁与分组、去重、联合及聚合查询同用.
     * @param array<string, mixed> $options
     */
    protected function validateLock(array $options): void
    {
        $clause = self::LOCK_CLAUSES[(string) ($options['lock'] ?? '')] ?? '';

        if ($clause === '') {
            return;
        }

        $conflict = match (true) {
            ! empty($options['group']) => 'GROUP BY',
            ! empty($options['having']) => 'HAVING',
            ! empty($options['union']) => 'UNION',
            ! empty($options['distinct']) => 'DISTINCT',
            $this->hasAggregateField((array) ($options['field'] ?? [])) => 'aggregate or window functions',
            default => null,
        };

        if ($conflict !== null) {
            throw new QueryException(sprintf('PostgreSQL does not support %s with %s', $clause, $conflict));
        }
    }

    /**
     * 字段中是否含有聚合或窗口函数.
     * @param array $fields
     */
    protected function hasAggregateField(array $fields): bool
    {
        foreach ($fields as $field) {
            $field = $field instanceof ExpressionInterface ? $field->getValue() : $field;

            if (is_string($field) && preg_match('/\b(COUNT|SUM|AVG|MIN|MAX|OVER)\s*\(/i', $field)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 解析WHERE IN：PostgreSQL 类型严格，整数列表同样走绑定，布尔、字符串等列才能参与比较.
     * @param string $field
     * @param mixed $value
     * @param string $op
     * @return string
     */
    protected function parseWhereIn(string $field, mixed $value, string $op = 'IN'): string
    {
        if (is_array($value) && $this->isIntegerList($value)) {
            $this->bind($value);

            return $this->buildWhereIn($field, rtrim(str_repeat('?,', count($value)), ','), $op);
        }

        return parent::parseWhereIn($field, $value, $op);
    }

    /**
     * 使用 ctid 子查询构建 UPDATE.
     * @param array<string, mixed> $options
     */
    protected function buildUpdateByCtid(array $options, string $table): SqlPrepareInterface
    {
        $set = $this->parseUpdateSet($options['data'], $options['incr'] ?? []);
        $bindings = $this->bindings;
        $this->bindings = [];

        $sub = $this->select($this->buildCtidSelectOptions($options));

        return new SqlPrepare(
            sprintf('UPDATE %s SET %s WHERE %s IN ( %s )', $table, $set, $this->escapeField('ctid'), $sub->getSql()),
            array_merge($bindings, $sub->getBindings())
        );
    }

    /**
     * 构建 ctid 子查询选项.
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    protected function buildCtidSelectOptions(array $options): array
    {
        $field = $this->resolveCtidField($options);

        return [
            'table' => $options['table'],
            'alias' => $options['alias'] ?? [],
            'field' => [$field],
            'join' => $options['join'] ?? [],
            'where' => $options['where'] ?? [],
            'group' => [],
            'having' => [],
            'union' => [],
            'order' => $options['order'] ?? [],
            'limit' => $options['limit'] ?? null,
            'offset' => $options['offset'] ?? null,
            'distinct' => false,
            'forceIndex' => '',
            'lock' => '',
            'comment' => '',
        ];
    }

    /**
     * 解析 ctid 字段.
     * @param array<string, mixed> $options
     */
    protected function resolveCtidField(array $options): string
    {
        $table = $options['table'];

        if (is_array($table)) {
            $table = (string) array_key_first($table);
        }

        $alias = $options['alias'][$table] ?? '';
        if ($alias !== '') {
            return $alias . '.ctid';
        }

        // 未显式指定别名时用表名限定，避免 join 场景下 ctid 列歧义
        if (str_contains($table, '.')) {
            $segments = explode('.', $table);
            $table = (string) end($segments);
        }

        return $table . '.ctid';
    }

    /**
     * 校验单表写操作.
     * @param array<string, mixed> $options
     */
    protected function validateSingleTable(array $options, string $method): void
    {
        if (is_array($options['table']) && count($options['table']) > 1) {
            throw new QueryException(sprintf('PostgreSQL does not support multi-table %s', $method));
        }
    }

    /**
     * 是否没有 limit 与 offset.
     * @param array<string, mixed> $options
     */
    protected function isEmptyLimit(array $options): bool
    {
        return empty($options['limit']) && empty($options['offset']);
    }

    protected function validateOperator(string $operator): string
    {
        $operator = strtoupper(trim($operator));

        if ($operator === 'IS NOT DISTINCT FROM') {
            return $operator;
        }

        return parent::validateOperator($operator);
    }
}
