<?php

declare(strict_types=1);

namespace Larmias\Support;

use Larmias\Contracts\Arrayable;
use Larmias\Contracts\Coroutine\CoroutineInterface;

use function method_exists;

class Helper
{
    /**
     * @var array
     */
    protected static array $cache = [];

    /**
     * @var CoroutineInterface|null
     */
    protected static ?CoroutineInterface $coroutine = null;

    /**
     * 判断对象方法是否存在
     * @param object $object
     * @param string|array $methods
     * @return bool
     */
    public static function isMethodsExists(object $object, string|array $methods): bool
    {
        foreach ((array)$methods as $method) {
            if (!method_exists($object, $method)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param mixed $handler
     * @return array|null
     */
    public static function prepareHandler(string|array $handler): ?array
    {
        if (is_string($handler)) {
            if (isset(static::$cache[__FUNCTION__][$handler])) {
                return static::$cache[__FUNCTION__][$handler];
            }

            if (str_contains($handler, '@')) {
                $result = explode('@', $handler);
            } else {
                $array = explode('::', $handler);
                if (!isset($array[1]) && class_exists($handler) && method_exists($handler, '__invoke')) {
                    $array[1] = '__invoke';
                }
                $result = [$array[0], $array[1] ?? null];
            }

            return static::$cache[__FUNCTION__][$handler] = $result;
        }

        if (is_array($handler) && isset($handler[0], $handler[1])) {
            return $handler;
        }

        return null;
    }

    /**
     * @return bool
     */
    public static function isTrueAsync(): bool
    {
        return static::$coroutine?->isTrueAsync() ?? false;
    }

    /**
     * @param CoroutineInterface|null $coroutine
     * @return void
     */
    public static function setCoroutine(?CoroutineInterface $coroutine): void
    {
        static::$coroutine = $coroutine;
    }

    /**
     * @return CoroutineInterface|null
     */
    public static function getCoroutine(): ?CoroutineInterface
    {
        return static::$coroutine;
    }

    /**
     * 构建key
     * @param ...$args
     * @return string
     */
    public static function buildKey(...$args): string
    {
        return md5(var_export($args, true));
    }

    /**
     * 二维数组排序
     * @param array|Arrayable $list
     * @param string $field
     * @param string $order
     * @return array
     */
    public static function uSort(array|Arrayable $list, string $field, string $order = 'DESC'): array
    {
        if ($list instanceof Arrayable) {
            $list = $list->toArray();
        }
        $order = strtoupper($order);
        usort($list, function ($a, $b) use ($field, $order) {
            $aVal = $a[$field] ?? 0;
            $bVal = $b[$field] ?? 0;
            if ($aVal == $bVal) {
                return 0;
            }
            return $aVal > $bVal ? ($order == 'DESC' ? -1 : 1) : ($order == 'DESC' ? 1 : -1);
        });
        return $list;
    }

    /**
     * 获取启动文件路径
     * @return string
     */
    public static function getStartFile(): string
    {
        if (!isset(static::$cache[__FUNCTION__])) {
            $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            static::$cache[__FUNCTION__] = end($backtrace)['file'];
        }
        return static::$cache[__FUNCTION__];
    }
}