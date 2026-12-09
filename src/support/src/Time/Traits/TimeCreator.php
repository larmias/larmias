<?php

declare(strict_types=1);

namespace Larmias\Support\Time\Traits;

use DateTimeZone;

/**
 * 时间对象创建
 */
trait TimeCreator
{
    /**
     * 当前时间
     */
    public static function now(?DateTimeZone $timezone = null): static
    {
        return new static('now', null, $timezone);
    }

    /**
     * 解析时间值
     */
    public static function parse(mixed $value, ?DateTimeZone $timezone = null): static
    {
        return new static($value, null, $timezone);
    }

    /**
     * 解析时间值并指定序列化格式
     */
    public static function from(mixed $value, ?string $format = null): static
    {
        $time = new static($value);

        return $format === null ? $time : $time->setFormat($format);
    }

    /**
     * 由时间戳创建
     */
    public static function createFromTimestamp(int $timestamp, ?DateTimeZone $timezone = null): static
    {
        return new static($timestamp, null, $timezone);
    }
}
