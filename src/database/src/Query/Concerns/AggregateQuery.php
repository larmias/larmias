<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Concerns;

trait AggregateQuery
{
    /**
     * 聚合查询条数
     */
    public function count(string $field = '*'): int
    {
        if (!empty($this->options['group'])) {
            $groupQuery = $this->cloneQuery();
            if (empty($this->options['field'])) {
                $groupQuery->aggregateQuery(__FUNCTION__, $field, 'larmias_count');
            }
            $sub = $groupQuery->buildPrepare();
            $result = $this->getConnection()->query(
                'SELECT COUNT(*) AS larmias_count FROM (' . $sub->getSql() . ') AS _group_count_',
                $sub->getBindings()
            );

            $count = $result->getResultSet()[0]['larmias_count'];
        } else {
            $count = $this->aggregate(__FUNCTION__, $field);
        }

        return (int)$count;
    }

    /**
     * 聚合查询求和
     */
    public function sum(string $field): float
    {
        return (float)$this->aggregate(__FUNCTION__, $field);
    }

    /**
     * 聚合查询求最小值
     */
    public function min(string $field): mixed
    {
        return $this->aggregate(__FUNCTION__, $field);
    }

    /**
     * 聚合查询求最大值
     */
    public function max(string $field): mixed
    {
        return $this->aggregate(__FUNCTION__, $field);
    }

    /**
     * 聚合查询求平均值
     */
    public function avg(string $field): float
    {
        return (float)$this->aggregate(__FUNCTION__, $field);
    }

    /**
     * 聚合查询
     */
    protected function aggregate(string $type, string $field): mixed
    {
        $name = 'larmias_' . $type;

        return $this->cloneQuery()->removeOptions('field')->aggregateQuery($type, $field, $name)->value($name);
    }

    /**
     * 聚合查询Query
     */
    protected function aggregateQuery(string $type, string $field, string $name): self
    {
        return $this->fieldRaw($this->builder->aggregate($type, $field, $name));
    }
}
