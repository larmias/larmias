<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Builder;

use Larmias\Database\Contracts\SqlPrepareInterface;
use Larmias\Database\Entity\SqlPrepare;
use Larmias\Database\Exceptions\QueryException;

use function array_key_first;
use function array_merge;
use function count;
use function end;
use function explode;
use function is_array;
use function is_string;
use function sprintf;
use function str_contains;
use function str_replace;
use function trim;

class SqliteBuilder extends Builder
{
    public function escapeField(string $field): string
    {
        return $field;
    }

    /**
     * 修改：JOIN 写入不支持；带 ORDER/LIMIT 时用 rowid 子查询实现.
     * @param array<mixed> $options
     */
    public function update(array $options): SqlPrepareInterface
    {
        $this->assertWriteOptions($options, 'UPDATE');

        if (trim((clone $this)->parseWhere($options['where'] ?? [])) === '') {
            throw new QueryException('Update condition cannot be empty');
        }

        $table = $this->parseTable($options['table'], $options['alias'] ?? []);
        $set = $this->parseUpdateSet($options['data'], $options['incr'] ?? []);

        if (! $this->needsRowidSubquery($options)) {
            $sql = str_replace(['<TABLE>', '<SET>', '<JOIN>', '<WHERE>', '<ORDER>', '<LIMIT>', '<LOCK>', '<COMMENT>'], [
                $table,
                $set,
                '',
                $this->parseWhere($options['where']),
                '',
                '',
                $this->parseLock($options['lock'] ?? ''),
                $this->parseComment($options['comment'] ?? ''),
            ], $this->updateSql);

            return $this->createSqlPrepare($sql);
        }

        $setBindings = $this->bindings;
        $this->bindings = [];

        $sub = $this->select($this->buildRowidSelectOptions($options));
        $sql = sprintf(
            'UPDATE %s SET %s WHERE rowid IN ( %s )%s',
            $table,
            $set,
            trim($sub->getSql()),
            $this->parseComment($options['comment'] ?? '')
        );

        return new SqlPrepare($sql, array_merge($setBindings, $sub->getBindings()));
    }

    /**
     * 删除：JOIN 写入不支持；带 ORDER/LIMIT 时用 rowid 子查询实现.
     * @param array<mixed> $options
     */
    public function delete(array $options): SqlPrepareInterface
    {
        $this->assertWriteOptions($options, 'DELETE');

        if (trim((clone $this)->parseWhere($options['where'] ?? [])) === '') {
            throw new QueryException('Delete condition cannot be empty');
        }

        $table = $this->parseTable($options['table'], $options['alias'] ?? []);

        if (! $this->needsRowidSubquery($options)) {
            $sql = str_replace(['<TABLE>', '<JOIN>', '<WHERE>', '<ORDER>', '<LIMIT>', '<LOCK>', '<COMMENT>'], [
                $table,
                '',
                $this->parseWhere($options['where']),
                '',
                '',
                $this->parseLock($options['lock'] ?? ''),
                $this->parseComment($options['comment'] ?? ''),
            ], $this->deleteSql);

            return $this->createSqlPrepare($sql);
        }

        $sub = $this->select($this->buildRowidSelectOptions($options));

        return new SqlPrepare(
            sprintf('DELETE FROM %s WHERE rowid IN ( %s )%s', $table, trim($sub->getSql()), $this->parseComment($options['comment'] ?? '')),
            $sub->getBindings()
        );
    }

    /**
     * 解析LIMIT：SQLite 按 LIMIT ? OFFSET ? 的顺序绑定.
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
            // SQLite 的 OFFSET 必须配合 LIMIT，负数 LIMIT 表示不限行数
            $this->bind($offset);
            return $this->buildLimit('-1', '?');
        }

        $this->bind([$limit, $offset]);
        return $this->buildLimit('?', '?');
    }

    public function buildLimit(string $limit, ?string $offset = null): string
    {
        return $offset ? ' LIMIT ' . $limit . ' OFFSET ' . $offset . ' ' : ' LIMIT ' . $limit . ' ';
    }

    public function parseLock(string $lockType): string
    {
        return '';
    }

    /**
     * @param array<mixed> $options
     */
    protected function assertWriteOptions(array $options, string $method): void
    {
        if (! empty($options['join'])) {
            throw new QueryException(sprintf('SQLite does not support JOIN in %s', $method));
        }

        if (is_array($options['table']) && count($options['table']) > 1) {
            throw new QueryException(sprintf('SQLite does not support multi-table %s', $method));
        }
    }

    /**
     * @param array<mixed> $options
     */
    protected function needsRowidSubquery(array $options): bool
    {
        return ($options['limit'] ?? null) !== null
            || ! empty($options['offset'])
            || ! empty($options['order']);
    }

    /**
     * @param array<mixed> $options
     * @return array<mixed>
     */
    protected function buildRowidSelectOptions(array $options): array
    {
        return [
            'table' => $options['table'],
            'alias' => $options['alias'] ?? [],
            'field' => [$this->resolveRowidField($options)],
            'join' => [],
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
     * @param array<mixed> $options
     */
    protected function resolveRowidField(array $options): string
    {
        $table = $options['table'];
        $aliasMap = $options['alias'] ?? [];

        if (is_array($table)) {
            $key = array_key_first($table);
            if (is_string($key)) {
                $alias = $table[$key];
                if (is_string($alias) && $alias !== '') {
                    return $alias . '.rowid';
                }
                $table = $key;
            } else {
                $table = (string) $table[$key];
            }
        }

        $alias = $aliasMap[$table] ?? '';
        if ($alias !== '') {
            return $alias . '.rowid';
        }

        if (str_contains($table, '.')) {
            $segments = explode('.', $table);
            $table = (string) end($segments);
        }

        return $table . '.rowid';
    }
}
