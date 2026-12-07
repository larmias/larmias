<?php

declare(strict_types=1);

namespace Larmias\Trace\Collectors;

class SqlExecutedCollector extends BaseCollector
{
    /**
     * 前置收集处理
     * @param array $args
     * @return void
     */
    public function beforeHandle(array $args): void
    {
    }

    /**
     * 后置收集处理
     * @param array $args
     * @return void
     */
    public function afterHandle(array $args): void
    {
        $this->collect($args, true);
    }

    /**
     * @param array $data
     * @return string
     */
    public function format(array $data): string
    {
        return sprintf('%s [%ss]', $data['sql'], $data['time']);
    }

    /**
     * @return string
     */
    public function getLevel(): string
    {
        return 'info';
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        return 'SQL';
    }
}