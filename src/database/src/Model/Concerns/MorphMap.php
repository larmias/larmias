<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use RuntimeException;

use function array_merge;
use function array_search;
use function class_exists;

/**
 * 多态类型映射
 *
 * 默认把完整类名写入多态类型字段；配置映射后写别名，便于重构类名。
 *
 * @mixin \Larmias\Database\Model
 */
trait MorphMap
{
    /**
     * 多态类型映射：别名 => 类名
     * @var array
     */
    protected static array $morphMap = [];

    /**
     * 设置多态类型映射
     * @param array $map
     * @param bool $merge
     * @return array
     */
    public static function morphMap(array $map = [], bool $merge = true): array
    {
        static::$morphMap = $merge ? array_merge(static::$morphMap, $map) : $map;

        return static::$morphMap;
    }

    /**
     * 获取当前模型在多态字段中的值
     * @return string
     */
    public function getMorphClass(): string
    {
        return static::getMorphAliasFor(static::class);
    }

    /**
     * 解析多态类型值为类名
     * @param string $alias
     * @return string
     */
    public static function resolveMorphClass(string $alias): string
    {
        if (isset(static::$morphMap[$alias])) {
            return static::$morphMap[$alias];
        }

        if (class_exists($alias)) {
            return $alias;
        }

        throw new RuntimeException('morph class not found: ' . $alias);
    }

    /**
     * 获取类名对应的多态别名
     * @param string $class
     * @return string
     */
    public static function getMorphAliasFor(string $class): string
    {
        $alias = array_search($class, static::$morphMap, true);

        return $alias === false ? $class : (string)$alias;
    }
}
