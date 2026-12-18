<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Builder;

use Larmias\Database\Contracts\SqlPrepareInterface;
use Larmias\Database\Exceptions\QueryException;

use function array_key_first;
use function end;
use function explode;
use function is_array;
use function is_numeric;
use function is_string;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function trim;

class MysqlBuilder extends Builder
{
    /**
     * 修改：多表写入按 MySQL 的 UPDATE table JOIN ... SET ... 顺序组装.
     * @param array<mixed> $options
     */
    public function update(array $options): SqlPrepareInterface
    {
        $this->assertNonEmptyWhere($options, 'Update condition cannot be empty');
        $alias = $options['alias'] ?? [];

        if (! empty($options['join'])) {
            if (! empty($options['order']) || ($options['limit'] ?? null) !== null || ! empty($options['offset'])) {
                throw new QueryException('MySQL multi-table UPDATE does not support ORDER BY or LIMIT');
            }

            $table = $this->parseTable($options['table'], $alias);
            $join = $this->parseJoin($options['join'], $alias);
            $set = $this->parseUpdateSet($options['data'], $options['incr'] ?? []);
            $where = $this->parseWhere($options['where']);

            return $this->createSqlPrepare(sprintf(
                'UPDATE %s%s SET %s%s%s%s',
                $table,
                $join,
                $set,
                $where,
                $this->parseLock($options['lock'] ?? ''),
                $this->parseComment($options['comment'] ?? '')
            ));
        }

        $table = $this->parseTable($options['table'], $alias);
        $set = $this->parseUpdateSet($options['data'], $options['incr'] ?? []);
        $where = $this->parseWhere($options['where']);

        return $this->createSqlPrepare(sprintf(
            'UPDATE %s SET %s%s%s%s%s%s',
            $table,
            $set,
            $where,
            $this->parseOrder($options['order'] ?? []),
            $this->parseLimit($options['limit'] ?? null, $options['offset'] ?? null),
            $this->parseLock($options['lock'] ?? ''),
            $this->parseComment($options['comment'] ?? '')
        ));
    }

    /**
     * 删除：多表删除明确指定目标表或别名.
     * @param array<mixed> $options
     */
    public function delete(array $options): SqlPrepareInterface
    {
        $this->assertNonEmptyWhere($options, 'Delete condition cannot be empty');
        $alias = $options['alias'] ?? [];

        if (! empty($options['join'])) {
            if (! empty($options['order']) || ($options['limit'] ?? null) !== null || ! empty($options['offset'])) {
                throw new QueryException('MySQL multi-table DELETE does not support ORDER BY or LIMIT');
            }

            $table = $this->parseTable($options['table'], $alias);
            $join = $this->parseJoin($options['join'], $alias);
            $where = $this->parseWhere($options['where']);
            $target = $this->resolveDeleteTarget($options);

            return $this->createSqlPrepare(sprintf(
                'DELETE %s FROM %s%s%s%s%s',
                $target,
                $table,
                $join,
                $where,
                $this->parseLock($options['lock'] ?? ''),
                $this->parseComment($options['comment'] ?? '')
            ));
        }

        $table = $this->parseTable($options['table'], $alias);
        $where = $this->parseWhere($options['where']);

        return $this->createSqlPrepare(sprintf(
            'DELETE FROM %s%s%s%s%s%s',
            $table,
            $where,
            $this->parseOrder($options['order'] ?? []),
            $this->parseLimit($options['limit'] ?? null, $options['offset'] ?? null),
            $this->parseLock($options['lock'] ?? ''),
            $this->parseComment($options['comment'] ?? '')
        ));
    }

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
        return '`' . str_replace('`', '``', $this->validateIdentifierSegment($string)) . '`';
    }

    /**
     * @param array<mixed> $options
     */
    protected function assertNonEmptyWhere(array $options, string $message): void
    {
        if (trim((clone $this)->parseWhere($options['where'] ?? [])) === '') {
            throw new QueryException($message);
        }
    }

    /**
     * @param array<mixed> $options
     */
    protected function resolveDeleteTarget(array $options): string
    {
        $table = $options['table'];
        $aliasMap = $options['alias'] ?? [];

        if (is_array($table)) {
            $key = array_key_first($table);
            if (is_string($key)) {
                $alias = $table[$key];
                if (is_string($alias) && $alias !== '') {
                    return $this->escapeField($alias);
                }
                $table = $key;
            } else {
                $table = (string) $table[$key];
            }
        }

        $alias = $aliasMap[$table] ?? '';
        if ($alias !== '') {
            return $this->escapeField($alias);
        }

        if (str_contains($table, '.')) {
            $segments = explode('.', $table);
            $table = (string) end($segments);
        }

        return $this->escapeString($table);
    }
}
