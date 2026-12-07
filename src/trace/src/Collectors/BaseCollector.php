<?php

declare(strict_types=1);

namespace Larmias\Trace\Collectors;

use Larmias\Trace\Contracts\CollectorInterface;

abstract class BaseCollector implements CollectorInterface
{
    /**
     * @var array
     */
    protected array $data = [];

    /**
     * 收集数据
     * @param mixed $data
     * @param bool $append
     * @return void
     */
    public function collect(mixed $data, bool $append = false): void
    {
        if ($append) {
            $this->data[] = $data;
            return;
        }

        $this->data = array_merge($this->data, $data);
    }

    /**
     * @return array
     */
    public function messages(): array
    {
        $result = [];
        foreach ($this->data as $item) {
            $result[] = $this->format($item);
        }

        return $result;
    }

    /**
     * @param array $data
     * @return string
     */
    public function format(array $data): string
    {
        return '';
    }

    /**
     * 获取收集的全部数据
     * @return array
     */
    public function all(): array
    {
        return $this->data;
    }
}