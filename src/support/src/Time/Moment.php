<?php

declare(strict_types=1);

namespace Larmias\Support\Time;

use DateTime as BaseDateTime;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Larmias\Support\Time\Contracts\TimeInterface;
use Larmias\Support\Time\Traits\TimeComparison;
use Larmias\Support\Time\Traits\TimeCreator;
use Larmias\Support\Time\Traits\TimeModifier;
use Throwable;

use function date_default_timezone_get;
use function get_debug_type;
use function is_int;
use function is_scalar;
use function is_string;
use function preg_match;

/**
 * 时间值对象（时刻）
 *
 * 读写模型时间字段时统一使用该对象：既能直接格式化、运算、比较，也能作为标量写入数据库与 JSON。
 *
 * @phpstan-consistent-constructor
 */
class Moment implements TimeInterface
{
    use TimeCreator;
    use TimeModifier;
    use TimeComparison;

    /**
     * 默认序列化格式
     * @var string
     */
    public const DEFAULT_FORMAT = 'Y-m-d H:i:s';

    /**
     * 原生时间对象
     */
    protected BaseDateTime $dateTime;

    /**
     * 序列化格式
     */
    protected string $format;

    public function __construct(mixed $value = null, ?string $format = null, ?DateTimeZone $timezone = null)
    {
        $this->format = $format ?? static::getDefaultFormat();
        $this->dateTime = static::parseNative($value, $timezone);
    }

    public function __toString(): string
    {
        return $this->format();
    }

    public function __clone()
    {
        $this->dateTime = clone $this->dateTime;
    }

    /**
     * 默认序列化格式
     */
    public static function getDefaultFormat(): string
    {
        return static::DEFAULT_FORMAT;
    }

    /**
     * 格式化输出
     */
    public function format(?string $format = null): string
    {
        return $this->dateTime->format($format ?: $this->format);
    }

    /**
     * 当前序列化格式
     */
    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * 设置序列化格式
     */
    public function setFormat(string $format): static
    {
        $this->format = $format;

        return $this;
    }

    /**
     * 输出 Y-m-d H:i:s
     */
    public function toDateTimeString(): string
    {
        return $this->dateTime->format('Y-m-d H:i:s');
    }

    /**
     * 输出 Y-m-d
     */
    public function toDateString(): string
    {
        return $this->dateTime->format('Y-m-d');
    }

    /**
     * 获取时间戳
     */
    public function getTimestamp(): int
    {
        return $this->dateTime->getTimestamp();
    }

    /**
     * 获取原生时间对象
     */
    public function toNative(): DateTimeInterface
    {
        return clone $this->dateTime;
    }

    /**
     * 获取时区
     */
    public function getTimezone(): DateTimeZone
    {
        return $this->dateTime->getTimezone();
    }

    /**
     * 设置时区
     */
    public function setTimezone(DateTimeZone|string $timezone): static
    {
        $this->dateTime = $this->dateTime->setTimezone(
            $timezone instanceof DateTimeZone ? $timezone : new DateTimeZone($timezone)
        );

        return $this;
    }

    /**
     * 作为标量输出（写入数据库、序列化）
     */
    public function castValue(): mixed
    {
        return $this->format();
    }

    public function jsonSerialize(): string
    {
        return $this->format();
    }

    /**
     * 把任意时间值解析为原生时间对象
     */
    protected static function parseNative(mixed $value, ?DateTimeZone $timezone = null): BaseDateTime
    {
        $timezone ??= new DateTimeZone(date_default_timezone_get());

        if ($value instanceof TimeInterface) {
            return BaseDateTime::createFromInterface($value->toNative())->setTimezone($timezone);
        }

        if ($value instanceof DateTimeInterface) {
            return BaseDateTime::createFromInterface($value)->setTimezone($timezone);
        }

        if ($value === null) {
            return new BaseDateTime('now', $timezone);
        }

        if (is_int($value) || (is_string($value) && preg_match('/^-?\d{9,}$/', $value) === 1)) {
            return (new BaseDateTime('@' . $value))->setTimezone($timezone);
        }

        try {
            return new BaseDateTime(is_string($value) ? $value : (string) $value, $timezone);
        } catch (Throwable $e) {
            throw new InvalidArgumentException(
                'Invalid time value: ' . (is_scalar($value) ? (string) $value : get_debug_type($value)),
                0,
                $e
            );
        }
    }
}
