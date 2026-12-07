<?php

declare(strict_types=1);

namespace Larmias\Trace\Collectors;

class DebugCollector extends BaseCollector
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
        return is_scalar($data['message']) ? $data['message'] : var_export($data['message'], true);
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        return '调试';
    }
}