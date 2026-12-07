<?php

declare(strict_types=1);

namespace Larmias\Trace\Collectors;

class RedisCollector extends BaseCollector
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
        $contents = [];
        if (isset($data['connection'])) {
            $contents[] = '[' . $data['connection'] . ']';
        }

        $contents[] = $data['command'];
        $contents[] = implode(' ', array_map(fn($value) => is_scalar($value) ? (string)$value : var_export($value, true), array_filter($data['args'], fn($arg) => !is_null($arg))));

        return implode(' ', $contents);
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        return 'Redis';
    }
}