<?php

declare(strict_types=1);

namespace Larmias\Trace\Collectors;

use function Larmias\Support\format_exception;

class ExceptCollector extends BaseCollector
{
    /**
     * @param array $args
     * @return void
     */
    public function beforeHandle(array $args): void
    {
    }

    /**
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
        return format_exception($data['exception']);
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        return '异常';
    }
}