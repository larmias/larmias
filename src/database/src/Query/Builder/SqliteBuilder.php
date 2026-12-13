<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Builder;

use Larmias\Database\Exceptions\QueryException;

class SqliteBuilder extends Builder
{
    /**
     * @param string $field
     * @return string
     */
    public function escapeField(string $field): string
    {
        return $field;
    }

    /**
     * 解析LIMIT：SQLite 按 LIMIT ? OFFSET ? 的顺序绑定.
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
            // SQLite 的 OFFSET 必须配合 LIMIT，负数 LIMIT 表示不限行数
            $this->bind($offset);
            return $this->buildLimit('-1', '?');
        }

        $this->bind([$limit, $offset]);
        return $this->buildLimit('?', '?');
    }

    /**
     * @param string $limit
     * @param string|null $offset
     * @return string
     */
    public function buildLimit(string $limit, ?string $offset = null): string
    {
        return $offset ? ' LIMIT ' . $limit . ' OFFSET ' . $offset . ' ' : ' LIMIT ' . $limit . ' ';
    }

    /**
     * @param string $lockType
     * @return string
     */
    public function parseLock(string $lockType): string
    {
        return '';
    }
}