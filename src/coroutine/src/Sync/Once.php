<?php

declare(strict_types=1);

namespace Larmias\Coroutine\Sync;

use Closure;
use ReflectionFunction;
use ReflectionMethod;

use function count;
use function is_array;
use function is_object;
use function is_string;
use function Larmias\Coroutine\try_lock;
use function sprintf;

class Once
{
    /**
     * @var array<string, bool>
     */
    protected static array $container = [];

    /**
     * 正在执行中的 once 键，避免同一回调递归调用时触发锁重入异常.
     * @var array<string, bool>
     */
    protected static array $running = [];

    protected static ?Once $instance = null;

    public static function getInstance(): Once
    {
        if (! static::$instance) {
            static::$instance = new self();
        }

        return static::$instance;
    }

    public function do(callable $callable, ?string $key = null): bool
    {
        // 与 Locker::normalizeKey 保持一致：空字符串视为使用默认键
        $key = $key === null || $key === '' ? $this->getKey($callable) : $key;

        if (isset(static::$container[$key]) || isset(static::$running[$key])) {
            return false;
        }

        static::$running[$key] = true;
        try {
            return (bool) try_lock(function () use ($key, $callable): bool {
                if (isset(static::$container[$key])) {
                    return false;
                }
                $callable();
                static::$container[$key] = true;
                return true;
            }, $key);
        } finally {
            unset(static::$running[$key]);
        }
    }

    protected function getKey(callable $callable): string
    {
        if ($callable instanceof Closure) {
            $reflection = new ReflectionFunction($callable);
            return sprintf('closure:%s:%d', (string) $reflection->getFileName(), (int) $reflection->getStartLine());
        }

        if (is_string($callable)) {
            return $callable;
        }

        if (is_array($callable) && count($callable) === 2) {
            $reflection = new ReflectionMethod($callable[0], $callable[1]);
            return sprintf('%s::%s', $reflection->getDeclaringClass()->getName(), $reflection->getName());
        }

        if (is_object($callable)) {
            return 'callable:' . $callable::class;
        }

        return 'callable:unknown';
    }
}
