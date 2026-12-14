<?php

declare(strict_types=1);

namespace Larmias\Task;

use Larmias\SharedMemory\StoreManager as BaseStoreManager;
use Larmias\Task\Contracts\TaskStoreInterface;
use Larmias\Task\Store\TaskStore;
use Throwable;

use function array_filter;
use function array_values;

class StoreManager extends BaseStoreManager
{
    /**
     * @throws Throwable
     */
    public static function task(): TaskStoreInterface
    {
        return static::getStore(__FUNCTION__, function () {
            if (! isset(static::$container[TaskStoreInterface::class])) {
                static::$container[TaskStoreInterface::class] = TaskStore::class;
            }

            /** @var class-string<TaskStoreInterface> $class */
            $class = static::$container[TaskStoreInterface::class];

            return new $class();
        });
    }

    /**
     * @return TaskStoreInterface[]
     */
    public static function tasks(): array
    {
        return array_values(array_filter(
            static::getStores('task'),
            static fn ($store): bool => $store instanceof TaskStoreInterface
        ));
    }
}
