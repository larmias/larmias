<?php

declare(strict_types=1);

namespace Larmias\Trace\Collectors;

class LogCollector extends BaseCollector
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
        foreach ($args['logs'] as $logs) {
            foreach ($logs as $log) {
                $this->collect(['content' => $log['content'], 'name' => $args['name']], true);
            }
        }
    }

    /**
     * @param array $data
     * @return string
     */
    public function format(array $data): string
    {
        return $data['content'];
    }

    /**
     * @return array
     */
    public function messages(): array
    {
        $result = [];
        foreach ($this->data as $item) {
            $result[] = $item['content'];
        }
        return $result;
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        return '日志';
    }
}