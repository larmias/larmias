<?php

declare(strict_types=1);

namespace Larmias\Support\Reflection;

use Larmias\Support\Helper;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use ReflectionException;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use RuntimeException;
use function count;
use function in_array;
use function is_file;
use function is_readable;
use function token_get_all;
use const T_CLASS;
use const T_NAME_QUALIFIED;
use const T_NAMESPACE;
use const T_STRING;
use const T_WHITESPACE;

class ReflectUtil
{
    /**
     * @var array
     */
    protected static array $cache = [];

    /**
     * 获取对象类名
     * @param object|string $object
     * @return string
     */
    public static function getClassName(object|string $object): string
    {
        return is_object($object) ? get_class($object) : $object;
    }

    /**
     * 判断类是否实现了某个接口
     * @param mixed $object
     * @param string $interface
     * @return bool
     */
    public static function classHasImplement(mixed $object, string $interface): bool
    {
        $key = 'class.interface.' . static::getClassName($object);
        if (!isset(static::$cache[$key])) {
            static::$cache[$key] = class_implements($object) ?: [];
        }

        return in_array($interface, static::$cache[$key]);
    }

    /**
     * 判断类是否use某个trait
     * @param mixed $object
     * @param string $trait
     * @return bool
     * @throws ReflectionException
     */
    public static function classHasUseTrait(mixed $object, string $trait): bool
    {
        $key = 'class.trait.' . static::getClassName($object);
        if (!isset(static::$cache[$key])) {
            $reflectClass = ReflectionManager::reflectClass($object);
            static::$cache[$key] = $reflectClass->getTraitNames();
        }
        return in_array($trait, static::$cache[$key]);
    }

    /**
     * 设置对象属性
     * @param ReflectionProperty $refProperty
     * @param object $object
     * @param mixed $value
     * @return void
     */
    public static function setProperty(ReflectionProperty $refProperty, object $object, mixed $value): void
    {
        if (!$refProperty->isPublic()) {
            $refProperty->setAccessible(true);
        }

        $refProperty->setValue($object, $value);
    }

    /**
     * 获取对象属性
     * @param ReflectionProperty $refProperty
     * @param object $object
     * @return mixed
     */
    public static function getProperty(ReflectionProperty $refProperty, object $object): mixed
    {
        if (!$refProperty->isPublic()) {
            $refProperty->setAccessible(true);
        }

        if (!$refProperty->isInitialized($object)) {
            return null;
        }

        return $refProperty->getValue($object);
    }

    /**
     * 获取属性名称和类型map
     * @param object|string $object
     * @param array $ignore
     * @param bool $propertyObj
     * @return array
     * @throws ReflectionException
     */
    public static function getPropertyAttrs(object|string $object, array $ignore = [], bool $propertyObj = false): array
    {
        $vars = [];
        $key = 'class.propertyAttrs.' . Helper::buildKey(static::getClassName($object), $ignore, $propertyObj);
        if (isset(static::$cache[$key])) {
            return static::$cache[$key];
        }

        $refClass = ReflectionManager::reflectClass($object);
        foreach ($refClass->getProperties() as $property) {
            $name = $property->getName();
            if (in_array($name, $ignore)) {
                continue;
            }
            $propertyType = $property->getType();
            if ($propertyType) {
                $vars[$name] = $propertyObj ? $property : static::getPropertyTypes($propertyType);
            } else {
                $vars[$name] = 'mixed';
            }
        }

        return static::$cache[$key] = $vars;
    }

    /*
     * 获取属性类型
     */
    public static function getPropertyTypes(object $propertyType): array
    {
        if ($propertyType instanceof ReflectionUnionType) {
            $types = [];
            foreach ($propertyType->getTypes() as $type) {
                $types[] = static::getPropertyTypes($type);
            }
            return ['refType' => 'union', 'types' => $types, 'allowNull' => $propertyType->allowsNull()];
        }

        if ($propertyType instanceof ReflectionIntersectionType) {
            return ['refType' => 'intersect', 'allowNull' => $propertyType->allowsNull()];
        }

        $result = ['name' => 'mixed', 'isBuiltin' => true, 'allowNull' => true];
        if ($propertyType instanceof ReflectionNamedType) {
            $result['name'] = $propertyType->getName();
            $result['isBuiltin'] = $propertyType->isBuiltin();
            $result['allowNull'] = $propertyType->allowsNull();
        }

        return $result;
    }

    /**
     * 获取属性变量map
     * @param object|string $object
     * @param array $ignore
     * @param bool $filterNull
     * @param bool $force
     * @return array
     * @throws ReflectionException
     */
    public static function getPropertyVars(object|string $object, array $ignore = [], bool $filterNull = false, bool $force = false): array
    {
        $attrs = static::getPropertyAttrs($object, $ignore, $force);
        $data = [];
        foreach ($attrs as $name => $type) {
            if ($type instanceof ReflectionProperty) {
                $value = static::getProperty($type, $object);
                $type = static::getPropertyTypes($type);
            } else {
                $value = $object->{$name} ?? null;
            }

            if (is_null($value) && $filterNull) {
                continue;
            }

            $typeName = static::getTypeName($type);
            if ($typeName) {
                $value = static::typeOf($value, $typeName);
            }

            $data[$name] = $value;
        }

        return $data;
    }

    /**
     * 设置对象属性
     * @param object $object
     * @param array $data
     * @param array $ignore
     * @param bool $force
     * @return void
     * @throws ReflectionException
     */
    public static function setPropertyVars(object $object, array $data, array $ignore = [], bool $force = false): void
    {
        $attrs = static::getPropertyAttrs($object, $ignore, $force);
        foreach ($attrs as $name => $type) {
            if (!array_key_exists($name, $data)) {
                continue;
            }

            $value = $data[$name] ?? null;
            $typeName = static::getTypeName($type instanceof ReflectionProperty ? static::getPropertyTypes($type) : $type);
            if ($typeName) {
                $value = static::typeOf($value, $typeName);
            }

            if ($type instanceof ReflectionProperty) {
                static::setProperty($type, $object, $value);
            } else {
                $object->{$name} = $value;
            }
        }
    }

    /**
     * 类型转换
     * @param mixed $value
     * @param mixed $type
     * @return mixed
     */
    public static function typeOf(mixed $value, ?string $type = null): mixed
    {
        switch ($type) {
            case 'int':
            case 'integer':
                $value = (int)$value;
                break;
            case 'string':
                $value = (string)$value;
                break;
            case 'double':
            case 'float':
                $value = (float)$value;
                break;
            case 'bool':
            case 'boolean':
                $value = (bool)$value;
                break;
            case 'object':
                $value = (object)$value;
                break;
            case 'array':
                $value = (array)$value;
                break;
        }

        return $value;
    }

    public static function getTypeName(mixed $type): ?string
    {
        if (is_string($type)) {
            return $type;
        }
        if (is_array($type) && isset($type['name'])) {
            return $type['name'];
        }
        return null;
    }

    /**
     * 获取文档注释
     * @param string|object $object
     * @param string|null $method
     * @return string
     * @throws ReflectionException
     */
    public static function getDocComment(string|object $object, ?string $method = null): string
    {
        if ($method) {
            $result = ReflectionManager::reflectMethod($object, $method)->getDocComment();
        } else {
            $result = ReflectionManager::reflectClass($object)->getDocComment();
        }
        return (string)$result;
    }

    /**
     * 获取文件中的所有类
     * @param string $file
     * @return array
     */
    public static function getAllClassesInFile(string $file): array
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Not a file or a readable file: ' . $file);
        }
        $classes = [];
        $tokens = token_get_all(file_get_contents($file));
        $count = count($tokens);
        $tNamespace = [T_NAME_QUALIFIED, T_STRING];
        $namespace = '';

        for ($i = 2; $i < $count; $i++) {
            if ($tokens[$i - 2][0] === T_NAMESPACE && $tokens[$i - 1][0] === T_WHITESPACE) {
                $namespace = '';
                if (!in_array($tokens[$i][0], $tNamespace)) {
                    continue;
                }
                $tempNamespace = $tokens[$i][1] ?? '';
                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j] === '{' || $tokens[$j] === ';') {
                        break;
                    }
                    if (in_array($tokens[$j][0], $tNamespace)) {
                        $tempNamespace .= '\\' . $tokens[$j][1];
                    }
                }
                $namespace = $tempNamespace;
            } else if ($tokens[$i - 2][0] === T_CLASS && $tokens[$i - 1][0] === T_WHITESPACE && $tokens[$i][0] === T_STRING) {
                $classes[] = ($namespace ? $namespace . '\\' : '') . $tokens[$i][1];
            }
        }

        return $classes;
    }

    /**
     * 检查文件是否存在语法错误
     * @param string $file
     * @param array $options
     * @return string|null
     */
    public static function checkFileSyntax(string $file, array $options = []): ?string
    {
        // 文件不存在或不可读时没有语法可检查，交由调用方决定如何处理
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }

        if (class_exists(ParserFactory::class)) {
            $errors = static::checkFileSyntaxWithParser($file);
            if (empty($errors)) {
                return null;
            }
            return implode(PHP_EOL, array_map(function ($item) {
                return sprintf(' %s in %s:%d', $item['message'], $item['file'], $item['line']);
            }, $errors));
        }

        $bin = $options['bin'] ?? PHP_BINARY;
        if (!$bin || !is_file($bin) || !is_executable($bin)) {
            return 'The executable bin does not exist:' . $bin;
        }
        exec(sprintf('%s -l %s 2>&1', escapeshellarg($bin), escapeshellarg($file)), $outputs, $status);
        if ($status != 0) {
            return array_filter($outputs)[0] ?? 'Parse error: syntax error';
        }
        return null;
    }

    /**
     * 使用php-parser解析文件是否存储语法错误
     * @param string $file
     * @return array
     */
    public static function checkFileSyntaxWithParser(string $file): array
    {
        $content = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
        if ($content === false) {
            return [];
        }

        $parser = static::createParser();
        $errorHandler = new Collecting();

        $parser->parse($content, $errorHandler);
        $errors = [];
        foreach ($errorHandler->getErrors() as $error) {
            $errors[] = [
                'message' => $error->getRawMessage(),
                'line' => $error->getStartLine(),
                'file' => $file,
            ];
        }

        return $errors;
    }

    /**
     * @return Parser
     */
    protected static function createParser(): Parser
    {
        $factory = new ParserFactory();

        return $factory->createForNewestSupportedVersion();
    }
}