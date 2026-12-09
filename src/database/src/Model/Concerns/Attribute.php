<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use BackedEnum;
use InvalidArgumentException;
use Larmias\Contracts\Castable;
use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CastAttributeInterface;
use Larmias\Stringable\Str;
use Stringable;
use function array_key_exists;
use function array_udiff_assoc;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function json_last_error;
use function json_last_error_msg;
use function Larmias\Collection\data_get;
use function method_exists;
use function str_contains;

/**
 * @mixin Model
 */
trait Attribute
{
    use TimeAttribute;

    /**
     * 数据
     * @var array
     */
    protected array $data = [];

    /**
     * 原始数据
     * @var array
     */
    protected array $origin = [];

    /**
     * 已加载的关联
     * @var array
     */
    protected array $relations = [];

    /**
     * 数据转换
     * @var array
     */
    protected array $cast = [];

    /**
     * 可写入的字段
     * @var array
     */
    protected array $fillable = [];

    /**
     * 不可写入的字段
     * @var array
     */
    protected array $guarded = [];

    /**
     * get attribute cache
     * @var array
     */
    protected array $get = [];

    /**
     * 数据表字段信息
     * @var array
     */
    protected array $schema = [];

    /**
     * 映射字段
     * @var array
     */
    protected array $mapping = [];

    /**
     * 只读属性
     * @var array
     */
    protected array $readonly = [];


    /**
     * 获取属性数据
     * @param string $name
     * @param bool $strict
     * @return mixed
     */
    public function getAttribute(string $name, bool $strict = true): mixed
    {
        $name = $this->getMappingName($name);
        if (array_key_exists($name, $this->relations)) {
            return $this->relations[$name];
        }

        if (array_key_exists($name, $this->get)) {
            return $this->get[$name];
        }

        $method = 'get' . Str::studly($name) . 'Attr';
        $propertyExists = array_key_exists($name, $this->data);
        $relationAttr = $propertyExists ? false : $this->getRelationAttr($name);
        $hasMethod = method_exists($this, $method);
        if (!$propertyExists && !$relationAttr && !$hasMethod) {
            if (!$strict) {
                return null;
            }
            throw new InvalidArgumentException('property not exists:' . static::class . '->' . $name);
        }

        $value = null;
        if ($propertyExists || $relationAttr) {
            $value = $propertyExists ? $this->data[$name] : $this->getRelationData($relationAttr);
        }

        if ($hasMethod) {
            $value = $this->{$method}($value, $name);
        }

        $castType = $this->getCastExpression($name);
        if ($castType !== null) {
            $value = $this->castReadValue($castType, $value);
        }

        if ($relationAttr) {
            $this->setRelation($name, $value);
        } else {
            $this->get[$name] = $value;
        }

        return $value;
    }

    /**
     * 设置属性数据
     * @param string $name
     * @param mixed $value
     * @return static
     */
    public function setAttribute(string $name, mixed $value): self
    {
        $name = $this->getMappingName($name);
        if ($this->isExists() && in_array($name, $this->readonly)) {
            return $this;
        }

        $method = 'set' . Str::studly($name) . 'Attr';
        if (method_exists($this, $method)) {
            $value = $this->{$method}($value, $name);
        }

        if ($this->isTimeField($name) && $this->isTimeValue($value)) {
            $value = $this->castToTimeValue($value, $this->getCastExpression($name));
        }

        $this->setDataValue($name, $value);
        return $this;
    }

    /**
     * 批量设置属性数据
     * @param array $data
     * @return static
     */
    public function setAttributes(array $data): self
    {
        foreach ($data as $name => $value) {
            $this->setAttribute($name, $value);
        }

        return $this;
    }

    /**
     * 获取数据属性是否存在
     * @param string $name
     * @return bool
     */
    public function hasAttribute(string $name): bool
    {
        return $this->getAttribute($name, false) !== null;
    }

    /**
     * 移除属性
     * @param string $name
     * @return bool
     */
    public function removeAttribute(string $name): bool
    {
        unset($this->data[$name], $this->origin[$name], $this->get[$name], $this->relations[$name]);
        return true;
    }

    /**
     * 刷新原始数据
     * @param array|null $data
     * @return void
     */
    public function refreshOrigin(?array $data = null): void
    {
        if ($data !== null) {
            $this->origin = array_merge($this->origin, $data);
        } else {
            $this->origin = $this->data;
        }

        if (!empty($this->schema)) {
            $this->origin = array_intersect_key($this->origin, $this->schema);
        }
    }

    /**
     * 设置数据
     * @param array $data
     * @return static
     */
    public function data(array $data = []): self
    {
        return $this->fill($data, true);
    }

    /**
     * 填充数据
     * @param array $data
     * @param bool $raw
     * @return static
     */
    public function fill(array $data, bool $raw = false): self
    {
        if ($raw) {
            $this->data = $data;
            $this->get = [];
        } else {
            $this->data = [];
            $this->setAttributes($data);
        }

        $this->refreshOrigin();
        if ($this->getPrimaryValue()) {
            $this->setExists(true);
        }

        return $this;
    }

    /**
     * @return array
     */
    public function getSchema(): array
    {
        return $this->schema;
    }

    /**
     * @param array $schema
     * @param bool $merge
     * @return static
     */
    public function schema(array $schema, bool $merge = false): self
    {
        $this->schema = $merge ? array_merge($this->schema, $schema) : $schema;
        return $this;
    }

    /**
     * 获取数据
     * @return array
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * 获取数据值
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    public function getDataValue(string $name, mixed $default = null): mixed
    {
        return data_get($this->data, $name, $default);
    }

    /**
     * 设置数据值
     * @param string $name
     * @param mixed $value
     * @return static
     */
    public function setDataValue(string $name, mixed $value): self
    {
        $this->data[$name] = $value;
        unset($this->get[$name]);
        return $this;
    }

    /**
     * 获取原始数据
     * @return array
     */
    public function getOrigin(): array
    {
        return $this->origin;
    }

    /**
     * 获取原始数据值
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    public function getOriginValue(string $name, mixed $default = null): mixed
    {
        return data_get($this->origin, $name, $default);
    }

    /**
     * 设置不可写字段
     * @return array
     */
    public function getFillable(): array
    {
        return $this->fillable;
    }

    /**
     * 设置可写字段
     * @param array $fillable
     * @return static
     */
    public function fillable(array $fillable): self
    {
        $this->fillable = $fillable;

        return $this;
    }

    /**
     * 获取不可写字段
     * @return array
     */
    public function getGuarded(): array
    {
        return $this->guarded;
    }

    /**
     * 设置不可写字段
     * @param array $guarded
     * @return static
     */
    public function guard(array $guarded): self
    {
        $this->guarded = $guarded;
        return $this;
    }

    /**
     * 获取字段是否可写
     * @param string $key
     * @return bool
     */
    public function isFillable(string $key): bool
    {
        $check = true;
        if (!empty($this->schema)) {
            $check = in_array($key, array_keys($this->schema));
        }

        if (in_array($key, $this->getFillable())) {
            return $check;
        }

        if ($this->isGuarded($key)) {
            return false;
        }

        return empty($this->getFillable()) && $check;
    }

    /**
     * 过滤可写入的字段（不修改模型自身数据）
     * @param array $data
     * @return array
     */
    protected function filterWritableData(array $data): array
    {
        return array_filter($data, fn($key) => $this->isFillable($key), ARRAY_FILTER_USE_KEY);
    }

    /**
     * 字段是否不可写
     * @param string $key
     * @return bool
     */
    public function isGuarded(string $key): bool
    {
        return !empty($this->guarded) && in_array($key, $this->getGuarded());
    }

    /**
     * 获取主键值
     * @return int|string|null
     */
    public function getPrimaryValue(): int|string|null
    {
        $primaryKey = $this->getPrimaryKey();
        return array_key_exists($primaryKey, $this->data) ? $this->data[$primaryKey] : null;
    }

    /*
     * 读值类型转换
     */
    protected function castReadValue(string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $args = [];
        $format = null;
        if (str_contains($type, ':')) {
            [$type, $rest] = explode(':', $type, 2);
            if ($this->isTimeType($type)) {
                $format = $rest;
            } else {
                $args = explode(',', $rest);
            }
        }

        $typeCast = function (string $type, mixed $value) {
            if (class_exists($type)) {
                if (is_subclass_of($type, BackedEnum::class)) {
                    $value = $type::from($value instanceof BackedEnum ? $value->value : $value);
                }

                if (is_subclass_of($type, CastAttributeInterface::class)) {
                    $value = $type::get($this, $value);
                }
            }

            return $value;
        };

        return match ($type) {
            'string', 'bigint' => (string)$value,
            'int', 'integer' => (int)$value,
            'real', 'float', 'double' => empty($args) ? (float)$value : (float)number_format((float)$value, (int)$args[0], '.', ''),
            'bool', 'boolean' => (bool)$value,
            'array', 'json' => empty($value) ? [] : (is_array($value) ? $value : $this->decodeJson((string)$value, true)),
            'object' => empty($value) ? new \stdClass() : (is_string($value) ? $this->decodeJson($value) : $this->decodeJson(json_encode($value, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT))),
            'date', 'datetime', 'timestamp' => $this->castToTime($value, $type, $format),
            default => $typeCast($type, $value)
        };
    }

    /**
     * 写值类型转换
     */
    protected function castWriteValue(string $type, mixed $value): mixed
    {
        if (is_null($value)) {
            return null;
        }

        $args = [];
        $format = null;
        if (str_contains($type, ':')) {
            [$type, $rest] = explode(':', $type, 2);
            if ($this->isTimeType($type)) {
                $format = $rest;
            } else {
                $args = explode(',', $rest);
            }
        }

        $typeCast = function (string $type, mixed $value) {
            if (class_exists($type)) {
                if (is_subclass_of($type, Castable::class)) {
                    $value = $value->castValue();
                }

                if (is_subclass_of($type, CastAttributeInterface::class)) {
                    $value = $type::set($this, $value);
                }
            }
            if ($value instanceof BackedEnum) {
                $value = $value->value;
            } elseif ($value instanceof Stringable) {
                $value = $value->__toString();
            }

            return $value;
        };

        return match ($type) {
            'string', 'bigint' => (string)$value,
            'int', 'integer' => (int)$value,
            'real', 'float', 'double' => empty($args) ? (float)$value : (float)number_format((float)$value, (int)$args[0], '.', ''),
            'bool', 'boolean' => $value ? 1 : 0,
            'array', 'json' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'object' => json_encode($value, JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR),
            'date', 'datetime', 'timestamp' => $this->castToTimeValue($value, $type, $format),
            default => $typeCast($type, $value)
        };
    }

    public function getCast(): array
    {
        return $this->cast;
    }

    public function cast(array $cast, bool $merge = false): self
    {
        $this->cast = $merge ? array_merge($this->cast, $cast) : $cast;
        return $this;
    }

    /*
     * 获取字段类型
     */
    protected function getCastType(string $name): ?string
    {
        return $this->cast[$name] ?? ($this->schema[$name] ?? null);
    }

    protected function decodeJson(string $value, bool $associative = false): mixed
    {
        $decoded = json_decode($value, $associative);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException('Invalid JSON attribute value: ' . json_last_error_msg());
        }

        return $decoded;
    }

    /**
     * 设置属性的映射
     * @param array $mapping
     * @return Attribute|Model
     */
    public function mapping(array $mapping = [], bool $merge = false): self
    {
        $this->mapping = $merge ? array_merge($this->mapping, $mapping) : $mapping;
        return $this;
    }

    /*
     * 获取字段映射名
     */
    protected function getMappingName(string $name): string
    {
        return $this->mapping[$name] ?? $name;
    }

    /**
     * 获取改变的数据
     * @return array
     */
    protected function getChangedData(): array
    {
        return array_udiff_assoc($this->data, $this->origin, function ($a, $b) {
            if ((empty($a) || empty($b)) && $a !== $b) {
                return 1;
            }
            return is_object($a) || $a != $b ? 1 : 0;
        });
    }
}
