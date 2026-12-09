<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use DateTimeInterface;
use InvalidArgumentException;
use Larmias\Database\Connections\Schema;
use Larmias\Database\Model;
use Larmias\Support\Time\Contracts\TimeInterface;
use Larmias\Support\Time\Moment;

use function array_key_exists;
use function explode;
use function in_array;
use function is_a;
use function is_int;
use function is_string;
use function preg_match;
use function preg_quote;
use function str_contains;
use function str_replace;

/**
 * 模型时间字段包装
 *
 * 字段类型判定顺序：$cast 显式声明 > $schema 表结构推导 > $timeFields 显式列表 > $timeFieldPatterns 名称通配。
 *
 * @mixin Model
 */
trait TimeAttribute
{
    /**
     * 读取时间字段是否返回时间对象
     * @var bool
     */
    protected bool $timeObjectCast = true;

    /**
     * 时间对象类
     * @var string
     */
    protected string $timeClass = Moment::class;

    /**
     * datetime / timestamp 字段的序列化格式
     * @var string|null
     */
    protected ?string $dateFormat = 'Y-m-d H:i:s';

    /**
     * date 字段的序列化格式
     * @var string
     */
    protected string $dateOnlyFormat = 'Y-m-d';

    /**
     * 显式声明的时间字段（表结构无法推导时使用）
     * @var array
     */
    protected array $timeFields = [];

    /**
     * 时间字段名称通配
     * @var array
     */
    protected array $timeFieldPatterns = ['*_at', '*_time', 'deleted'];

    /**
     * 获取字段的时间类型
     * @param string $name
     * @return string|null
     */
    public function getTimeType(string $name): ?string
    {
        $castType = $this->getCastType($name);

        if ($castType !== null) {
            [$type] = $this->splitCastType($castType);

            if ($this->isTimeType($type)) {
                return $type;
            }

            if (array_key_exists($name, $this->cast)) {
                return null;
            }

            if ($type !== Schema::TYPE_STRING) {
                return null;
            }
        }

        if (in_array($name, $this->timeFields, true)) {
            return Schema::TYPE_DATETIME;
        }

        return $this->matchTimePattern($name) ? Schema::TYPE_DATETIME : null;
    }

    /**
     * 是否是时间字段
     * @param string $name
     * @return bool
     */
    public function isTimeField(string $name): bool
    {
        return $this->getTimeType($name) !== null;
    }

    /**
     * 获取时间类型对应的序列化格式
     * @param string|null $type
     * @return string
     */
    public function getTimeFormat(?string $type = null): string
    {
        if ($type === Schema::TYPE_DATE) {
            return $this->dateOnlyFormat;
        }

        return $this->dateFormat ?? Moment::DEFAULT_FORMAT;
    }

    /**
     * 获取时间对象类
     * @return string
     */
    public function getTimeClass(): string
    {
        if (!is_a($this->timeClass, TimeInterface::class, true)) {
            throw new InvalidArgumentException(
                'time class must implements ' . TimeInterface::class . ': ' . $this->timeClass
            );
        }

        return $this->timeClass;
    }

    /**
     * 设置读取时间字段是否返回时间对象
     * @param bool $enabled
     * @return Model|TimeAttribute
     */
    public function timeObjectCast(bool $enabled = true): self
    {
        $this->timeObjectCast = $enabled;
        return $this;
    }

    /**
     * 设置 datetime / timestamp 字段的序列化格式
     * @param string $format
     * @return Model|TimeAttribute
     */
    public function dateFormat(string $format): self
    {
        $this->dateFormat = $format;
        return $this;
    }

    /**
     * 设置显式声明的时间字段
     * @param array $fields
     * @param bool $merge
     * @return Model|TimeAttribute
     */
    public function timeFields(array $fields, bool $merge = false): self
    {
        $this->timeFields = $merge ? array_merge($this->timeFields, $fields) : $fields;
        return $this;
    }

    /**
     * 创建时间对象
     * @param mixed $value
     * @param string|null $type
     * @param string|null $format
     * @return TimeInterface
     */
    protected function newTime(mixed $value, ?string $type = null, ?string $format = null): TimeInterface
    {
        if ($type !== null) {
            [$type, $typeFormat] = $this->splitCastType($type);
            $format ??= $typeFormat;
        }

        $class = $this->getTimeClass();

        return $class::from($value, $format ?? $this->getTimeFormat($type));
    }

    /**
     * 读值时间转换
     * @param mixed $value
     * @param string|null $type
     * @param string|null $format
     * @return mixed
     */
    protected function castToTime(mixed $value, ?string $type = null, ?string $format = null): mixed
    {
        if ($value === null) {
            return null;
        }

        $time = $this->newTime($value, $type, $format);

        return $this->timeObjectCast ? $time : $time->format();
    }

    /**
     * 写值时间转换（统一输出为标量）
     * @param mixed $value
     * @param string|null $type
     * @param string|null $format
     * @return mixed
     */
    protected function castToTimeValue(mixed $value, ?string $type = null, ?string $format = null): mixed
    {
        if ($value === null) {
            return null;
        }

        return $this->newTime($value, $type, $format)->format();
    }

    /**
     * 获取字段最终使用的转换表达式（时间字段优先，且保留 $cast 中的格式参数）
     * @param string $name
     * @return string|null
     */
    public function getCastExpression(string $name): ?string
    {
        $castType = $this->getCastType($name);
        $timeType = $this->getTimeType($name);

        if ($timeType === null) {
            return $castType;
        }

        if ($castType !== null && $this->isTimeType($this->splitCastType($castType)[0])) {
            return $castType;
        }

        return $timeType;
    }

    /**
     * 是否是可转换为时间的值
     * @param mixed $value
     * @return bool
     */
    protected function isTimeValue(mixed $value): bool
    {
        return $value instanceof TimeInterface
            || $value instanceof DateTimeInterface
            || is_int($value)
            || (is_string($value) && $value !== '');
    }

    /**
     * 拆分转换类型与参数
     * @param string $type
     * @return array{0: string, 1: string|null}
     */
    protected function splitCastType(string $type): array
    {
        if (!str_contains($type, ':')) {
            return [$type, null];
        }

        [$type, $args] = explode(':', $type, 2);

        return [$type, $args];
    }

    /**
     * 是否是时间类型
     * @param string $type
     * @return bool
     */
    protected function isTimeType(string $type): bool
    {
        return in_array($type, [Schema::TYPE_DATE, Schema::TYPE_DATETIME, Schema::TYPE_TIMESTAMP], true);
    }

    /**
     * 字段名是否匹配时间字段通配
     * @param string $name
     * @return bool
     */
    protected function matchTimePattern(string $name): bool
    {
        foreach ($this->timeFieldPatterns as $pattern) {
            if ($pattern === $name) {
                return true;
            }

            if (str_contains($pattern, '*') === false) {
                continue;
            }

            $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/';

            if (preg_match($regex, $name) === 1) {
                return true;
            }
        }

        return false;
    }
}
