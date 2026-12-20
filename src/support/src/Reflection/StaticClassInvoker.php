<?php

declare(strict_types=1);

namespace Larmias\Support\Reflection;

use ReflectionMethod;
use ReflectionException;

class StaticClassInvoker
{
    /**
     * @param string|array $object
     * @return ReflectionMethod
     * @throws ReflectionException
     */
    public static function getMethodReflect(string|array $object): ReflectionMethod
    {
        if (is_array($object)) {
            [$class, $method] = $object;
        } else {
            [$class, $method] = explode('::', $object);
        }
        return ReflectionManager::reflectMethod($class, $method);
    }

    /**
     * @param ReflectionMethod $reflect
     * @param array $args
     * @return mixed
     * @throws ReflectionException
     */
    public static function invokeMethod(ReflectionMethod $reflect, array $args = []): mixed
    {
        return $reflect->invokeArgs(null, $args);
    }

    /**
     * @param string|array $object
     * @param array $args
     * @return mixed
     * @throws ReflectionException
     */
    public static function invoke(string|array $object, array $args = []): mixed
    {
        return static::invokeMethod(static::getMethodReflect($object), $args);
    }
}