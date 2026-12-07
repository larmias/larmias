<?php

declare(strict_types=1);

namespace Larmias\Support\Reflection;

use ReflectionException;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionType;
use ReflectionUnionType;

class DocGenerator
{
    /**
     * 生成指定类的所有方法注释
     * @param string $className 类名（包含命名空间）
     * @return string
     * @throws ReflectionException
     */
    public static function generateClassMethodDocs(string $className): string
    {
        $reflection = ReflectionManager::reflectClass($className);
        $methods = $reflection->getMethods();

        $staticMethods = [];
        $instanceMethods = [];

        foreach ($methods as $method) {
            if (!$method->isPublic()) {
                continue;
            }

            if ($method->isStatic()) {
                $staticMethods[] = $method;
            } else {
                $instanceMethods[] = $method;
            }
        }

        $doc = "/**\n";

        // 静态方法
        if (!empty($staticMethods)) {
            foreach ($staticMethods as $method) {
                if (str_starts_with($method->getName(), '__')) {
                    continue;
                }

                $doc .= " * " . static::generateMethodDocLine($method) . "\n";
            }
        }

        // 实例方法（用于魔术方法调用）
        if (!empty($instanceMethods)) {
            foreach ($instanceMethods as $method) {
                if (str_starts_with($method->getName(), '__')) {
                    continue;
                }
                $doc .= " * " . static::generateMethodDocLine($method, false) . "\n";
            }
        }

        $doc .= " */\n";

        return $doc;
    }

    /**
     * 生成单行方法文档
     */
    public static function generateMethodDocLine(ReflectionMethod $method, bool $isStatic = true): string
    {
        $methodName = $method->getName();
        $returnType = static::formatMethodReturnType($method);
        $params = static::formatMethodParams($method);

        $staticPrefix = $isStatic ? 'static ' : '';

        return "@method $staticPrefix$returnType $methodName($params)";
    }

    /**
     * 获取方法返回类型
     */
    public static function formatMethodReturnType(ReflectionMethod $method): string
    {
        $returnType = $method->getReturnType();

        if ($returnType) {
            return static::formatType($returnType);
        }

        // 从 PHPDoc 中提取
        $docComment = $method->getDocComment();
        if ($docComment && preg_match('/@return\s+(\S+)/', $docComment, $matches)) {
            return $matches[1];
        }

        return 'mixed';
    }

    /**
     * 获取方法参数
     */
    public static function formatMethodParams(ReflectionMethod $method): string
    {
        $params = $method->getParameters();
        $paramStrings = [];

        foreach ($params as $param) {
            $paramString = '';

            // 参数类型
            $paramType = $param->getType();
            if ($paramType) {
                $paramString .= self::formatType($paramType) . ' ';
            }

            // 引用传递
            if ($param->isPassedByReference()) {
                $paramString .= '&';
            }

            // 可变参数
            if ($param->isVariadic()) {
                $paramString .= '...';
            }

            // 参数名
            $paramString .= '$' . $param->getName();

            // 默认值
            if ($param->isDefaultValueAvailable()) {
                $defaultValue = $param->getDefaultValue();
                $paramString .= ' = ' . self::formatValue($defaultValue);
            }

            $paramStrings[] = trim($paramString);
        }

        return implode(', ', $paramStrings);
    }


    /*
     * 格式化类型
     */
    public static function formatType(ReflectionType $type): string
    {
        $typeString = (string)$type;
        if (str_starts_with($typeString, '?')) {
            $typeString = substr($typeString, 1);
        }

        if (str_contains($typeString, '\\') && $typeString[0] !== '\\') {
            $typeString = '\\' . $typeString;
        }

        // 处理联合类型和交叉类型
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            $types = [];
            foreach ($type->getTypes() as $subType) {
                $types[] = static::formatType($subType);
            }

            $separator = $type instanceof ReflectionUnionType ? '|' : '&';
            return implode($separator, $types);
        }

        // 处理可为 null 的类型
        if ($type->allowsNull() && $typeString !== 'mixed') {
            return $typeString . '|null';
        }

        return $typeString;
    }

    /**
     * 获取参数默认值
     */
    public static function formatValue(mixed $value): string
    {
        if (is_null($value)) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_string($value)) {
            return "'" . str_replace("'", "\\'", $value) . "'";
        }

        if (is_array($value)) {
            return '[]';
        }

        if (is_numeric($value)) {
            return (string)$value;
        }

        return var_export($value, true);
    }

    /**
     * 获取方法可见性
     */
    public static function getVisibility(ReflectionMethod $method): string
    {
        if ($method->isPublic()) {
            return 'public';
        }
        if ($method->isProtected()) {
            return 'protected';
        }
        if ($method->isPrivate()) {
            return 'private';
        }
        return '';
    }
}