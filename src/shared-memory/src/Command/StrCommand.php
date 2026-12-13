<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Command;

use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\SharedMemory\Contracts\StrInterface;
use Larmias\SharedMemory\StoreManager;
use function call_user_func_array;

class StrCommand extends Command
{
    /**
     * @var string[]
     */
    protected array $actions = ['get', 'set', 'setex', 'expire', 'del', 'exists', 'incr', 'decr', 'ttl', 'clear', 'count'];

    /**
     * @param string $name
     * @param array $args
     * @return mixed
     * @throws \Throwable
     */
    public function __call(string $name, array $args): mixed
    {
        return call_user_func_array([StoreManager::str(), $name], $args);
    }

    /**
     * @param WorkerInterface $worker
     * @return void
     */
    public static function onTick(WorkerInterface $worker): void
    {
        foreach (StoreManager::getStores('str') as $str) {
            if ($str instanceof StrInterface) {
                $str->purgeExpired();
            }
        }
    }
}